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
            // The older queues of this person go too, once they signed out.
            try Self.removeOldSavedItemData(database, ownedBy: open.accountId)
            return true
        }
    }

    /// Closes the open account named by `openId`, removes what the account already has, and keeps what never reached
    /// it, out of sight, for 30 days (`OfflineStore+AccountHold.swift`). A waiting change whose mark is in `discarding`
    /// is the person's own "sign out anyway" and goes too; any other waiting change stays. Returns whether it did anything.
    @discardableResult
    public func leaveAccountKeepingUnsent(openId: String, discarding: Set<String> = [], now: Date = Date()) async throws -> Bool {
        try await dbQueue.write { database in
            guard let open = try AccountOnDeviceRecord.filter(Column("openId") == openId && Column("closedAt") == nil).fetchOne(database)
            else { return false }
            let owner = SavedOwner.account(open.accountId).rawValue
            try database.execute(sql: "UPDATE account_on_device SET closedAt = ? WHERE openId = ?", arguments: [now, openId])
            for table in ["saved_favorite", "saved_setlist"] {
                try database.execute(sql: "DELETE FROM \(table) WHERE owner = ? AND changeId = ''", arguments: [owner])
                for mark in discarding {
                    try database.execute(sql: "DELETE FROM \(table) WHERE owner = ? AND changeId = ?", arguments: [owner, mark])
                }
            }
            let remaining = try Int.fetchOne(database, sql: "SELECT (SELECT COUNT(*) FROM saved_favorite WHERE owner = ?) + (SELECT COUNT(*) FROM saved_setlist WHERE owner = ?)", arguments: [owner, owner]) ?? 0
            if remaining == 0 { try Self.removeOldSavedItemData(database, ownedBy: open.accountId) }
            return true
        }
    }

    /// The marks of every waiting change of `owner` (favourites and set lists).
    public func unsentChangeMarks(owner: SavedOwner) async throws -> Set<String> {
        try await dbQueue.read { database in
            let favorites = try String.fetchAll(database, sql: "SELECT changeId FROM saved_favorite WHERE owner = ? AND changeId <> ''", arguments: [owner.rawValue])
            let lists = try String.fetchAll(database, sql: "SELECT changeId FROM saved_setlist WHERE owner = ? AND changeId <> ''", arguments: [owner.rawValue])
            return Set(favorites + lists)
        }
    }

    /// Unsent items of accounts this device has no record of at all (neither open nor held). While the open sign-in's
    /// account number is not known they belong to the person who is signed in, so sign-out counts them. Items of an
    /// account that has a record are that account's, and are never counted for anyone else.
    public func unsentCountOfUnheldAccounts() async throws -> (favorites: Int, setlists: Int) {
        try await dbQueue.read { database in
            let held = "SELECT CAST(accountId AS TEXT) FROM account_on_device"
            let favorites = try Int.fetchOne(database, sql: "SELECT COUNT(*) FROM saved_favorite WHERE owner <> 'device' AND changeId <> '' AND owner NOT IN (\(held))") ?? 0
            let setlists = try Int.fetchOne(database, sql: "SELECT COUNT(*) FROM saved_setlist WHERE owner <> 'device' AND changeId <> '' AND owner NOT IN (\(held))") ?? 0
            return (favorites, setlists)
        }
    }

    /// Removes the rows of accounts that have no record at all on this device (and the older queues of that person).
    /// Rows held for an earlier person, and the device's own items, are never touched. Returns how many rows went.
    @discardableResult
    public func clearItemsWithoutRecord() async throws -> Int {
        try await dbQueue.write { database in
            let known = "SELECT CAST(accountId AS TEXT) FROM account_on_device"
            let owners = try String.fetchAll(database, sql: """
                SELECT owner FROM saved_favorite WHERE owner <> 'device' AND owner NOT IN (\(known))
                UNION SELECT owner FROM saved_setlist WHERE owner <> 'device' AND owner NOT IN (\(known))
                """)
            var removed = 0
            for owner in owners {
                try database.execute(sql: "DELETE FROM saved_favorite WHERE owner = ?", arguments: [owner])
                removed += database.changesCount
                try database.execute(sql: "DELETE FROM saved_setlist WHERE owner = ?", arguments: [owner])
                removed += database.changesCount
                if let id = Int(owner) { try Self.removeOldSavedItemData(database, ownedBy: id) }
            }
            return removed
        }
    }
}
