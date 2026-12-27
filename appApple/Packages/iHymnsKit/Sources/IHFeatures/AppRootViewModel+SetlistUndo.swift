// AppRootViewModel+SetlistUndo.swift
// IHFeatures
//
// ELI5: Deleting a set list now shows "Deleted ... Undo" for ten seconds. Until the ten seconds are up nothing
// has really been deleted: the set list is only hidden, and Undo shows it again. After that the delete is
// carried out the normal way, and the account keeps a copy for 30 days under "Recently deleted".
//
// DETAILED: #2300 phase A5, the Apple twin of the web's `deferAccountDelete` (W7, D-036). The hidden list stays
// in the local cache and is removed from `setlists` only (`withoutHeldDeletes`), so a refresh from the server
// during the ten seconds cannot bring it back on screen. Undo puts the held copy back at its old place and
// cancels the timer; it sends nothing, because nothing was ever sent. The real delete marks the stored
// set list as removed (`removeStoredSetlist`) and the worker sends it. If the app is closed in
// the ten seconds the set list simply stays (the safe side: the last good copy is never lost). Signing out
// carries every waiting delete out first (`commitPendingSetlistDeletes()` is called by `prepareSignOut()`), so
// a delete the person already chose is counted and sent, never quietly dropped.
import Foundation
import IHPersistence
import IHModels

/// A set list that was just deleted and can still be brought back.
public struct PendingSetlistDelete: Sendable, Equatable, Identifiable {
    public var id: String { setlist.id }
    public let setlist: Setlist
    /// Where it sat in the list, so Undo puts it back in the same place.
    public let index: Int
    /// Whose set list it was when the delete was chosen. A delete that comes due for anyone else is dropped.
    let owner: SavedOwner?
    /// True once the delete is being carried out: Undo is no longer offered and is refused.
    public internal(set) var isCommitting = false
}

extension AppRootViewModel {
    /// `setlists` without the ones still inside their Undo time.
    func withoutHeldDeletes(_ lists: [Setlist]) -> [Setlist] {
        guard !pendingSetlistDeletes.isEmpty else { return lists }
        let held = Set(pendingSetlistDeletes.map(\.id))
        return lists.filter { !held.contains($0.id) }
    }

    /// Hides `setlistId` and starts the Undo time. A no-op if it is not a known set list or is already waiting.
    ///
    /// ELI5: "Delete this set list, but let me change my mind for ten seconds."
    public func requestDeleteSetlist(_ setlistId: String) {
        guard let index = setlists.firstIndex(where: { $0.id == setlistId }),
              !pendingSetlistDeletes.contains(where: { $0.id == setlistId }) else { return }
        let held = PendingSetlistDelete(setlist: setlists[index], index: index, owner: syncMonitor.savedOwner)
        setlists.remove(at: index)
        pendingSetlistDeletes.append(held)
        let window = setlistUndoWindow
        setlistUndoTimers[setlistId] = Task { [weak self] in
            try? await Task.sleep(for: window)
            guard !Task.isCancelled else { return }
            await self?.commitSetlistDelete(setlistId, cancelTimer: false)
        }
    }

    /// Brings a just-deleted set list back (nothing was sent, so nothing needs undoing on the server).
    ///
    /// ELI5: "Undo."
    public func undoDeleteSetlist(_ setlistId: String) async {
        guard let position = pendingSetlistDeletes.firstIndex(where: { $0.id == setlistId && !$0.isCommitting }) else { return }
        let held = pendingSetlistDeletes.remove(at: position)
        setlistUndoTimers.removeValue(forKey: setlistId)?.cancel()
        guard !setlists.contains(where: { $0.id == setlistId }) else { return }
        // The stored set list was never changed while it was hidden, so Undo shows it again and saves nothing.
        setlists.insert(held.setlist, at: min(held.index, setlists.count))
    }

    /// Carries one waiting delete out for real (its time ran out, or the person is signing out).
    /// `cancelTimer` is false when the timer itself is the caller: cancelling the running task would cancel the
    /// very request this sends.
    func commitSetlistDelete(_ setlistId: String, cancelTimer: Bool = true) async {
        guard let position = pendingSetlistDeletes.firstIndex(where: { $0.id == setlistId }) else { return }
        // From here Undo is not offered or accepted: the delete is being carried out.
        // A delete chosen under one person never touches another's lists: if the owner on screen changed, it is dropped.
        let chosenUnder = pendingSetlistDeletes[position].owner
        guard let chosenUnder, chosenUnder == syncMonitor.savedOwner else {
            pendingSetlistDeletes.remove(at: position)
            setlistUndoTimers.removeValue(forKey: setlistId)?.cancel()
            return
        }
        pendingSetlistDeletes[position].isCommitting = true
        let timer = setlistUndoTimers.removeValue(forKey: setlistId)
        if cancelTimer { timer?.cancel() }
        // The set list stays "held" while the delete runs, so a refresh in between cannot show it again.
        // The owner is checked again inside the edit, after the account state is refreshed and just before the delete.
        await removeStoredSetlist(setlistId, expectingOwner: chosenUnder)
        pendingSetlistDeletes.removeAll { $0.id == setlistId }
    }

    /// Carries every waiting delete out now.
    public func commitPendingSetlistDeletes() async {
        for held in pendingSetlistDeletes { await commitSetlistDelete(held.id) }
    }

    /// Stops every Undo timer without deleting anything (the local data is being cleared anyway).
    func cancelSetlistUndoTimers() {
        for task in setlistUndoTimers.values { task.cancel() }
        setlistUndoTimers = [:]
    }
}
