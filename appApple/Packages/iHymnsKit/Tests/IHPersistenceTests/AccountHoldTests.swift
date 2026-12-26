// AccountHoldTests.swift
// IHPersistenceTests
//
// ELI5: Checks what happens to an earlier person's saved items when someone else signs in: what their account already
// has leaves the device, what never reached it is held out of sight for 30 days (for that person only) and is then
// deleted, and deleting an account removes everything of it.
//
// DETAILED: #2300 step S8, decision D-061 (A1). Each test names the change that must turn it red.
import Foundation
import Testing
@testable import IHPersistence
import IHModels

@Suite("Held items of an earlier account (#2300 S8)")
struct AccountHoldTests {
    private func favorite(_ raw: String) throws -> FavoriteSong {
        FavoriteSong(songId: try #require(SongID(rawValue: raw)), title: raw, songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date(timeIntervalSince1970: 100))
    }

    /// Account 7 with one confirmed favourite (MP-1), one unsent favourite (MP-2) and one unsent set list.
    private func accountWithHeldWork(_ store: OfflineStore, now: Date) async throws -> AccountOnDevice {
        let account = try await store.openAccount(accountId: 7, signInMark: "m7", now: now)
        let confirmed = try favorite("MP-1")
        _ = try await store.editFavorite(owner: account.owner, songId: confirmed.songId, now: now) { _ in .save(confirmed) }
        _ = try await store.applyFavoriteAddAnswer(
            openId: account.openId, sent: [SentChange(itemId: "MP-1", changeId: try await store.savedFavoriteRows(owner: account.owner)[0].changeId)],
            account: [confirmed.asEntry], readOnly: false, truncated: false
        )
        let unsent = try favorite("MP-2")
        _ = try await store.editFavorite(owner: account.owner, songId: unsent.songId, now: now) { _ in .save(unsent) }
        _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-a", now: now) { _ in .save(Setlist(id: "slist-a", name: "A")) }
        return account
    }

    @Test("when a different person signs in, the earlier account's confirmed items go and its unsent ones are held (red if confirmed items stay or unsent ones go)")
    func differentPersonHoldsOnlyUnsent() async throws {
        let store = try OfflineStore(path: nil)
        let start = Date(timeIntervalSince1970: 1_000_000)
        _ = try await accountWithHeldWork(store, now: start)
        let ownDevice = try favorite("MP-9")
        _ = try await store.editFavorite(owner: .device, songId: ownDevice.songId) { _ in .save(ownDevice) }

        let second = try await store.openAccount(accountId: 8, signInMark: "m8", now: start.addingTimeInterval(60))

        let held = try await store.savedFavoriteRows(owner: .account(7))
        #expect(held.map(\.favorite.songId.rawValue) == ["MP-2"])                  // MP-1 was the account's own: gone
        #expect(try await store.savedSetlistRows(owner: .account(7)).map(\.setlist.id) == ["slist-a"])
        #expect(try await store.savedFavoriteRows(owner: .device).count == 1)       // the device's own items are never touched
        #expect(try await store.openAccount()?.openId == second.openId)
    }

    @Test("held items are never shown or counted for another account (red if the owner filter is dropped)")
    func heldItemsInvisibleToOthers() async throws {
        let store = try OfflineStore(path: nil)
        let start = Date(timeIntervalSince1970: 1_000_000)
        _ = try await accountWithHeldWork(store, now: start)
        let second = try await store.openAccount(accountId: 8, signInMark: "m8", now: start.addingTimeInterval(60))

        let snapshot = try await store.savedItemsSnapshot(owner: second.owner)
        #expect(snapshot.favorites.isEmpty && snapshot.setlists.isEmpty)
        #expect(snapshot.unsentCount == 0)
        #expect(try await store.savedFavoriteRows(owner: second.owner).isEmpty)
        #expect(try await store.savedSetlistRows(owner: second.owner).isEmpty)
    }

    @Test("the same person signing in again gets their held items back, and the hold ends (red if the hold is not released)")
    func samePersonGetsThemBack() async throws {
        let store = try OfflineStore(path: nil)
        let start = Date(timeIntervalSince1970: 1_000_000)
        _ = try await accountWithHeldWork(store, now: start)
        _ = try await store.openAccount(accountId: 8, signInMark: "m8", now: start.addingTimeInterval(60))

        let back = try await store.openAccount(accountId: 7, signInMark: "m7-again", now: start.addingTimeInterval(120))

        let snapshot = try await store.savedItemsSnapshot(owner: back.owner)
        #expect(snapshot.favorites.map(\.songId.rawValue) == ["MP-2"])
        #expect(snapshot.setlists.map(\.id) == ["slist-a"])
        #expect(snapshot.unsentCount == 2)
        // The first hold ended when 7 came back. Months later someone else signs in and a NEW hold begins that day: the
        // old hold's start must not count, or the items would be deleted at once.
        let later = start.addingTimeInterval(200 * 86_400)
        _ = try await store.openAccount(accountId: 9, signInMark: "m9", now: later)
        _ = try await store.expireHeldItems(now: later.addingTimeInterval(3_600))
        #expect(try await store.savedFavoriteRows(owner: .account(7)).count == 1)
        #expect(try await store.expireHeldItems(now: later.addingTimeInterval(31 * 86_400)) == 2)
    }

    @Test("held items are deleted on day 30 and not before (red if the expiry is dropped or early)")
    func expiryAfterThirtyDays() async throws {
        let store = try OfflineStore(path: nil)
        let start = Date(timeIntervalSince1970: 1_000_000)
        _ = try await accountWithHeldWork(store, now: start)
        let heldFrom = start.addingTimeInterval(60)
        let second = try await store.openAccount(accountId: 8, signInMark: "m8", now: heldFrom)
        let mine = try favorite("MP-7")
        _ = try await store.editFavorite(owner: second.owner, songId: mine.songId) { _ in .save(mine) }

        #expect(try await store.expireHeldItems(now: heldFrom.addingTimeInterval(29 * 86_400)) == 0)
        #expect(try await store.savedFavoriteRows(owner: .account(7)).count == 1)

        let removed = try await store.expireHeldItems(now: heldFrom.addingTimeInterval(31 * 86_400))
        #expect(removed == 2)
        #expect(try await store.savedFavoriteRows(owner: .account(7)).isEmpty)
        #expect(try await store.savedSetlistRows(owner: .account(7)).isEmpty)
        #expect(try await store.savedFavoriteRows(owner: second.owner).count == 1)   // the open account is never touched
    }

    @Test("items of an earlier account that has no record are held too, from the moment someone else signs in")
    func ownerWithoutRecordIsHeld() async throws {
        let store = try OfflineStore(path: nil)
        let start = Date(timeIntervalSince1970: 1_000_000)
        let unsent = try favorite("MP-2")
        _ = try await store.editFavorite(owner: .account(7), songId: unsent.songId, now: start) { _ in .save(unsent) }   // no account_on_device record

        _ = try await store.openAccount(accountId: 8, signInMark: "m8", now: start)

        #expect(try await store.savedFavoriteRows(owner: .account(7)).count == 1)
        #expect(try await store.expireHeldItems(now: start.addingTimeInterval(31 * 86_400)) == 1)
    }

    @Test("deleting an account removes its items, held or not, and its records, but not the device's own items")
    func forgettingAnAccount() async throws {
        let store = try OfflineStore(path: nil)
        let start = Date(timeIntervalSince1970: 1_000_000)
        _ = try await accountWithHeldWork(store, now: start)
        _ = try await store.openAccount(accountId: 8, signInMark: "m8", now: start.addingTimeInterval(60))
        let ownDevice = try favorite("MP-9")
        _ = try await store.editFavorite(owner: .device, songId: ownDevice.songId) { _ in .save(ownDevice) }

        try await store.forgetAccount(accountId: 7)

        #expect(try await store.savedFavoriteRows(owner: .account(7)).isEmpty)
        #expect(try await store.savedSetlistRows(owner: .account(7)).isEmpty)
        #expect(try await store.savedFavoriteRows(owner: .device).count == 1)
        #expect(try await store.expireHeldItems(now: start.addingTimeInterval(90 * 86_400)) == 0)   // no record left to expire
    }
}
