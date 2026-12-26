// OfflineStore+AccountLeave.swift
// IHPersistence
//
// ELI5: When a person signs out, their account is closed on this device and their saved items go with it.
//
// DETAILED: #2300 plan section 4 ("signs out"). One all-or-nothing database write: it only acts when `openId` is
// still the account that is open, so a late call for an earlier sign-in changes nothing. Items kept only on this
// device are never touched. Step S8 builds the rest of leaving (an expired sign-in, a different person, the 30-day
// hold) on top of this.
import Foundation
import GRDB

extension OfflineStore {
    /// Closes the open account named by `openId` and removes that account's items. Returns whether it did anything.
    @discardableResult
    public func leaveAccount(openId: String, now: Date = Date()) async throws -> Bool {
        try await dbQueue.write { database in
            guard let open = try AccountOnDeviceRecord.filter(Column("openId") == openId && Column("closedAt") == nil).fetchOne(database)
            else { return false }
            let owner = SavedOwner.account(open.accountId).rawValue
            try database.execute(sql: "DELETE FROM saved_favorite WHERE owner = ?", arguments: [owner])
            try database.execute(sql: "DELETE FROM saved_setlist WHERE owner = ?", arguments: [owner])
            try database.execute(sql: "UPDATE account_on_device SET closedAt = ? WHERE openId = ?", arguments: [now, openId])
            return true
        }
    }
}
