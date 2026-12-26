// AppRootViewModel+SetlistSend.swift
// IHFeatures
//
// ELI5: Sending the device's set lists to the account, one send at a time. A change made while a send is out waits
// for the next send, and an answer only clears the waiting entries that were part of the send it answers.
//
// DETAILED: #2300. `pushCurrentSetlistsToServer()` starts a chain of sends (`setlistSendTask`); a caller that arrives
// while the chain runs marks `setlistSendWanted` and waits for the chain's result, so exactly one request is out at a
// time and the newest state is always the last one sent. Every set-list change bumps a per-list number
// (`SyncStatusMonitor.setlistSeq`, from a clock that never resets) AFTER its queue entry is written. A send notes
// those numbers when it starts; when its answer arrives, an entry is removed only if its list's number has not moved
// since, and the account's lists replace the device's only if no change at all was made since the send began.
import Foundation
import IHAPI
import IHModels
import IHPersistence

/// Marks work that runs inside a send chain, so a nested call (for example one made while the chain re-reads who is
/// signed in) does not wait for the chain it is part of.
enum SetlistSendContext {
    @TaskLocal static var insideChain = false
}

extension AppRootViewModel {
    /// Attempts to push the device's CURRENT full `setlists` array to the server under `mode: .replace`, speaking
    /// set-list sync protocol 2 (#1661, #1675): it names the setlists deleted on purpose (`deleted`, always sent, even
    /// when empty) and quotes the server's last `syncedAt` reading (`since`). A no-op (returns `false`) while signed out.
    ///
    /// Only one send runs at a time. A call made while one is running asks for one more send afterwards and returns
    /// that chain's final result.
    ///
    /// - Returns: Whether the last send of the chain succeeded.
    @discardableResult
    func pushCurrentSetlistsToServer() async -> Bool {
        // Called from inside the running chain: that chain is already sending, and waiting for it would wait for itself.
        if SetlistSendContext.insideChain { return false }
        if let running = syncMonitor.setlistSendTask {
            syncMonitor.setlistSendWanted = true
            return await running.value
        }
        let task = Task { @MainActor [self] () -> Bool in
            var succeeded = false
            while true {
                syncMonitor.setlistSendWanted = false
                succeeded = await SetlistSendContext.$insideChain.withValue(true) { await sendSetlistsOnce() }
                guard succeeded, syncMonitor.setlistSendWanted else { break }
            }
            syncMonitor.setlistSendTask = nil
            return succeeded
        }
        syncMonitor.setlistSendTask = task
        return await task.value
    }

    /// One request carrying the device's lists and the waiting deletes.
    private func sendSetlistsOnce() async -> Bool {
        // Taken before anything is awaited: a change noted after this point is "newer" than this send.
        let sentSeqs = syncMonitor.setlistSeq
        let sentClock = syncMonitor.setlistSeqClock
        let session = syncMonitor.sessionNumber
        guard await isSignedInNow() else { await refreshSyncStatus(); return false }
        await resolveUnknownOwner()
        guard session == syncMonitor.sessionNumber else { return false }
        guard !sendsAreHeld else { await refreshSyncStatus(); return false }
        let userId = currentUser?.id
        var since = userId.flatMap { setlistSyncStateStore.syncedAt(forUser: $0) }
        // Without a recorded reading of the account's clock the lists are never sent: the account is read first.
        if since == nil, let userId {
            guard let reading = await readAccountBeforeFirstSend(userId: userId, session: session) else { return false }
            since = reading
        }
        let deleted = (try? await offlineStore.pendingDeletedSetlistIds()) ?? []
        // Phase A5: say how long ago each changed list was edited here, so the server keeps the newest change.
        let sent = setlists
        let ids = sent.map(\.id)
        let stampsSent = setlistEditStampStore.snapshot()
        let ages = setlistEditStampStore.ages(for: ids)
        let result: SetlistSyncResult
        do {
            result = try await apiClient.syncSetlists(sent, mode: .replace, since: since, deleted: deleted, ages: ages)
        } catch {
            guard session == syncMonitor.sessionNumber else { return false }
            await noteSyncFailure(error)
            return false
        }
        // A reply for a person who is no longer signed in writes nothing and clears nothing.
        guard session == syncMonitor.sessionNumber else { return false }
        // The server now holds what was sent; a change made while the call was in flight keeps its note. A list the
        // account reports as deleted keeps its note until its recovery copy is stored (see `absorbSetlistSyncResult`).
        let reportedDeleted = Set(result.tombstones.map(\.id))
        setlistEditStampStore.forget(ids.filter { !reportedDeleted.contains($0) }, unchangedSince: stampsSent)
        await absorbSetlistSyncResult(
            result, userId: userId, sentSeqs: sentSeqs, sentClock: sentClock, sent: sent, editedIds: Set(ages.keys)
        )
        await noteSyncSuccess()
        return true
    }

    /// Takes in everything a successful sync answered with.
    ///
    /// ELI5: "The server answered. If nothing changed here meanwhile, match our notebook to its list; either way,
    /// tick off only the waiting entries that were part of this send."
    ///
    /// DETAILED: When a change was made after the send began, the device's lists stay as they are (they already hold
    /// that change) and the account's answer is not written, so the next send carries the newer state. When nothing
    /// changed, the server's `setlists` are authoritative and replace the local cache; each tombstoned id is then
    /// deleted locally too. `syncedAt` is stored only when the server gave one and the answer was written.
    /// Conflicts are published for the screens; the refused edit is already undone because the server's copy is in
    /// `setlists`.
    private func absorbSetlistSyncResult(
        _ result: SetlistSyncResult, userId: Int?, sentSeqs: [String: Int], sentClock: Int, sent: [Setlist], editedIds: Set<String>
    ) async {
        let canReplace = syncMonitor.setlistSeqClock == sentClock
        let reportedDeleted = Set(result.tombstones.map(\.id))
        // A list edited here that the account reports as deleted is kept as a new list. Its copy is stored, queued and
        // shown BEFORE the original is removed, whether or not another change landed meanwhile, and its id comes from
        // the original's, so repeating this step after an interruption writes the same copy again.
        var recovered: [Setlist] = []
        var recoveredOriginals: Set<String> = []
        for tombstone in result.tombstones where editedIds.contains(tombstone.id) {
            guard let source = setlists.first(where: { $0.id == tombstone.id }) ?? sent.first(where: { $0.id == tombstone.id }) else { continue }
            let copy = Setlist(id: Self.recoveryCopyId(for: source.id), name: source.name, songs: source.songs, extras: source.extras)
            do {
                try await offlineStore.upsertSetlist(copy)
                try await offlineStore.enqueuePendingSetlistOp(PendingSetlistOp(setlistId: copy.id, operation: .upsert, snapshot: copy))
            } catch { continue }   // the original, its note and its queued entry all stay for the next send
            setlistEditStampStore.touch(copy.id)
            syncMonitor.noteSetlistChange(copy.id)
            setlists.removeAll { $0.id == copy.id }
            setlists.insert(copy, at: 0)
            recovered.append(copy)
            recoveredOriginals.insert(source.id)
        }
        if !recovered.isEmpty { syncMonitor.setlistSendWanted = true }
        let clockAfterRecovery = syncMonitor.setlistSeqClock
        if canReplace {
            // An edited list whose copy could not be stored stays where it is.
            let keptOriginals = sent.filter { editedIds.contains($0.id) && reportedDeleted.contains($0.id) && !recoveredOriginals.contains($0.id) }
            try? await offlineStore.replaceSetlists(with: result.setlists + recovered + keptOriginals)
            for tombstone in result.tombstones where !keptOriginals.contains(where: { $0.id == tombstone.id }) {
                try? await offlineStore.deleteSetlistLocally(tombstone.id)
            }
            if syncMonitor.setlistSeqClock == clockAfterRecovery {
                setlists = withoutHeldDeletes((try? await offlineStore.allSetlists()) ?? result.setlists)
                setlistConflicts = result.conflicts
                if let userId, let syncedAt = result.syncedAt {
                    setlistSyncStateStore.record(syncedAt, forUser: userId)
                }
            } else {
                // A change landed while the store was being written: keep the device's lists and write them back.
                for list in setlists { try? await offlineStore.upsertSetlist(list) }
            }
        } else {
            for id in recoveredOriginals {
                try? await offlineStore.deleteSetlistLocally(id)
                setlists.removeAll { $0.id == id }
            }
        }
        for id in recoveredOriginals {
            try? await offlineStore.dequeuePendingSetlistOp(setlistId: id)
            setlistEditStampStore.forget(id)
        }
        await dequeueSentSetlistOps(sentSeqs: sentSeqs)
    }

    /// The id of the kept copy of a list that was edited here and deleted elsewhere.
    static func recoveryCopyId(for id: String) -> String { id + "-kept" }

    /// Reads the account's lists and clock reading before a person's first send, so the send can say what it last saw.
    /// Lists with no waiting change take the account's version (or go, when the account reports them deleted); lists
    /// with a waiting change stay as they are. Returns the reading, or nil when it could not be taken (nothing sent).
    private func readAccountBeforeFirstSend(userId: Int, session: Int) async -> String? {
        let clockBefore = syncMonitor.setlistSeqClock
        let read: SetlistSyncResult
        do {
            read = try await apiClient.syncSetlists([], mode: .merge, since: nil, deleted: [], ages: [:])
        } catch {
            guard session == syncMonitor.sessionNumber else { return nil }
            await noteSyncFailure(error)
            return nil
        }
        guard session == syncMonitor.sessionNumber, let reading = read.syncedAt else { return nil }
        // A change made while the request was out: nothing is applied now; the chain sends again with the newer state.
        guard syncMonitor.setlistSeqClock == clockBefore else { syncMonitor.setlistSendWanted = true; return nil }
        var waiting = Set((try? await offlineStore.pendingSetlistOps())?.map(\.setlistId) ?? [])
        waiting.formUnion(setlistEditStampStore.snapshot().keys)
        let gone = Set(read.tombstones.map(\.id))
        let accountLists = Dictionary(read.setlists.map { ($0.id, $0) }, uniquingKeysWith: { first, _ in first })
        var merged: [Setlist] = []
        for list in setlists {
            if waiting.contains(list.id) {
                merged.append(list)
            } else if let theirs = accountLists[list.id] {
                merged.append(theirs)
            } else if !gone.contains(list.id) {
                merged.append(list)
            }
        }
        for theirs in read.setlists where !merged.contains(where: { $0.id == theirs.id }) { merged.append(theirs) }
        guard syncMonitor.setlistSeqClock == clockBefore else { syncMonitor.setlistSendWanted = true; return nil }
        try? await offlineStore.replaceSetlists(with: merged)
        setlists = withoutHeldDeletes(merged)
        setlistSyncStateStore.record(reading, forUser: userId)
        return reading
    }

    /// Removes the waiting entries that were part of the send, and only those: a list whose number moved on since the
    /// send began keeps its entry, and a list still inside its Undo time was not part of what was sent.
    private func dequeueSentSetlistOps(sentSeqs: [String: Int]) async {
        let held = Set(pendingSetlistDeletes.filter { !$0.isCommitting }.map(\.id))
        guard let ops = try? await offlineStore.pendingSetlistOps() else { return }
        for op in ops where !held.contains(op.setlistId) {
            let id = op.setlistId
            guard syncMonitor.setlistSeq[id] == sentSeqs[id] else { continue }
            try? await offlineStore.dequeuePendingSetlistOp(setlistId: id)
            // A change to this list landed while the entry was being removed: put its entry back.
            if syncMonitor.setlistSeq[id] != sentSeqs[id] {
                let current = setlists.first { $0.id == id }
                try? await offlineStore.enqueuePendingSetlistOp(
                    PendingSetlistOp(setlistId: id, operation: current == nil ? .delete : .upsert, snapshot: current)
                )
            }
        }
    }
}
