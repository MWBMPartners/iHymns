// OfflineStoreAccountLeaveTests.swift
// IHPersistenceTests
//
// ELI5: Checks that leaving an account closes it and takes only that account's items away.
//
// DETAILED: #2300 step S6. Each test names the change that must turn it red.
import Foundation
import Testing
@testable import IHPersistence
import IHModels

@Suite("Leaving an account (#2300 S6)")
struct OfflineStoreAccountLeaveTests {
    private func favorite(_ raw: String) throws -> FavoriteSong {
        FavoriteSong(songId: try #require(SongID(rawValue: raw)), title: raw, songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date(timeIntervalSince1970: 100))
    }

    @Test("leaving removes that account's items and closes it, and leaves the device's items alone (red if the delete is dropped or widened)")
    func leavingRemovesOnlyThatAccount() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        let mine = try favorite("MP-1")
        let deviceOwn = try favorite("MP-2")
        _ = try await store.editFavorite(owner: account.owner, songId: mine.songId) { _ in .save(mine) }
        _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "A")) }
        _ = try await store.editFavorite(owner: .device, songId: deviceOwn.songId) { _ in .save(deviceOwn) }

        let left = try await store.leaveAccount(openId: account.openId)

        #expect(left)
        #expect(try await store.savedFavoriteRows(owner: account.owner).isEmpty)
        #expect(try await store.savedSetlistRows(owner: account.owner).isEmpty)
        #expect(try await store.savedFavoriteRows(owner: .device).map(\.favorite.songId) == [deviceOwn.songId])
        #expect(try await store.openAccount() == nil)
    }

    @Test("a call naming an account that is not the open one changes nothing (red if the openId check is dropped)")
    func wrongOpenIdChangesNothing() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        let mine = try favorite("MP-1")
        _ = try await store.editFavorite(owner: account.owner, songId: mine.songId) { _ in .save(mine) }

        let left = try await store.leaveAccount(openId: "not-the-open-one")

        #expect(left == false)
        #expect(try await store.savedFavoriteRows(owner: account.owner).count == 1)
        #expect(try await store.openAccount()?.openId == account.openId)
    }
}
