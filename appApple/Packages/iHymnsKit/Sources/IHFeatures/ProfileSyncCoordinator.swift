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
    /// the settings on this device are still `userId`'s and the sign-in is still the one the run started with. Tells the
    /// screens when a setting really changed.
    func land(_ writes: [ProfileWrite], _ state: ProfileSyncState, userId: Int, stillCurrent: @MainActor () -> Bool) -> Bool {
        guard stateStore.deviceOwner() == userId, stillCurrent() else { return false }
        var changed = false
        for write in writes {
            if local.read(write.binding) != write.value { changed = true }
            local.write(write.value, to: write.binding)
        }
        stateStore.save(state, userId: userId)
        if changed { NotificationCenter.default.post(name: .ihProfileSettingsApplied, object: nil) }
        return true
    }

    /// Gives the device's display settings to `userId` when they were last someone else's. One uninterrupted step on the
    /// main thread, done before any settings request. Nobody recorded yet: records this person and changes nothing (the
    /// first-sign-in claim rules apply as before). Someone else recorded: each bound setting is set to this person's own
    /// waiting change, else the value last agreed with their account, else "not set"; a notebook that never finished a
    /// first read is set to read everything but claim nothing on the device. The other person's notebook is not touched.
    func takeOver(userId: Int) {
        guard let schema else { return }
        guard let previous = stateStore.deviceOwner() else { stateStore.setDeviceOwner(userId); return }
        guard previous != userId else { return }
        var state = stateStore.load(userId: userId)
        for binding in ProfileSettingBindings.all {
            guard let entry = schema.entry(id: binding.id), entry.sync == "profile_sync", entry.scope == "account" else { continue }
            if let queued = state.outbox[binding.id] {
                local.write(queued.operation == "set" ? queued.value : nil, to: binding)
            } else {
                local.write(state.baseline[binding.id]?.value, to: binding)
            }
        }
        if !state.claimed {
            // Read everything from the start, but claim nothing the device holds: what is on it now is not this person's.
            state.claimed = true
            state.cursor = 0
            stateStore.save(state, userId: userId)
        }
        stateStore.setDeviceOwner(userId)
        NotificationCenter.default.post(name: .ihProfileSettingsApplied, object: nil)
    }

    /// Runs `action` after a short pause, replacing any pause already waiting.
    func schedule(_ action: @escaping @MainActor () async -> Void) {
        debounce?.cancel()
        debounce = Task { [weak self] in
            try? await Task.sleep(for: .seconds(Self.pushDelaySeconds))
            guard !Task.isCancelled, self != nil else { return }
            await action()
        }
    }

    /// How many changes are waiting to be sent for `userId`. Zero once switched off (they can never be
    /// sent here, so counting them would block a sign-out for nothing).
    func pendingCount(userId: Int) -> Int {
        switchedOff ? 0 : stateStore.load(userId: userId).outbox.count
    }

    /// Forgets the "switched off" memory and `userId`'s notebook (sign-out).
    ///
    /// `keepingChangesAfter` is the highest queue number the person agreed to give up (`highestPendingNumber`). A change
    /// queued after it is kept in the notebook; nil clears everything.
    func forget(userId: Int?, keepingChangesAfter agreed: Int? = nil) {
        debounce?.cancel()
        switchedOff = false
        guard let userId else { return }
        // Display settings used while no sync ran stay with this person: nobody else may claim them as their own.
        if stateStore.deviceOwner() == nil { stateStore.setDeviceOwner(userId) }
        guard let agreed else { stateStore.clear(userId: userId); return }
        var state = stateStore.load(userId: userId)
        state.outbox = state.outbox.filter { $0.value.seq > agreed }
        if state.outbox.isEmpty { stateStore.clear(userId: userId) } else { stateStore.save(state, userId: userId) }
    }

    /// The highest queue number among the changes waiting for `userId` (0 when none wait).
    func highestPendingNumber(userId: Int) -> Int {
        stateStore.load(userId: userId).outbox.values.map(\.seq).max() ?? 0
    }
}
