// ProfileSyncEngine.swift
// IHFeatures
//
// ELI5: The brain of the shared-settings sync. It reads what changed on the
// account and applies it to this device, notices what changed on this device
// and sends it, and never lets either side quietly overwrite the other's newer
// choice.
//
// DETAILED: PR 3b step I4 (#2180), a port of `js/modules/profile-sync.js` to
// the Apple app's settings. Order of one `sync`:
//   0. SCAN (before the read): every bound setting is compared with the notebook, so a change made just now is queued
//      first and the read below cannot overwrite it. One shared function, `ProfileSyncState.noteDeviceChanges`.
//   1. READ (pages of up to 500, at most 40 pages): the FIRST read of a person on this device is a full read from 0
//      (whatever the saved cursor says). Each reply is applied: a value is validated against the bundled registry and
//      written to the device; a removal resets the setting; both set the BASELINE (so it is never sent back) and are
//      SKIPPED for a setting still waiting in the outbox (the person's newer choice wins). Settings the app does not
//      map stay on the account untouched. The account's values are adopted by this first full read; there is no
//      "claim" step: nothing already on the device is ever sent just because the notebook is new (#2300).
//   3. SCAN (after the read): the same function again.
//   4. SEND (batches of up to 200 changes and 48,000 characters, oldest first):
//      an item leaves the outbox only if it has not changed since it was sent. A
//      refusal the server will never accept (`unknown_key`, `invalid_value`, ...)
//      drops the item and records the device value as the baseline, so it is not
//      retried for ever (the value stays on the device). A 413 halves the batch.
//   An unexpected failure keeps everything for the next time. The server's
//   status plus reason word decide what to do, never its sentence (rule #35):
//   409 `profile_sync_disabled` / `profile_sync_not_ready` -> `.off` (do
//   nothing, stop trying), 409 `account_writes_off_here` -> `.paused` (the
//   outbox is kept).
// The engine NEVER writes the device's settings or the notebook itself (#2300, D-065 rule B). Everything it wants
// written goes through `transport.land(writes, state)`, one function on the main thread that first checks the
// settings are still this person's and the sign-in is still the one the run started with, and writes nothing if not
// (`ProfileSyncCoordinator.land`). A page of answers, a batch's answer and the scan are each landed as
// soon as they are worked out; the scan lands BEFORE anything is sent, so a scan that lands proves it read this
// person's settings. A refused landing ends the run.
// Only one sync runs at a time (`running`): a second call while one is in
// flight returns `.busy`, which keeps the notebook from being overwritten.
import Foundation
import IHAPI
import IHModels

/// How one `sync` ended.
///
/// ELI5: "Finished", "not switched on here", "saving paused", "try again later", or "already busy".
enum ProfileSyncOutcome: Sendable, Equatable {
    /// Finished. (Telling the screens a setting changed is the landing's job, not the caller's.)
    case done
    /// The site does not use this (yet): stop trying until told otherwise.
    case off
    /// Saving is paused on this site: the changes are kept and sent later.
    case paused
    /// A failure (offline, server trouble, ...): everything is kept for next time.
    case failed
    /// Another sync is already running.
    case busy
}

/// The two network calls the engine needs, as closures so a test can supply them.
///
/// ELI5: "How to ask the server", without the engine knowing it is `APIClient`.
struct ProfileSyncTransport: Sendable {
    let read: @Sendable (Int) async throws -> ProfileSyncReply
    let send: @Sendable (ProfileSyncRequest) async throws -> ProfileSyncReply
    /// Whether the person this run started for is still the one signed in. Asked between requests and
    /// before anything is written; when it says no, the run stops and keeps nothing.
    var isCurrent: @Sendable () async -> Bool = { true }
    /// The one way anything is written: the settings to put on the device (nil clears one) and the notebook to keep.
    /// Returns false, having changed nothing, unless the settings are still this person's and the sign-in still current.
    var land: @Sendable ([ProfileWrite], ProfileSyncState) async -> Bool = { _, _ in true }
}

/// One setting to put on the device: a value, or nil to clear it.
///
/// ELI5: "Set the theme to dark" / "forget the theme".
struct ProfileWrite: Sendable, Equatable {
    let binding: ProfileSettingBinding
    let value: ProfileValue?
}

actor ProfileSyncEngine {
    /// The most changes in one send (the server refuses more with 413).
    static let maxChangesPerRequest = 200
    /// A send stays well under the server's 64 KiB body limit.
    static let maxBodyCharacters = 48 * 1024
    /// The most pages one read follows (the rest is read next time).
    static let maxPages = 40
    /// The most batches one sync sends.
    static let maxBatches = 20
    /// Refusals that will never succeed as sent, so the item must not stay queued.
    static let permanentRejections: Set<String> = [
        "unknown_key", "device_only", "not_profile_item", "invalid_value",
        "invalid_item_key", "value_too_large", "cap_reached", "not_opted_in"
    ]

    private let schema: ProfileSchema
    private let bindings: [ProfileSettingBinding]
    private let local: ProfileLocalSettings
    private let stateStore: ProfileSyncStateStore
    private let appVersion: String?
    private var running = false
    private var idleWaiters: [CheckedContinuation<Void, Never>] = []
    private var batchLimit = ProfileSyncEngine.maxChangesPerRequest

    init(
        schema: ProfileSchema,
        bindings: [ProfileSettingBinding] = ProfileSettingBindings.all,
        local: ProfileLocalSettings = ProfileLocalSettings(),
        stateStore: ProfileSyncStateStore = ProfileSyncStateStore(),
        appVersion: String? = nil
    ) {
        self.schema = schema
        self.bindings = bindings
        self.local = local
        self.stateStore = stateStore
        self.appVersion = appVersion
    }

    /// Reads, then scans and sends, for `userId`.
    func sync(userId: Int, transport: ProfileSyncTransport) async -> ProfileSyncOutcome {
        guard !running else { return .busy }
        running = true
        defer {
            running = false
            let waiting = idleWaiters
            idleWaiters = []
            for waiter in waiting { waiter.resume() }
        }

        var state = stateStore.load(userId: userId)
        do {
            // Scan BEFORE the read too, so a change made just now is queued first and the read cannot overwrite it.
            state.noteDeviceChanges(schema: schema, bindings: bindings, local: local)
            try await land([], state, transport)
            try await pull(&state, transport)
            try await ensureCurrent(transport)
            state.noteDeviceChanges(schema: schema, bindings: bindings, local: local)
            // The scan is landed before anything is sent: a scan that lands proves it read this person's settings.
            try await land([], state, transport)
            try await push(&state, userId: userId, transport)
            try await ensureCurrent(transport)
            try await land([], state, transport)
            return .done
        } catch let error as APIError {
            // After sign-out (or a different person signing in) nothing is written again.
            guard await transport.land([], state) else { return .failed }
            if case .server(let status, let message) = error, status == 409 {
                if message == ProfileSyncReason.paused.rawValue { return .paused }
                if message == ProfileSyncReason.disabled.rawValue || message == ProfileSyncReason.notReady.rawValue { return .off }
            }
            return .failed
        } catch {
            _ = await transport.land([], state)
            return .failed
        }
    }

    /// Returns once no run is going (sign-out waits here so a change made during a run is sent before it counts).
    func waitUntilIdle() async {
        while running { await withCheckedContinuation { idleWaiters.append($0) } }
    }

    /// Lands `writes` and `state`. A refusal ends the run.
    private func land(_ writes: [ProfileWrite], _ state: ProfileSyncState, _ transport: ProfileSyncTransport) async throws {
        guard await transport.land(writes, state) else { throw APIError.notSignedIn }
    }

    /// Stops the run (nothing more is requested, applied or saved) when the sign-in it started with is gone.
    private func ensureCurrent(_ transport: ProfileSyncTransport) async throws {
        guard await transport.isCurrent() else { throw APIError.notSignedIn }
    }

    // MARK: - Reading

    private func pull(_ state: inout ProfileSyncState, _ transport: ProfileSyncTransport) async throws {
        let needFull = !state.claimed
        var from = needFull ? 0 : state.cursor
        for _ in 0..<Self.maxPages {
            try await ensureCurrent(transport)
            let reply = try await transport.read(from)
            try await ensureCurrent(transport)
            let writes = apply(reply, &state)
            saveCursor(reply, &state)
            // A page is landed as soon as it is applied, so the device and the notebook agree after every page.
            try await land(writes, state, transport)
            from = reply.cursor
            if !reply.more {
                if needFull {
                    state.claimed = true            // the first full read is done
                    try await land([], state, transport)
                }
                return
            }
        }
        // More pages than one sync follows: the rest is read next time (the cursor already moved on).
    }

    /// Works out one reply's changes to the device, except settings still waiting in the outbox. Writes nothing itself.
    /// - Returns: the settings to put on the device, in order.
    private func apply(_ reply: ProfileSyncReply, _ state: inout ProfileSyncState) -> [ProfileWrite] {
        var writes: [ProfileWrite] = []
        for change in reply.changes {
            let id = change.section + "." + change.key
            if state.outbox[id] != nil { continue }                     // the person's newer choice wins
            guard let binding = bindings.first(where: { $0.id == id }), let entry = schema.entry(id: id) else { continue }
            if change.deleted {
                writes.append(ProfileWrite(binding: binding, value: nil))
                state.baseline[id] = ProfileBaselineEntry(value: nil)
            } else if let value = change.value, entry.validate(value) {
                writes.append(ProfileWrite(binding: binding, value: value))
                state.baseline[id] = ProfileBaselineEntry(value: value)
            }
            // A value this build cannot judge (or one that is not valid) is left on the account, untouched.
        }
        return writes
    }

    private func saveCursor(_ reply: ProfileSyncReply, _ state: inout ProfileSyncState) {
        guard reply.cursor >= 0 else { return }
        // The cursor only goes up, except when the server says it was too high (a restored backup).
        state.cursor = reply.resetCursor ? reply.cursor : Swift.max(state.cursor, reply.cursor)
    }

    // MARK: - Scanning (the one shared function: `ProfileSyncState.noteDeviceChanges`)

    // MARK: - Sending

    private func push(_ state: inout ProfileSyncState, userId: Int, _ transport: ProfileSyncTransport) async throws {
        for _ in 0..<Self.maxBatches {
            let batch = nextBatch(state)
            if batch.isEmpty { return }
            let request = ProfileSyncRequest(
                schemaVersion: schema.schemaVersion,
                appVersion: appVersion,
                cursor: state.cursor,
                changes: batch.map(\.change)
            )
            let reply: ProfileSyncReply
            try await ensureCurrent(transport)
            do {
                reply = try await transport.send(request)
                try await ensureCurrent(transport)
            } catch APIError.server(let status, _) where status == 413 {
                // Too big for one request: send half as many. A single change the server will never take is dropped.
                if batch.count <= 1 {
                    let only = batch[0]
                    state.outbox[only.id] = nil
                    state.baseline[only.id] = ProfileBaselineEntry(value: local.read(only.binding))
                } else {
                    batchLimit = Swift.max(1, batch.count / 2)
                }
                continue
            }
            // The server has the changes: an item leaves the outbox only if it has not changed since it was sent.
            for item in batch where state.outbox[item.id]?.seq == item.seq {
                state.outbox[item.id] = nil
                state.baseline[item.id] = ProfileBaselineEntry(value: item.change.operation == .set ? item.change.value : nil)
            }
            // A change the server will never accept as sent: do not keep retrying it (the value stays on the device).
            for rejection in reply.rejected where Self.permanentRejections.contains(rejection.reason) {
                let id = rejection.section + "." + rejection.key
                if let binding = bindings.first(where: { $0.id == id }), batch.contains(where: { $0.id == id }) {
                    state.baseline[id] = ProfileBaselineEntry(value: local.read(binding))
                }
            }
            let writes = apply(reply, &state)
            saveCursor(reply, &state)
            // Progress is landed after every batch.
            try await land(writes, state, transport)
            if reply.more { try await pull(&state, transport) }
        }
    }

    private struct BatchItem {
        let id: String
        let binding: ProfileSettingBinding
        let change: ProfileSyncChange
        let seq: Int
    }

    /// The next batch from the outbox (oldest first), within the change and size limits.
    private func nextBatch(_ state: ProfileSyncState) -> [BatchItem] {
        var batch: [BatchItem] = []
        var size = 0
        for (id, item) in state.outbox.sorted(by: { $0.value.seq < $1.value.seq }) {
            guard let binding = bindings.first(where: { $0.id == id }) else { continue }
            let change = ProfileSyncChange(
                section: binding.section,
                key: binding.key,
                operation: item.operation == "set" ? .set : .delete,
                value: item.operation == "set" ? item.value : nil
            )
            let length = ((try? JSONEncoder().encode(change))?.count ?? 100) + 1
            if !batch.isEmpty && (size + length > Self.maxBodyCharacters || batch.count >= batchLimit) { break }
            batch.append(BatchItem(id: id, binding: binding, change: change, seq: item.seq))
            size += length
        }
        return batch
    }
}
