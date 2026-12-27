// AppRootViewModel+SetlistUndo.swift
// IHFeatures
//
// ELI5: Deleting a set list is saved the moment it is tapped, and "Deleted ... Undo" shows for ten seconds. The ten
// seconds only delay SENDING the delete to the account. Undo puts the saved row back exactly as it was.
//
// DETAILED: #2300, decision D-065 rule A (plan `docs/plans/signout-edges-simplify-2300.md`), the Apple twin of the
// web's `deferAccountDelete` (W7, D-036). A tapped delete is at once an ordinary marked removal of its owner's set
// list (`OfflineStore.removeSetlistForUndo`), so counting, sign-out, the 30-day keep and sending all treat it like any
// other unsent change. Nothing about a delete lives only in memory except the offer to undo it (an entry plus a
// receipt). While an entry exists the worker holds that list's removal back (`heldForUndoSetlistIds()`); when the ten
// seconds end the entry is removed and the worker is asked to send. Undo cancels the timer first, restores through the
// receipt (which refuses if the removal was sent or replaced), and removes the entry last, so the worker cannot send
// in between. The offers end only at the start of sign-out preparation and when the owner on screen changes.
import Foundation
import IHLog
import IHModels
import IHPersistence

/// A set list that was just deleted and can still be brought back.
public struct PendingSetlistDelete: Sendable, Equatable, Identifiable {
    public var id: String { setlist.id }
    public let setlist: Setlist
    /// Whose set list it was when the delete was tapped.
    let owner: SavedOwner
    /// Set once the delete is saved. Undo is offered only when there is a receipt.
    var receipt: SetlistRemovalReceipt?
    /// True once the delete is saved and Undo can be offered.
    public var isUndoable: Bool { receipt != nil }
}

extension AppRootViewModel {
    /// Deletes `setlistId` (saved at once) and starts the Undo time. A no-op if it is not a known set list, is already
    /// waiting, or nothing can be edited right now. Returns the saving task so a test can wait for it.
    ///
    /// ELI5: "Delete this set list, but let me change my mind for ten seconds."
    @discardableResult
    public func requestDeleteSetlist(_ setlistId: String) -> Task<Void, Never>? {
        guard let list = setlists.first(where: { $0.id == setlistId }),
              !pendingSetlistDeletes.contains(where: { $0.id == setlistId }),
              let owner = syncMonitor.savedOwner else { return nil }
        // The entry exists BEFORE the save, so the worker holds this id back from the first moment.
        pendingSetlistDeletes.append(PendingSetlistDelete(setlist: list, owner: owner, receipt: nil))
        let task = Task { [weak self] in
            await self?.saveSetlistDelete(list.id, owner: owner)
            self?.setlistDeleteSaves.removeValue(forKey: list.id)
        }
        setlistDeleteSaves[list.id] = task
        return task
    }

    private func saveSetlistDelete(_ setlistId: String, owner: SavedOwner) async {
        guard await refreshAccountState().editOwner == owner,
              let saved = try? await offlineStore.removeSetlistForUndo(owner: owner, setlistId: setlistId) else {
            IHLog.auth.error("setlists: the delete could not be saved, so the set list stays")
            pendingSetlistDeletes.removeAll { $0.id == setlistId && $0.receipt == nil }
            return
        }
        show(saved.snapshot)
        guard let receipt = saved.receipt, let position = pendingSetlistDeletes.firstIndex(where: { $0.id == setlistId }) else {
            pendingSetlistDeletes.removeAll { $0.id == setlistId }
            return
        }
        pendingSetlistDeletes[position].receipt = receipt
        startUndoTimer(setlistId)
        await refreshSyncStatus()
    }

    private func startUndoTimer(_ setlistId: String) {
        let window = setlistUndoWindow
        setlistUndoTimers[setlistId]?.cancel()
        setlistUndoTimers[setlistId] = Task { [weak self] in
            try? await Task.sleep(for: window)
            guard !Task.isCancelled else { return }
            await self?.finishUndoOffer(setlistId)
        }
    }

    /// The ten seconds ended: the delete is an ordinary waiting change, so send it.
    private func finishUndoOffer(_ setlistId: String) async {
        setlistUndoTimers.removeValue(forKey: setlistId)
        guard pendingSetlistDeletes.contains(where: { $0.id == setlistId }) else { return }
        pendingSetlistDeletes.removeAll { $0.id == setlistId }
        await syncAccount()
    }

    /// Brings a just-deleted set list back. Nothing was sent, so nothing needs undoing on the account.
    ///
    /// ELI5: "Undo."
    public func undoDeleteSetlist(_ setlistId: String) async {
        guard let entry = pendingSetlistDeletes.first(where: { $0.id == setlistId }), let receipt = entry.receipt else { return }
        // The timer stops first; the entry goes last, so the worker cannot send in between. The restore runs in a task
        // kept under its own key, so sign-out can wait for an Undo that is still saving before it ends the offers.
        setlistUndoTimers.removeValue(forKey: setlistId)?.cancel()
        let key = Self.undoSaveKey(setlistId)
        let task = Task { [weak self] in
            await self?.carryOutUndo(setlistId, receipt: receipt)
            self?.setlistDeleteSaves.removeValue(forKey: key)
        }
        setlistDeleteSaves[key] = task
        await task.value
    }

    /// The key an Undo that is saving is kept under (next to the saves of deletes, which use the plain list id).
    static func undoSaveKey(_ setlistId: String) -> String { setlistId + "#undo" }

    private func carryOutUndo(_ setlistId: String, receipt: SetlistRemovalReceipt) async {
        do {
            if let snapshot = try await offlineStore.restoreSetlist(receipt) { show(snapshot) }
            pendingSetlistDeletes.removeAll { $0.id == setlistId }
            await refreshSyncStatus()
        } catch {
            IHLog.auth.error("setlists: Undo could not be saved, so the offer stays")
            if pendingSetlistDeletes.contains(where: { $0.id == setlistId }) { startUndoTimer(setlistId) }
        }
    }

    /// Ends every Undo offer without changing any saved item (the saved removals stay as ordinary waiting changes).
    func endSetlistUndoOffers() {
        for task in setlistUndoTimers.values { task.cancel() }
        setlistUndoTimers = [:]
        pendingSetlistDeletes = []
    }

    /// Waits, in a loop until none is left, for every delete or Undo that is still being saved. The caller then ends the
    /// offers with no `await` in between, so no save can start in the gap.
    func waitForSetlistDeleteSaves() async {
        while !setlistDeleteSaves.isEmpty {
            for task in Array(setlistDeleteSaves.values) { await task.value }
        }
    }
}
