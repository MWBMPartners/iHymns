// AccountSyncReviewStoreTests.swift
// IHPersistenceTests
//
// ELI5: Checks the store side of the second-tool review fixes: leaving an account while keeping what was never sent,
// counting only items that have no record, and treating two same-id lists with different service plans as different.
//
// DETAILED: #2300. Real in-memory store, no Keychain. Each test names the change that must turn it red.
import Foundation
import GRDB
import Testing
@testable import IHPersistence
import IHModels

@Suite("Account sync review fixes (store)")
struct AccountSyncReviewStoreTests {
    private func song(_ raw: String) throws -> SongID { try #require(SongID(rawValue: raw)) }

    private func favorite(_ raw: String) throws -> FavoriteSong {
        FavoriteSong(songId: try song(raw), title: "T", songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date(timeIntervalSince1970: 100))
    }

    @Test("leaving keeps the waiting changes out of sight and removes the confirmed items (red if waiting rows are deleted)")
    func leavingKeepsWaiting() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        _ = try await store.editFavorite(owner: account.owner, songId: try song("MP-1")) { _ in .save(try! favorite("MP-1")) }
        _ = try await store.applyFavoritesRead(openId: account.openId, account: [FavoriteEntry(songId: try song("MP-3"))])
        // MP-1 is still waiting (marked); MP-3 came back in a full read, so it is confirmed.
        #expect(try await store.savedFavoriteRows(owner: account.owner).count == 2)
        let left = try await store.leaveAccountKeepingUnsent(openId: account.openId)
        #expect(left)
        let rows = try await store.savedFavoriteRows(owner: account.owner)
        #expect(rows.map(\.favorite.songId.rawValue) == ["MP-1"])
        #expect(try await store.openAccount() == nil)
    }

    @Test("a change made after the person chose is kept; the ones they gave up go (red if every waiting row goes)")
    func newEditsSurviveAgreedDiscard() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        _ = try await store.editFavorite(owner: account.owner, songId: try song("MP-1")) { _ in .save(try! favorite("MP-1")) }
        let agreed = try await store.unsentChangeMarks(owner: account.owner)
        #expect(agreed.count == 1)
        _ = try await store.editFavorite(owner: account.owner, songId: try song("MP-2")) { _ in .save(try! favorite("MP-2")) }
        _ = try await store.leaveAccountKeepingUnsent(openId: account.openId, discarding: agreed)
        let rows = try await store.savedFavoriteRows(owner: account.owner)
        #expect(rows.map(\.favorite.songId.rawValue) == ["MP-2"])
    }

    @Test("the kept changes are held for 30 days and then removed (red if the record is not closed)")
    func keptChangesExpire() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        _ = try await store.editFavorite(owner: account.owner, songId: try song("MP-1")) { _ in .save(try! favorite("MP-1")) }
        let now = Date()
        _ = try await store.leaveAccountKeepingUnsent(openId: account.openId, now: now)
        #expect(try await store.expireHeldItems(now: now.addingTimeInterval(29 * 86_400)) == 0)
        #expect(try await store.expireHeldItems(now: now.addingTimeInterval(31 * 86_400)) == 1)
    }

    @Test("an account that has an open record is not counted as the person now signing in (red if only closed records exclude)")
    func openRecordOwnerNotCounted() async throws {
        let store = try OfflineStore(path: nil)
        let earlier = try await store.openAccount(accountId: 7, signInMark: "m7")
        _ = try await store.editFavorite(owner: earlier.owner, songId: try song("MP-1")) { _ in .save(try! favorite("MP-1")) }
        // A different sign-in whose account number is not known yet: the earlier record is still open.
        #expect(try await store.accountState(signInMark: "other") == .connecting)
        let counts = try await store.unsentCountOfUnheldAccounts()
        #expect(counts.favorites == 0 && counts.setlists == 0)
        #expect(try await store.clearItemsWithoutRecord() == 0)
        #expect(try await store.savedFavoriteRows(owner: earlier.owner).count == 1)
    }

    @Test("Add: two lists with the same id, name and songs but different service plans are not treated as the same (red if extras are ignored)")
    func addKeepsDifferentPlan() async throws {
        let store = try OfflineStore(path: nil)
        let entry = SetlistSongEntry(songId: try song("MP-1"), title: "MP-1", songbookAbbreviation: "MP", number: 1)
        let devicePlan: [String: JSONValue] = ["plan": .object(["slots": .array([.string("device")])])]
        _ = try await store.editSetlist(owner: .device, setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "Same", songs: [entry], extras: devicePlan)) }
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        let accountPlan: [String: JSONValue] = ["plan": .object(["slots": .array([.string("account")])])]
        _ = try await store.applySetlistsRead(openId: account.openId, account: [Setlist(id: "slist-a", name: "Same", songs: [entry], updatedAt: "2026-12-25 09:00:00", extras: accountPlan)])
        _ = try await store.moveDeviceItemsToAccount(accountId: 7)
        let rows = try await store.savedSetlistRows(owner: account.owner)
        #expect(rows.count == 2)
        let copy = try #require(rows.first { $0.setlist.id != "slist-a" })
        #expect(copy.setlist.extras["plan"] == devicePlan["plan"] && copy.isMarked)
    }

    @Test("Add: lists that differ only in their own expiry or share fields are still the same list (red if those fields count)")
    func addIgnoresOwnFields() async throws {
        let store = try OfflineStore(path: nil)
        let entry = SetlistSongEntry(songId: try song("MP-1"), title: "MP-1", songbookAbbreviation: "MP", number: 1)
        _ = try await store.editSetlist(owner: .device, setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "Same", songs: [entry])) }
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        let own: [String: JSONValue] = ["shareId": .string("abc")]
        _ = try await store.applySetlistsRead(openId: account.openId, account: [Setlist(id: "slist-a", name: "Same", songs: [entry], updatedAt: "2026-12-25 09:00:00", extras: own)])
        _ = try await store.moveDeviceItemsToAccount(accountId: 7)
        #expect(try await store.savedSetlistRows(owner: account.owner).count == 1)
    }
}
