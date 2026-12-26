// OfflineStore+AccountHold.swift
// IHPersistence
//
// ELI5: What happens to an earlier person's saved items when someone else signs in. What the account already has
// leaves the device. What never reached the account stays out of sight for 30 days, for that person only, and is then
// deleted.
//
// DETAILED: #2300 plan section 4 and decision D-061 (A1, step S8). A "held" item is an ordinary saved row whose owner
// is not the account that is open: every read, count and send names the open account as owner, so a held row is never
// shown, counted or sent for anyone else. The hold starts when the earlier account's record is closed (`closedAt`).
// When the same person signs in again the hold ends and the rows are theirs again. `expireHeldItems` deletes whatever
// is older than 30 days. Nothing here makes a network request. Items kept only on the device are never touched.
import Foundation
import GRDB

extension OfflineStore {
    /// How long an earlier person's unsent changes are kept out of sight.
    public static let heldItemsDays = 30

    /// For every other account that has items: removes the rows the account already has (no mark) and, when unsent rows
    /// remain, makes sure a closed record exists so the 30 days are counted. Runs inside the caller's transaction.
    static func holdOtherAccounts(_ database: Database, except accountId: Int, now: Date) throws {
        let keep = SavedOwner.account(accountId).rawValue
        let owners = try String.fetchAll(database, sql: """
            SELECT owner FROM saved_favorite WHERE owner NOT IN ('device', ?)
            UNION SELECT owner FROM saved_setlist WHERE owner NOT IN ('device', ?)
            """, arguments: [keep, keep])
        for owner in owners {
            try database.execute(sql: "DELETE FROM saved_favorite WHERE owner = ? AND changeId = ''", arguments: [owner])
            try database.execute(sql: "DELETE FROM saved_setlist WHERE owner = ? AND changeId = ''", arguments: [owner])
            let remaining = try Int.fetchOne(database, sql: """
                SELECT (SELECT COUNT(*) FROM saved_favorite WHERE owner = ?) + (SELECT COUNT(*) FROM saved_setlist WHERE owner = ?)
                """, arguments: [owner, owner]) ?? 0
            guard remaining > 0, let heldId = Int(owner) else { continue }
            let hasRecord = try AccountOnDeviceRecord.filter(Column("accountId") == heldId).fetchCount(database) > 0
            if !hasRecord {
                try AccountOnDeviceRecord(openId: UUID().uuidString, accountId: heldId, signInMark: "", openedAt: now, closedAt: now)
                    .insert(database)
            }
        }
    }

    /// Deletes held items that have been out of sight for 30 days or more, and their closed records. Returns how many
    /// items were removed. The account that is open, and the device's own items, are never touched.
    @discardableResult
    public func expireHeldItems(now: Date = Date()) async throws -> Int {
        let cutoff = now.addingTimeInterval(-Double(Self.heldItemsDays) * 86_400)
        return try await dbQueue.write { database in
            let open = try AccountOnDeviceRecord.filter(Column("closedAt") == nil).fetchOne(database)?.accountId
            var removed = 0
            let due = try AccountOnDeviceRecord.filter(Column("closedAt") != nil && Column("closedAt") <= cutoff).fetchAll(database)
            for record in due where record.accountId != open {
                let owner = SavedOwner.account(record.accountId).rawValue
                try database.execute(sql: "DELETE FROM saved_favorite WHERE owner = ?", arguments: [owner])
                removed += database.changesCount
                try database.execute(sql: "DELETE FROM saved_setlist WHERE owner = ?", arguments: [owner])
                removed += database.changesCount
                try database.execute(sql: "DELETE FROM account_on_device WHERE openId = ?", arguments: [record.openId])
            }
            return removed
        }
    }

    /// Removes every trace of an account from this device: its items, held or not, and its records. Used when the account
    /// is deleted. Items kept only on this device are not the account's and stay.
    public func forgetAccount(accountId: Int) async throws {
        try await dbQueue.write { database in
            let owner = SavedOwner.account(accountId).rawValue
            try database.execute(sql: "DELETE FROM saved_favorite WHERE owner = ?", arguments: [owner])
            try database.execute(sql: "DELETE FROM saved_setlist WHERE owner = ?", arguments: [owner])
            try database.execute(sql: "DELETE FROM account_on_device WHERE accountId = ?", arguments: [accountId])
            try Self.removeOldSavedItemData(database, ownedBy: accountId)
        }
    }
}

extension OfflineStore {
    /// Closes the database so every later read and write fails. For tests only (internal): it is how a test shows
    /// that a count that cannot be read is treated as unknown, never as zero.
    func closeDatabaseForTesting() throws {
        try dbQueue.close()
    }
}
