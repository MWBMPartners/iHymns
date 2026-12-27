// ProfileSyncCoordinator.swift
// IHFeatures
//
// ELI5: The small manager that owns the shared-settings sync engine, remembers
// "this site does not use it, stop asking", and waits a moment after a change so
// a slider drag is one sync instead of fifty.
//
// DETAILED: PR 3b step I4 (#2180). `AppRootViewModel` holds ONE of these (a
// stored property, because an extension cannot add one). The engine is optional
// on purpose: if the bundled schema could not be read (a packaging mistake)
// the coordinator is inert and the app behaves as if profile sync did not exist,
// instead of crashing at launch. `switchedOff` is the app's memory of a 409
// `profile_sync_disabled` / `profile_sync_not_ready` answer ("do nothing"); it
// resets when a person signs out, because the next sign-in may be on a site that
// has switched it on.
import Foundation
import IHAPI
import IHModels

extension Notification.Name {
    /// Posted (on the main queue) after the sync changed a setting on this
    /// device from the account, so screens that hold their own in-memory copy
    /// (the Settings view model) can reload it.
    static let ihProfileSettingsApplied = Notification.Name("ihProfileSettingsApplied")
}

@MainActor
public final class ProfileSyncCoordinator {
    /// How long a change waits before it is sent, so a slider drag is one change.
    static let pushDelaySeconds = 1.5

    private let engine: ProfileSyncEngine?
    private let schema: ProfileSchema?
    private let local: ProfileLocalSettings
    private let stateStore: ProfileSyncStateStore
    public private(set) var switchedOff = false
    private var debounce: Task<Void, Never>?

    /// The real one: the bundled schema (inert if it cannot be read), `UserDefaults.standard`, and this app's version.
    public static func live() -> ProfileSyncCoordinator {
        let version = Bundle.main.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String
        return ProfileSyncCoordinator(schema: try? ProfileSchema.bundled(), appVersion: version)
    }

    /// - Parameters:
    ///   - schema: The schema to use, or `nil` to make the coordinator inert.
    ///   - defaults: Where settings and the sync notebook live (`.standard` for the app).
    public init(schema: ProfileSchema?, defaults: UserDefaults = .standard, appVersion: String? = nil) {
        let store = ProfileSyncStateStore(defaults: defaults)
        stateStore = store
        self.schema = schema
        local = ProfileLocalSettings(defaults: defaults)
        engine = schema.map {
            ProfileSyncEngine(schema: $0, local: ProfileLocalSettings(defaults: defaults), stateStore: store, appVersion: appVersion)
        }
    }

    /// Runs one sync for `userId` through `apiClient`. Does nothing when inert or switched off.
    ///
    /// Every request in the run belongs to the sign-in in place when it started, and the run stops (and
    /// records nothing) as soon as `stillCurrent` says the person is no longer the one signed in.
    @discardableResult
    func sync(userId: Int, apiClient: APIClient, stillCurrent: @escaping @MainActor @Sendable () -> Bool = { true }) async -> ProfileSyncOutcome {
        guard let engine, !switchedOff else { return .off }
        let signIn = await apiClient.currentSignIn()
        let transport = ProfileSyncTransport(
            read: { cursor in try await apiClient.profileSyncRead(cursor: cursor, signedInAs: signIn) },
            send: { request in try await apiClient.profileSyncSend(request, signedInAs: signIn) },
            isCurrent: { await stillCurrent() },
            land: { [self] writes, state in await land(writes, state, userId: userId, stillCurrent: { stillCurrent() }) }
        )
        let outcome = await engine.sync(userId: userId, transport: transport)
        // A run for a person who is no longer signed in changes nothing here (not the "switched off" memory either).
        guard stillCurrent() else { return .failed }
        if outcome == .off { switchedOff = true }
        return outcome
    }

    /// The ONE place the device's display settings and a person's notebook are written by a sync run (D-065 rule B).
    /// One uninterrupted step on the main thread (nothing is awaited inside): it writes nothing, and returns false, unless
    /// the settings on this device are held by `userId` and the sign-in is still the one the run started with. Tells the
    /// screens when a setting really changed.
    func land(_ writes: [ProfileWrite], _ state: ProfileSyncState, userId: Int, stillCurrent: @MainActor () -> Bool) -> Bool {
        guard stateStore.holder() == .held(userId), stillCurrent() else { return false }
        var changed = false
        for write in writes {
            if local.read(write.binding) != write.value { changed = true }
            local.write(write.value, to: write.binding)
        }
        stateStore.save(state, userId: userId)
        if changed { NotificationCenter.default.post(name: .ihProfileSettingsApplied, object: nil) }
        return true
    }

    /// Gives the device's display settings to `userId` (one uninterrupted step on the main thread, before any settings
    /// request). Already held by this person: nothing. Held by somebody else who was never recorded as leaving: that
    /// person leaves first. Then, for each bound setting: this person's waiting change, else the value in this person's
    /// notebook, else what the device shows, unless somebody ELSE left it, in which case "not set". What is then on the
    /// device is written in the notebook as the starting point, so nothing already there is ever sent: only a later
    /// change by this person can differ from it.
    func takeOver(userId: Int) {
        guard let schema else { return }
        if case .held(let current) = stateStore.holder() {
            if current == userId { return }
            leave(userId: current)
        }
        let leftBySomeoneElse: Bool
        if case .left(let other) = stateStore.holder() { leftBySomeoneElse = other != userId } else { leftBySomeoneElse = false }
        var state = stateStore.load(userId: userId)
        var changed = false
        for binding in ProfileSettingBindings.all {
            guard let entry = schema.entry(id: binding.id), entry.sync == "profile_sync", entry.scope == "account" else { continue }
            let before = local.read(binding)
            let value: ProfileValue?
            if let queued = state.outbox[binding.id] {
                value = queued.operation == "set" ? queued.value : nil
            } else if let known = state.baseline[binding.id] {
                value = known.value
            } else {
                value = leftBySomeoneElse ? nil : before
            }
            if value != before { local.write(value, to: binding); changed = true }
        }
        state.noteDeviceChanges(schema: schema, bindings: ProfileSettingBindings.all, local: local)
        stateStore.save(state, userId: userId)
        stateStore.setHolder(.held(userId))
        if changed { NotificationCenter.default.post(name: .ihProfileSettingsApplied, object: nil) }
    }

    /// The person who held the settings has left, by ANY route (sign-out, a rejected sign-in, a sign-in that ended
    /// unseen). One step on the main thread, no `await`, safe to call twice. The holder's own unsent changes are first
    /// noted in their notebook, then "left by" them is recorded; the holder's number is used, never `userId`, which can
    /// be unknown. Nobody holding but the person known (settings sync was off): records "left by" them. Neither known:
    /// nothing changes.
    func leave(userId: Int?) {
        switch stateStore.holder() {
        case .held(let holder):
            if let schema {
                var state = stateStore.load(userId: holder)
                state.noteDeviceChanges(schema: schema, bindings: ProfileSettingBindings.all, local: local)
                stateStore.save(state, userId: holder)
            }
            stateStore.setHolder(.left(holder))
        case .unknown, .left:
            if let userId { stateStore.setHolder(.left(userId)) }
        }
    }

    /// Returns once the settings engine is idle.
    func waitUntilIdle() async { await engine?.waitUntilIdle() }

    /// Runs `action` after a short pause, replacing any pause already waiting.
    func schedule(_ action: @escaping @MainActor () async -> Void) {
        debounce?.cancel()
        debounce = Task { [weak self] in
            try? await Task.sleep(for: .seconds(Self.pushDelaySeconds))
            guard !Task.isCancelled, self != nil else { return }
            await action()
        }
    }

    /// The settings changes waiting to be sent for the holder of the device's settings (else `userId`), oldest first. It
    /// works on a COPY of the notebook: the device is compared with it (so a change not yet queued counts too) and
    /// nothing is saved. `scanDevice: false` counts only what is already queued (the site does not sync settings). Empty
    /// once switched off (they can never be sent here, so counting them would block a sign-out for nothing).
    func unsentChanges(userId: Int?, scanDevice: Bool = true) -> [ProfileAgreedChange] {
        guard !switchedOff else { return [] }
        var who = userId
        var holding = false
        if case .held(let holder) = stateStore.holder() { who = holder; holding = true }
        guard let who else { return [] }
        var state = stateStore.load(userId: who)
        if scanDevice, holding, let schema { state.noteDeviceChanges(schema: schema, bindings: ProfileSettingBindings.all, local: local) }
        return state.agreedChanges
    }

    func pendingCount(userId: Int?, scanDevice: Bool = true) -> Int { unsentChanges(userId: userId, scanDevice: scanDevice).count }

    /// Sign-out: the person leaves (`leave`), the "switched off" memory is forgotten, and the notebook of the person who
    /// left is cleared. `discarding` is the changes the person agreed to give up, matched by setting, action and value
    /// (never by queue number, which a late answer can renumber); nil clears everything. An unagreed change is kept.
    func forget(userId: Int?, discarding agreed: [ProfileAgreedChange]? = nil) {
        debounce?.cancel()
        switchedOff = false
        var leaver = userId
        if case .held(let holder) = stateStore.holder() { leaver = holder }
        leave(userId: userId)
        guard let leaver else { return }
        guard let agreed else { stateStore.clear(userId: leaver); return }
        var state = stateStore.load(userId: leaver)
        state.outbox = state.outbox.filter { id, item in !agreed.contains(ProfileAgreedChange(id: id, operation: item.operation, value: item.value)) }
        if state.outbox.isEmpty { stateStore.clear(userId: leaver) } else { stateStore.save(state, userId: leaver) }
    }
}
