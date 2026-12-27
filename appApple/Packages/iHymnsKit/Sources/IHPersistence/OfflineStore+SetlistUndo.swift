// OfflineStore+SetlistUndo.swift
// IHPersistence
//
// ELI5: Deleting a set list is saved straight away, and hands back a receipt. "Undo" shows the receipt: if the
// list is still deleted in exactly the way the receipt says, the earlier copy is put back as it was.
//
// DETAILED: #2300, decision D-065 (plan `docs/plans/signout-edges-simplify-2300.md`, rule A). The removal is an
// ordinary marked change of its owner, so counting, sign-out, the 30-day keep and sending all treat it like any other
// unsent change. Undo is allowed only while the stored row is still removed AND still carries the receipt's mark: a
// removal that was sent, replaced or changed since is left alone. Putting the earlier row back keeps its earlier mark
// and time, so a list that was fully saved is fully saved again and nothing is sent. Nothing here makes a request.
import Foundation
import GRDB
import IHModels

/// What `removeSetlistForUndo` hands back so a later Undo can be checked and carried out.
public struct SetlistRemovalReceipt: Sendable, Equatable {
    public let owner: SavedOwner
    public let setlistId: String
    /// The row as it was before the delete.
    let earlier: SavedSetlistRecord
    /// The mark the removal was given (empty for a device-only list, which has no row after a delete).
    let removalChangeId: String
}

extension OfflineStore {
    /// Removes the stored set list as an ordinary edit would and returns the receipt. No row to remove: no receipt.
    public func removeSetlistForUndo(
        owner: SavedOwner, setlistId: String, now: Date = Date()
    ) async throws -> (snapshot: SavedItemsSnapshot, receipt: SetlistRemovalReceipt?) {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            let key = ["owner": owner.rawValue, "setlistId": setlistId]
            var receipt: SetlistRemovalReceipt?
            if var record = try SavedSetlistRecord.fetchOne(database, key: key), !record.isRemoved {
                let earlier = record
                if owner.isDevice {
                    try record.delete(database)
                    receipt = SetlistRemovalReceipt(owner: owner, setlistId: setlistId, earlier: earlier, removalChangeId: "")
                } else {
                    record.isRemoved = true
                    record.changeId = Self.newChangeId(for: owner)
                    record.editedAt = now
                    try record.update(database)
                    receipt = SetlistRemovalReceipt(owner: owner, setlistId: setlistId, earlier: earlier, removalChangeId: record.changeId)
                }
            }
            return (try Self.snapshot(database, owner: owner, number: clock.next()), receipt)
        }
    }

    /// Puts the earlier row back, only if the stored row is still the removal the receipt names. Nil means nothing was
    /// changed (the removal was sent, replaced or changed, or the list id is taken again).
    public func restoreSetlist(_ receipt: SetlistRemovalReceipt) async throws -> SavedItemsSnapshot? {
        let clock = savedItemsClock
        return try await dbQueue.write { database in
            let key = ["owner": receipt.owner.rawValue, "setlistId": receipt.setlistId]
            let stored = try SavedSetlistRecord.fetchOne(database, key: key)
            if receipt.owner.isDevice {
                guard stored == nil else { return nil }
                try receipt.earlier.insert(database)
            } else {
                guard let stored, stored.isRemoved, stored.changeId == receipt.removalChangeId else { return nil }
                var back = receipt.earlier
                back.accountUpdatedAt = stored.accountUpdatedAt
                try back.update(database)
            }
            return try Self.snapshot(database, owner: receipt.owner, number: clock.next())
        }
    }

    /// Read-only: is this set list still removed with exactly this mark? The worker asks just before it sends a
    /// removal, so an Undo that finished a moment ago is seen and the removal is not sent.
    public func isStillRemoved(owner: SavedOwner, setlistId: String, changeId: String) async throws -> Bool {
        try await dbQueue.read { database in
            let key = ["owner": owner.rawValue, "setlistId": setlistId]
            guard let stored = try SavedSetlistRecord.fetchOne(database, key: key) else { return false }
            return stored.isRemoved && stored.changeId == changeId
        }
    }
}
