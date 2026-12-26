import Foundation
import GRDB
import Testing
@testable import IHPersistence
import IHModels
@Suite("Old tables clean-up")
struct OldTablesOwnerTests {
    @Test("A device favourite matching a queued removal does not block the clean-up")
    func deviceRowDoesNotBlockRemovalCheck() throws {
        let q = try DatabaseQueue()
        try q.write { db in
            try db.create(table: "favorite_pending_op") { t in t.column("songId", .text); t.column("operation", .text) }
            try db.create(table: "saved_favorite") { t in t.column("owner", .text); t.column("songId", .text); t.column("isRemoved", .boolean) }
            try db.execute(sql: "INSERT INTO favorite_pending_op VALUES ('MP-1','remove')")
            try db.execute(sql: "INSERT INTO saved_favorite VALUES ('7','MP-1',1),('device','MP-1',0)")
        }
        let removed = try OfflineStore.removeOldSavedItemTablesIfCovered(q)
        #expect(removed)
    }
}
