// AccountSyncFollowUpStoreTests.swift
// IHPersistenceTests
//
// ELI5: Checks the store side of the follow-up fixes: what "Add to My Account" does with a device item that clashes with
// the account's, the copy made after a list was deleted elsewhere, counting items of an account whose number is not known,
// removing the older tables when their person leaves, and that tags and extra fields survive every route.
import Foundation
import GRDB
import Testing
@testable import IHPersistence
import IHModels

@Suite("Account sync follow-up (store)")
struct AccountSyncFollowUpStoreTests {
    private func song(_ raw: String) throws -> SongID { try #require(SongID(rawValue: raw)) }

    private func favorite(_ raw: String, tags: [String] = []) throws -> FavoriteSong {
        FavoriteSong(songId: try song(raw), title: "T", songbookAbbreviation: "MP", number: 1, tags: tags, addedAt: Date(timeIntervalSince1970: 100))
    }

    private func entry(_ raw: String) throws -> SetlistSongEntry {
        SetlistSongEntry(songId: try song(raw), title: raw, songbookAbbreviation: "MP", number: 1)
    }

    // MARK: - Add to My Account

    @Test("Add: a device list with the same id and different songs stays as a new unsent list")
    func addKeepsClashingList() async throws {
        let store = try OfflineStore(path: nil)
        _ = try await store.editSetlist(owner: .device, setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "Mine", songs: [try! entry("MP-1")])) }
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        _ = try await store.applySetlistsRead(openId: account.openId, account: [Setlist(id: "slist-a", name: "Mine", songs: [try entry("MP-2")], updatedAt: "2026-12-25 09:00:00")])
        _ = try await store.moveDeviceItemsToAccount(accountId: 7)
        let rows = try await store.savedSetlistRows(owner: account.owner)
        #expect(rows.count == 2)
        let original = try #require(rows.first { $0.setlist.id == "slist-a" })
        #expect(original.setlist.songs.map(\.songId.rawValue) == ["MP-2"] && !original.isMarked)
        let copy = try #require(rows.first { $0.setlist.id != "slist-a" })
        #expect(copy.setlist.name == "Mine (from this device)" && copy.isMarked)
        #expect(copy.setlist.songs.map(\.songId.rawValue) == ["MP-1"])
        #expect(try await store.deviceOnlyCounts().setlists == 0)
    }

    @Test("Add: a device list that matches the account's copy is not duplicated")
    func addDoesNotDuplicateSameList() async throws {
        let store = try OfflineStore(path: nil)
        _ = try await store.editSetlist(owner: .device, setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "Same", songs: [try! entry("MP-1")])) }
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        _ = try await store.applySetlistsRead(openId: account.openId, account: [Setlist(id: "slist-a", name: "Same", songs: [try entry("MP-1")], updatedAt: "2026-12-25 09:00:00")])
        _ = try await store.moveDeviceItemsToAccount(accountId: 7)
        let rows = try await store.savedSetlistRows(owner: account.owner)
        #expect(rows.count == 1 && !rows[0].isMarked)
    }

    @Test("Add: a favourite the account has keeps the device's tags too, and only a real change is marked")
    func addMergesFavouriteTags() async throws {
        let store = try OfflineStore(path: nil)
        _ = try await store.editFavorite(owner: .device, songId: try song("MP-1")) { _ in .save(try! favorite("MP-1", tags: ["b"])) }
        _ = try await store.editFavorite(owner: .device, songId: try song("MP-2")) { _ in .save(try! favorite("MP-2", tags: ["x"])) }
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        _ = try await store.applyFavoritesRead(openId: account.openId, account: [FavoriteEntry(songId: try song("MP-1"), tags: ["a"]), FavoriteEntry(songId: try song("MP-2"), tags: ["x"])])
        _ = try await store.moveDeviceItemsToAccount(accountId: 7)
        let rows = try await store.savedFavoriteRows(owner: account.owner)
        let one = try #require(rows.first { $0.favorite.songId.rawValue == "MP-1" })
        #expect(one.favorite.tags == ["a", "b"] && one.isMarked)
        let two = try #require(rows.first { $0.favorite.songId.rawValue == "MP-2" })
        #expect(two.favorite.tags == ["x"] && !two.isMarked)
    }

    // MARK: - A copy after a deletion elsewhere

    @Test("A copy made after a deletion elsewhere drops the expiry and share fields but keeps the rest")
    func copyDropsOwnFields() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        let extras: [String: JSONValue] = [
            "expiresAt": .string("2026-12-01 00:00:00"), "shareId": .string("abc"), "collaborators": .array([.integer(3)]),
            "plan": .object(["slots": .array([.string("a")])]),
        ]
        _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "A", extras: extras)) }
        let row = try #require(try await store.savedSetlistRows(owner: account.owner).first)
        _ = try await store.applySetlistSendAnswer(
            openId: account.openId, sent: SentSetlist(setlist: row.setlist, changeId: row.changeId),
            result: SetlistSyncResult(setlists: [], tombstones: [SetlistTombstone(id: "slist-a", deletedAt: "2026-12-01 00:00:00", reason: "expired")])
        )
        let copy = try #require(try await store.savedSetlistRows(owner: account.owner).first)
        #expect(copy.setlist.id != "slist-a")
        #expect(Set(copy.setlist.extras.keys) == ["plan"])
    }

    // MARK: - Sign-out while connecting

    @Test("Items of an account with no hold are counted and cleared; held and device items are left")
    func unheldCountAndClear() async throws {
        let store = try OfflineStore(path: nil)
        // Account 8 is held for an earlier person: it has a closed record.
        _ = try await store.openAccount(accountId: 8, signInMark: "m8")
        _ = try await store.editSetlist(owner: .account(8), setlistId: "slist-h") { _ in .save(Setlist(id: "slist-h", name: "Held")) }
        let open = try #require(try await store.openAccount())
        _ = try await store.closeAccount(openId: open.openId)
        // Account 7 has no record at all (as when its number was not known).
        _ = try await store.editSetlist(owner: .account(7), setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "Unsent")) }
        _ = try await store.editFavorite(owner: .account(7), songId: try song("MP-1")) { _ in .save(try! favorite("MP-1")) }
        _ = try await store.editFavorite(owner: .device, songId: try song("MP-2")) { _ in .save(try! favorite("MP-2")) }
        let counts = try await store.unsentCountOfUnheldAccounts()
        #expect(counts.favorites == 1 && counts.setlists == 1)
        let removed = try await store.clearItemsWithoutRecord()
        #expect(removed == 2)
        #expect(try await store.savedSetlistRows(owner: .account(8)).count == 1)
        #expect(try await store.savedFavoriteRows(owner: .device).count == 1)
        #expect(try await store.savedSetlistRows(owner: .account(7)).isEmpty)
    }

    // MARK: - Older tables

    private func databaseWithOldTables(owner: Int?) throws -> String {
        let path = FileManager.default.temporaryDirectory.appendingPathComponent("old-\(UUID().uuidString).sqlite").path
        let queue = try DatabaseQueue(path: path)
        try OfflineStore.makeMigrator().migrate(queue, upTo: "v8AddSetlistExtras")
        try OfflineStore.makeMigrator(legacyNotes: LegacySavedItemNotes(ownerId: owner)).migrate(queue, upTo: "v9CreateSavedItems")
        // An old row the copy never saw, so the clean-up on open keeps the old tables.
        try queue.write { database in
            try CachedFavorite(FavoriteSong(songId: SongID(rawValue: "MP-77")!, title: "S", songbookAbbreviation: "MP", number: 77, tags: [], addedAt: Date(timeIntervalSince1970: 5))).insert(database)
        }
        try queue.close()
        return path
    }

    private func oldTableCount(_ store: OfflineStore) async throws -> Int {
        try await store.dbQueue.read { db in try OfflineStore.oldSavedItemTables.filter { try db.tableExists($0) }.count }
    }

    @Test("The older tables are removed when their own person signs out or deletes the account, and not for anyone else")
    func oldTablesGoWithTheirOwner() async throws {
        for useForget in [false, true] {
            let path = try databaseWithOldTables(owner: 5)
            defer { try? FileManager.default.removeItem(atPath: path) }
            let store = try OfflineStore(path: path)
            #expect(try await oldTableCount(store) == 4)
            // Someone else leaving changes nothing.
            let other = try await store.openAccount(accountId: 6, signInMark: "m6")
            _ = try await store.leaveAccount(openId: other.openId)
            #expect(try await oldTableCount(store) == 4)
            if useForget {
                try await store.forgetAccount(accountId: 5)
            } else {
                let mine = try await store.openAccount(accountId: 5, signInMark: "m5")
                _ = try await store.leaveAccount(openId: mine.openId)
            }
            #expect(try await oldTableCount(store) == 0)
            let stillPresent = try await store.oldSavedItemTablesPresent()
            #expect(!stillPresent)
        }
    }

    // MARK: - Tags and extras survive every route

    @Test("tags and extras round-trip through a save, a full read and the older-table copy")
    func tagsAndExtrasRoundTrip() async throws {
        let extras: [String: JSONValue] = ["plan": .object(["slots": .array([.string("a")])]), "custom": .integer(4)]
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        _ = try await store.editFavorite(owner: account.owner, songId: try song("MP-1")) { _ in .save(try! favorite("MP-1", tags: ["a", "b"])) }
        _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "A", extras: extras)) }
        #expect(try await store.savedFavoriteRows(owner: account.owner).first?.favorite.tags == ["a", "b"])
        #expect(try await store.savedSetlistRows(owner: account.owner).first?.setlist.extras == extras)
        // A full read replaces unmarked rows with the account's version, including tags and extras.
        let rows = try await store.savedFavoriteRows(owner: account.owner)
        let sent = rows.map { SentChange(itemId: $0.favorite.songId.rawValue, changeId: $0.changeId) }
        _ = try await store.applyFavoriteAddAnswer(openId: account.openId, sent: sent, account: [FavoriteEntry(songId: try song("MP-1"), tags: ["a", "b"])], readOnly: false, truncated: false)
        _ = try await store.applyFavoritesRead(openId: account.openId, account: [FavoriteEntry(songId: try song("MP-1"), tags: ["c"])])
        #expect(try await store.savedFavoriteRows(owner: account.owner).first?.favorite.tags == ["c"])
        let list = try #require(try await store.savedSetlistRows(owner: account.owner).first)
        _ = try await store.applySetlistSendAnswer(
            openId: account.openId, sent: SentSetlist(setlist: list.setlist, changeId: list.changeId),
            result: SetlistSyncResult(setlists: [Setlist(id: "slist-a", name: "A", updatedAt: "2026-12-25 09:00:00", extras: extras)])
        )
        _ = try await store.applySetlistsRead(openId: account.openId, account: [Setlist(id: "slist-a", name: "A2", updatedAt: "2026-12-26 09:00:00", extras: ["plan": .string("new")])])
        #expect(try await store.savedSetlistRows(owner: account.owner).first?.setlist.extras == ["plan": .string("new")])
    }

    @Test("the older-table copy keeps tags and extras")
    func copyKeepsTagsAndExtras() async throws {
        let path = FileManager.default.temporaryDirectory.appendingPathComponent("copy-\(UUID().uuidString).sqlite").path
        defer { try? FileManager.default.removeItem(atPath: path) }
        let queue = try DatabaseQueue(path: path)
        try OfflineStore.makeMigrator().migrate(queue, upTo: "v8AddSetlistExtras")
        let extras: [String: JSONValue] = ["plan": .string("p")]
        try await queue.write { database in
            try CachedFavorite(FavoriteSong(songId: SongID(rawValue: "MP-1")!, title: "One", songbookAbbreviation: "MP", number: 1, tags: ["x", "y"], addedAt: Date(timeIntervalSince1970: 10))).insert(database)
            try CachedSetlist(Setlist(id: "slist-1", name: "One", extras: extras), localUpdatedAt: Date(timeIntervalSince1970: 50)).insert(database)
        }
        try queue.close()
        let store = try OfflineStore(path: path, legacyNotes: LegacySavedItemNotes(ownerId: 5))
        #expect(try await store.savedFavoriteRows(owner: .account(5)).first?.favorite.tags == ["x", "y"])
        #expect(try await store.savedSetlistRows(owner: .account(5)).first?.setlist.extras == extras)
    }

    @Test("a set-aside item with the same id as a device item is kept, not skipped")
    func setAsideSameIdKept() async throws {
        let path = FileManager.default.temporaryDirectory.appendingPathComponent("aside-\(UUID().uuidString).sqlite").path
        defer { try? FileManager.default.removeItem(atPath: path) }
        let queue = try DatabaseQueue(path: path)
        try OfflineStore.makeMigrator().migrate(queue, upTo: "v8AddSetlistExtras")
        try await queue.write { database in
            try CachedSetlist(Setlist(id: "slist-1", name: "One"), localUpdatedAt: Date(timeIntervalSince1970: 50)).insert(database)
            try CachedFavorite(FavoriteSong(songId: SongID(rawValue: "MP-1")!, title: "One", songbookAbbreviation: "MP", number: 1, tags: ["x"], addedAt: Date(timeIntervalSince1970: 10))).insert(database)
        }
        try queue.close()
        let aside = FavoriteSong(songId: try song("MP-1"), title: "One", songbookAbbreviation: "MP", number: 1, tags: ["y"], addedAt: Date(timeIntervalSince1970: 20))
        let notes = LegacySavedItemNotes(ownerId: nil, setAsideFavorites: [aside], setAsideSetlists: [Setlist(id: "slist-1", name: "Aside")])
        let store = try OfflineStore(path: path, legacyNotes: notes)
        let lists = try await store.savedSetlistRows(owner: .device)
        #expect(Set(lists.map(\.setlist.name)) == ["One", "Aside (from this device)"])
        #expect(try await store.savedFavoriteRows(owner: .device).first?.favorite.tags == ["x", "y"])
    }
}
