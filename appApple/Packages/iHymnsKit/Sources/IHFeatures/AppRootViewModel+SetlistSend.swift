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
        let since = userId.flatMap { setlistSyncStateStore.syncedAt(forUser: $0) }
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
        // The server now holds what was sent; a change made while the call was in flight keeps its note.
        setlistEditStampStore.forget(ids, unchangedSince: stampsSent)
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
        if syncMonitor.setlistSeqClock == sentClock {
            try? await offlineStore.replaceSetlists(with: result.setlists)
            var kept: [Setlist] = []
            for tombstone in result.tombstones {
                try? await offlineStore.deleteSetlistLocally(tombstone.id)
                // A list edited here that was deleted elsewhere is not dropped: the edited copy is kept as a new list.
                if editedIds.contains(tombstone.id), let edited = sent.first(where: { $0.id == tombstone.id }) {
                    kept.append(Setlist(id: Setlist.makeId(), name: edited.name, songs: edited.songs, extras: edited.extras))
                }
            }
            if syncMonitor.setlistSeqClock == sentClock {
                setlists = withoutHeldDeletes((try? await offlineStore.allSetlists()) ?? result.setlists)
                setlistConflicts = result.conflicts
                if let userId, let syncedAt = result.syncedAt {
                    setlistSyncStateStore.record(syncedAt, forUser: userId)
                }
                await keepEditedCopies(kept)
            } else {
                // A change landed while the store was being written: keep the device's lists and write them back.
                for list in setlists { try? await offlineStore.upsertSetlist(list) }
            }
        }
        await dequeueSentSetlistOps(sentSeqs: sentSeqs)
    }

    /// Saves each kept copy as a new list on the device and queues it, so the next send carries it to the account.
    private func keepEditedCopies(_ copies: [Setlist]) async {
        guard !copies.isEmpty else { return }
        for copy in copies {
            setlists.insert(copy, at: 0)
            try? await offlineStore.upsertSetlist(copy)
            setlistEditStampStore.touch(copy.id)
            try? await offlineStore.enqueuePendingSetlistOp(PendingSetlistOp(setlistId: copy.id, operation: .upsert, snapshot: copy))
            syncMonitor.noteSetlistChange(copy.id)
        }
        syncMonitor.setlistSendWanted = true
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
