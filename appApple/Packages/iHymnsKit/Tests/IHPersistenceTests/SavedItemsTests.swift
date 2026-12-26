// SavedItemsTests.swift
// IHPersistenceTests
//
// ELI5: Checks the saved favourites and set lists: quick edits all land, each owner sees only its own rows, and
// every older row arrives when the new tables are created.
//
// DETAILED: #2300 step S1. Each test names the change that must turn it red (plan section 8).
import Foundation
import GRDB
import Testing
@testable import IHPersistence
import IHModels

@Suite("Saved items store (#2300 S1)")
struct SavedItemsTests {
    private func song(_ raw: String, _ title: String = "T") throws -> SongID { try #require(SongID(rawValue: raw)) }

    private func favorite(_ raw: String, title: String = "T", at seconds: Double = 100) throws -> FavoriteSong {
        FavoriteSong(songId: try song(raw), title: title, songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date(timeIntervalSince1970: seconds))
    }

    private func entry(_ raw: String) throws -> SetlistSongEntry {
        SetlistSongEntry(songId: try song(raw), title: raw, songbookAbbreviation: "MP", number: 1)
    }

    @Test("20 quick edits in a row all land")
    func quickEditsAllLand() async throws {
        let store = try OfflineStore(path: nil)
        let owner = SavedOwner.account(7)
        _ = try await store.editSetlist(owner: owner, setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "A")) }
        let entries = try (0..<20).map { try entry("MP-\(1000 + $0)") }
        try await withThrowingTaskGroup(of: Void.self) { group in
            for item in entries {
                group.addTask {
                    _ = try await store.editSetlist(owner: owner, setlistId: "slist-a") { current in
                        guard var list = current else { return .unchanged }
                        list.songs.append(item)
                        return .save(list)
                    }
                }
            }
            try await group.waitForAll()
        }
        let rows = try await store.savedSetlistRows(owner: owner)
        #expect(rows.first?.setlist.songs.count == 20)
    }

    @Test("rows of another owner never appear in a snapshot, a count or a read")
    func ownersAreSeparate() async throws {
        let store = try OfflineStore(path: nil)
        _ = try await store.editFavorite(owner: .account(1), songId: try song("MP-1")) { _ in .save(try! favorite("MP-1")) }
        _ = try await store.editFavorite(owner: .account(2), songId: try song("MP-2")) { _ in .save(try! favorite("MP-2")) }
        _ = try await store.editSetlist(owner: .account(2), setlistId: "slist-x") { _ in .save(Setlist(id: "slist-x", name: "X")) }
        let one = try await store.savedItemsSnapshot(owner: .account(1))
        #expect(one.favorites.map(\.songId.rawValue) == ["MP-1"])
        #expect(one.setlists.isEmpty)
        #expect(one.unsentCount == 1)
        let rows = try await store.savedFavoriteRows(owner: .account(1))
        #expect(rows.count == 1)
    }

    @Test("an account edit is marked, a removal is a marked removed row, a device edit is never marked")
    func marksAndRemovals() async throws {
        let store = try OfflineStore(path: nil)
        let id = try song("MP-5")
        let added = try await store.editFavorite(owner: .account(3), songId: id) { _ in .save(try! favorite("MP-5")) }
        #expect(added.unsentCount == 1)
        let removed = try await store.editFavorite(owner: .account(3), songId: id) { _ in .remove }
        #expect(removed.favorites.isEmpty)
        let rows = try await store.savedFavoriteRows(owner: .account(3))
        #expect(rows.count == 1)
        #expect(rows[0].isRemoved && rows[0].isMarked)
        _ = try await store.editFavorite(owner: .device, songId: id) { _ in .save(try! favorite("MP-5")) }
        let deviceRows = try await store.savedFavoriteRows(owner: .device)
        #expect(deviceRows.count == 1 && !deviceRows[0].isMarked)
        let gone = try await store.editFavorite(owner: .device, songId: id) { _ in .remove }
        #expect(gone.deviceOnlyCount == 0)
    }

    @Test("snapshot numbers only rise")
    func numbersRise() async throws {
        let store = try OfflineStore(path: nil)
        let a = try await store.savedItemsSnapshot(owner: .device)
        let b = try await store.editSetlist(owner: .device, setlistId: "s") { _ in .save(Setlist(id: "s", name: "S")) }
        #expect(b.number > a.number)
    }

    @Test("Add to My Account marks device items and does not duplicate one the account already has")
    func moveToAccount() async throws {
        let store = try OfflineStore(path: nil)
        _ = try await store.editFavorite(owner: .device, songId: try song("MP-1")) { _ in .save(try! favorite("MP-1")) }
        _ = try await store.editFavorite(owner: .device, songId: try song("MP-2")) { _ in .save(try! favorite("MP-2")) }
        _ = try await store.editFavorite(owner: .account(9), songId: try song("MP-1")) { _ in .save(try! favorite("MP-1", title: "Account")) }
        _ = try await store.editSetlist(owner: .device, setlistId: "slist-d") { _ in .save(Setlist(id: "slist-d", name: "D")) }
        let snapshot = try await store.moveDeviceItemsToAccount(accountId: 9)
        #expect(snapshot.deviceOnlyCount == 0)
        #expect(Set(snapshot.favorites.map(\.songId.rawValue)) == ["MP-1", "MP-2"])
        #expect(snapshot.favorites.first { $0.songId.rawValue == "MP-1" }?.title == "Account")
        #expect(snapshot.setlists.map(\.id) == ["slist-d"])
        let rows = try await store.savedSetlistRows(owner: .account(9))
        #expect(rows[0].isMarked)
    }

    // MARK: - Migration v9

    private func oldDatabase(_ build: (DatabaseQueue) throws -> Void) throws -> String {
        let path = FileManager.default.temporaryDirectory.appendingPathComponent("saved-\(UUID().uuidString).sqlite").path
        let queue = try DatabaseQueue(path: path)
        try OfflineStore.makeMigrator().migrate(queue, upTo: "v8AddSetlistExtras")
        try build(queue)
        try queue.close()
        return path
    }

    private func fillOld(_ queue: DatabaseQueue) throws {
        try queue.write { database in
            try CachedFavorite(FavoriteSong(songId: SongID(rawValue: "MP-1")!, title: "One", songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date(timeIntervalSince1970: 10))).insert(database)
            try CachedFavorite(FavoriteSong(songId: SongID(rawValue: "MP-2")!, title: "Two", songbookAbbreviation: "MP", number: 2, tags: [], addedAt: Date(timeIntervalSince1970: 20))).insert(database)
            try PendingFavoriteOp(songId: SongID(rawValue: "MP-2")!, operation: .remove, favorite: nil, createdAt: Date(timeIntervalSince1970: 30)).insert(database)
            try PendingFavoriteOp(songId: SongID(rawValue: "MP-3")!, operation: .add, favorite: FavoriteSong(songId: SongID(rawValue: "MP-3")!, title: "Three", songbookAbbreviation: "MP", number: 3, tags: ["x"], addedAt: Date(timeIntervalSince1970: 40)), createdAt: Date(timeIntervalSince1970: 40)).insert(database)
            try CachedSetlist(Setlist(id: "slist-1", name: "One", updatedAt: "2026-01-01 00:00:00"), localUpdatedAt: Date(timeIntervalSince1970: 50)).insert(database)
            try CachedSetlist(Setlist(id: "slist-2", name: "Two"), localUpdatedAt: Date(timeIntervalSince1970: 60)).insert(database)
            try PendingSetlistOp(setlistId: "slist-2", operation: .delete, snapshot: nil, queuedAt: Date(timeIntervalSince1970: 70)).insert(database)
            try PendingSetlistOp(setlistId: "slist-3", operation: .upsert, snapshot: Setlist(id: "slist-3", name: "Three"), queuedAt: Date(timeIntervalSince1970: 80)).insert(database)
        }
    }

    @Test("every old row arrives, queued deletes become marked removed rows, and the old tables are then removed")
    func everyOldRowArrives() async throws {
        let path = try oldDatabase(fillOld)
        defer { try? FileManager.default.removeItem(atPath: path) }
        let store = try OfflineStore(path: path, legacyNotes: LegacySavedItemNotes(ownerId: 5, editStamps: ["slist-1": 55]))
        let favorites = try await store.savedFavoriteRows(owner: .account(5))
        #expect(favorites.map(\.favorite.songId.rawValue) == ["MP-1", "MP-2", "MP-3"])
        #expect(favorites.first { $0.favorite.songId.rawValue == "MP-1" }?.isMarked == false)
        let removed = try #require(favorites.first { $0.favorite.songId.rawValue == "MP-2" })
        #expect(removed.isRemoved && removed.isMarked)
        #expect(try #require(favorites.first { $0.favorite.songId.rawValue == "MP-3" }).isMarked)
        let lists = try await store.savedSetlistRows(owner: .account(5))
        #expect(lists.map(\.setlist.id) == ["slist-1", "slist-2", "slist-3"])
        let deleted = try #require(lists.first { $0.setlist.id == "slist-2" })
        #expect(deleted.isRemoved && deleted.isMarked)
        let first = try #require(lists.first { $0.setlist.id == "slist-1" })
        #expect(first.editedAt == Date(timeIntervalSince1970: 55))
        #expect(first.accountUpdatedAt == "2026-01-01 00:00:00")
        #expect(store.oldSavedItemTablesRemoved)
        #expect(try oldTablesPresent(path).isEmpty)
    }

    @Test("an old row with no new row keeps every old table (red if the check is dropped)")
    func uncoveredRowKeepsOldTables() async throws {
        let path = try oldDatabase(fillOld)
        defer { try? FileManager.default.removeItem(atPath: path) }
        // Bring the database to the copy step, then add an old row the copy never saw.
        try addUncoveredOldRow(path)
        let reopened = try OfflineStore(path: path)
        #expect(!reopened.oldSavedItemTablesRemoved)
        #expect(try oldTablesPresent(path).count == 4)
    }

    @Test("a covered old database loses the old tables on open, once")
    func coveredRowsRemoveOldTables() async throws {
        let path = try oldDatabase(fillOld)
        defer { try? FileManager.default.removeItem(atPath: path) }
        let first = try OfflineStore(path: path)
        #expect(first.oldSavedItemTablesRemoved)
        let second = try OfflineStore(path: path)
        #expect(second.oldSavedItemTablesRemoved)
        #expect(try await second.savedFavoriteRows(owner: .account(5)).isEmpty)
    }

    private func addUncoveredOldRow(_ path: String) throws {
        let queue = try DatabaseQueue(path: path)
        try OfflineStore.makeMigrator().migrate(queue, upTo: "v9CreateSavedItems")
        try queue.write { database in
            try CachedFavorite(FavoriteSong(songId: SongID(rawValue: "MP-77")!, title: "Seventy", songbookAbbreviation: "MP", number: 77, tags: [], addedAt: Date(timeIntervalSince1970: 5))).insert(database)
        }
        try queue.close()
    }

    private func oldTablesPresent(_ path: String) throws -> [String] {
        let queue = try DatabaseQueue(path: path)
        defer { try? queue.close() }
        return try queue.read { database in
            try ["favorite", "favorite_pending_op", "setlist", "setlist_pending_op"].filter { try database.tableExists($0) }
        }
    }

    @Test("with no recorded owner, or an open question, or set-aside items, rows become device rows and are not marked")
    func noOwnerMeansDevice() async throws {
        let aside = try favorite("MP-9", title: "Aside")
        for notes in [
            LegacySavedItemNotes(ownerId: nil),
            LegacySavedItemNotes(ownerId: 5, hasUnansweredAsk: true, setAsideFavorites: [aside]),
        ] {
            let path = try oldDatabase(fillOld)
            defer { try? FileManager.default.removeItem(atPath: path) }
            let store = try OfflineStore(path: path, legacyNotes: notes)
            let device = try await store.savedFavoriteRows(owner: .device)
            #expect(device.allSatisfy { !$0.isMarked })
            #expect(device.map(\.favorite.songId.rawValue).contains("MP-1"))
            #expect(!device.map(\.favorite.songId.rawValue).contains("MP-2"))
            #expect(try await store.savedFavoriteRows(owner: .account(5)).isEmpty)
            if !notes.setAsideFavorites.isEmpty { #expect(device.map(\.favorite.songId.rawValue).contains("MP-9")) }
        }
    }
}
