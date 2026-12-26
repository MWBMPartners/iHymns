// OfflineStore+OldTables.swift
// IHPersistence
//
// ELI5: Removes the four OLD favourites and set-list tables, but only when every old row has a matching new row.
// If even one old row has no new one, nothing is removed and the old tables stay as they are.
//
// DETAILED: #2300 plan section 7 step 5 (build step S10). Migration v9 COPIED the old rows into `saved_favorite` and
// `saved_setlist`. This check runs right after the migrator, inside one database transaction, and removes the old
// tables only if it finds no old row without a new one. A removed item still counts as covered: a queued removal is
// covered by a removed row, or by there being no live row left for that item. The check runs on every open until it
// passes, so a skipped removal is tried again later and nothing is lost in the meantime. Once the tables are gone the
// check does nothing. The result is kept in `oldSavedItemTablesRemoved` so the app can forget its older notes (which
// the copy needed) only when the tables are really gone.
import Foundation
import GRDB

extension OfflineStore {
    static let oldSavedItemTables = ["favorite_pending_op", "favorite", "setlist_pending_op", "setlist"]

    /// How many old rows have no new row. Zero means every old row is covered. Reads only.
    static func oldRowsWithoutNewRow(_ database: Database) throws -> Int {
        var missing = 0
        if try database.tableExists("favorite") {
            missing += try Int.fetchOne(database, sql: """
                SELECT COUNT(*) FROM favorite f WHERE NOT EXISTS (SELECT 1 FROM saved_favorite s WHERE s.songId = f.songId)
                  AND NOT (\(try database.tableExists("favorite_pending_op") ? "EXISTS (SELECT 1 FROM favorite_pending_op p WHERE p.songId = f.songId AND p.operation <> 'add')" : "0"))
                """) ?? 0
        }
        if try database.tableExists("favorite_pending_op") {
            // An add is covered by any new row for the song. A removal is covered unless a live (not removed) row of an account is
            // still there: a removal made for the device itself deleted its row, so a device row never blocks the check.
            missing += try Int.fetchOne(database, sql: """
                SELECT COUNT(*) FROM favorite_pending_op p WHERE
                  (p.operation = 'add' AND NOT EXISTS (SELECT 1 FROM saved_favorite s WHERE s.songId = p.songId))
                  OR (p.operation <> 'add' AND EXISTS (SELECT 1 FROM saved_favorite s WHERE s.songId = p.songId AND s.isRemoved = 0 AND s.owner <> 'device'))
                """) ?? 0
        }
        if try database.tableExists("setlist") {
            missing += try Int.fetchOne(database, sql: """
                SELECT COUNT(*) FROM setlist l WHERE NOT EXISTS (SELECT 1 FROM saved_setlist s WHERE s.setlistId = l.setlistId)
                  AND NOT (\(try database.tableExists("setlist_pending_op") ? "EXISTS (SELECT 1 FROM setlist_pending_op p WHERE p.setlistId = l.setlistId AND p.operation <> 'upsert')" : "0"))
                """) ?? 0
        }
        if try database.tableExists("setlist_pending_op") {
            missing += try Int.fetchOne(database, sql: """
                SELECT COUNT(*) FROM setlist_pending_op p WHERE
                  (p.operation = 'upsert' AND NOT EXISTS (SELECT 1 FROM saved_setlist s WHERE s.setlistId = p.setlistId))
                  OR (p.operation <> 'upsert' AND EXISTS (SELECT 1 FROM saved_setlist s WHERE s.setlistId = p.setlistId AND s.isRemoved = 0 AND s.owner <> 'device'))
                """) ?? 0
        }
        return missing
    }

    /// Removes the old tables when every old row has a new one. Returns true when they are gone (now or already),
    /// false when the check found an old row without a new one (nothing is removed then).
    static func removeOldSavedItemTablesIfCovered(_ queue: DatabaseQueue) throws -> Bool {
        try queue.write { database in
            let present = try oldSavedItemTables.filter { try database.tableExists($0) }
            if present.isEmpty { return true }
            guard try oldRowsWithoutNewRow(database) == 0 else { return false }
            for table in present { try database.drop(table: table) }
            return true
        }
    }

    /// Whether any of the four old tables is still there.
    public func oldSavedItemTablesPresent() async throws -> Bool {
        try await dbQueue.read { database in try Self.oldSavedItemTables.contains { try database.tableExists($0) } }
    }

    /// Removes the old tables when `accountId` is the person whose old rows they hold (recorded once inside the copy
    /// migration). Runs inside the caller's transaction. Does nothing for any other account or when nothing was recorded.
    static func removeOldSavedItemData(_ database: Database, ownedBy accountId: Int) throws {
        guard try database.tableExists("legacy_copy_note"),
              try Int.fetchOne(database, sql: "SELECT ownerId FROM legacy_copy_note LIMIT 1") == accountId else { return }
        for table in oldSavedItemTables where try database.tableExists(table) { try database.drop(table: table) }
        try database.execute(sql: "UPDATE legacy_copy_note SET ownerId = NULL")
    }
}
