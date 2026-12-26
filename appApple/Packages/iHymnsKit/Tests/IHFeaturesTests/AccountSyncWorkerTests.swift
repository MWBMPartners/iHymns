// AccountSyncWorkerTests.swift
// IHFeaturesTests
//
// ELI5: Checks the helper that sends unsent favourites to the account, using a pretend account that
// can be told to misbehave: cut a request short, pause saving, or change who is signed in mid-way.
//
// DETAILED: #2300 step S4. Each test names the change that must turn it red (plan section 8). The pretend
// account keeps its own favourites and answers like the real one: every answer carries its full list.
import Foundation
import Testing
@testable import IHAPI
@testable import IHFeatures
@testable import IHModels
@testable import IHPersistence

/// A pretend account.
final class FakeAccountTransport: AccountSyncTransport, @unchecked Sendable {
    private let lock = NSLock()
    private func locked<T>(_ body: () -> T) -> T { lock.withLock(body) }
    private var favoritesOnAccount: [String: FavoriteEntry] = [:]
    private(set) var addGroupSizes: [Int] = []
    private(set) var removedFavorites: [String] = []
    private(set) var favoriteReads = 0
    var limit = FavoritesSyncOutcome.requestLimit
    var pausedOnSend = false
    var duringAdd: (@Sendable () async -> Void)?

    func holdFavorite(_ id: String) { locked { favoritesOnAccount[id] = FavoriteEntry(songId: SongID(rawValue: id)!) } }

    func addFavorites(_ entries: [FavoriteEntry]) async throws -> FavoritesSyncOutcome {
        locked { addGroupSizes.append(entries.count) }
        await duringAdd?()
        if pausedOnSend { return FavoritesSyncOutcome(favorites: entries + allFavorites(), readOnly: true) }
        let taken = Array(entries.prefix(limit))
        locked { for entry in taken { favoritesOnAccount[entry.songId.rawValue] = entry } }
        return FavoritesSyncOutcome(favorites: allFavorites(), truncated: entries.count > limit)
    }

    func removeFavorite(_ songId: SongID) async throws {
        if pausedOnSend { throw APIError.server(status: 409, message: AccountReason.accountWritesOffHere.rawValue) }
        locked { removedFavorites.append(songId.rawValue); favoritesOnAccount[songId.rawValue] = nil }
    }

    func readFavorites() async throws -> [FavoriteEntry] {
        locked { favoriteReads += 1 }
        return allFavorites()
    }

    private func allFavorites() -> [FavoriteEntry] { locked { Array(favoritesOnAccount.values) } }
}

@Suite("The account sync worker (#2300 S4)", .serialized)
struct AccountSyncWorkerTests {
    private func song(_ raw: String) -> SongID { SongID(rawValue: raw)! }

    private func favorite(_ raw: String) -> FavoriteSong {
        FavoriteSong(songId: song(raw), title: raw, songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date(timeIntervalSince1970: 100))
    }

    private func addFavorites(_ store: OfflineStore, _ account: AccountOnDevice, _ ids: [String]) async throws {
        for id in ids { _ = try await store.editFavorite(owner: account.owner, songId: song(id)) { _ in .save(self.favorite(id)) } }
    }

    private func marked(_ store: OfflineStore, _ owner: SavedOwner) async throws -> [String] {
        let favorites = try await store.savedFavoriteRows(owner: owner).filter(\.isMarked).map(\.favorite.songId.rawValue)
        return favorites
    }

    // MARK: - Favourites (S4)

    @Test("501 favourites go in groups of 500 and 1, and every one is confirmed (red if the group size is 501)")
    func groupsOfFiveHundred() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addFavorites(store, account, (0..<501).map { "MP-\(1000 + $0)" })
        let fake = FakeAccountTransport()
        let result = await AccountSyncWorker(store: store, transport: fake).run(account: account)
        #expect(result.ending == .finished)
        #expect(fake.addGroupSizes == [500, 1])
        #expect(try await marked(store, account.owner).isEmpty)
    }

    @Test("a removal is sent on its own and the row goes; an unmarked row is never sent")
    func removalsGoOneByOne() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addFavorites(store, account, ["MP-1", "MP-2"])
        let fake = FakeAccountTransport()
        let worker = AccountSyncWorker(store: store, transport: fake)
        _ = await worker.run(account: account)
        _ = try await store.editFavorite(owner: account.owner, songId: song("MP-1")) { _ in .remove }
        fake.duringAdd = nil
        let second = await worker.run(account: account)
        #expect(second.ending == .finished)
        #expect(fake.removedFavorites == ["MP-1"])
        #expect(fake.addGroupSizes == [2])
        #expect(try await store.savedFavoriteRows(owner: account.owner).map(\.favorite.songId.rawValue) == ["MP-2"])
    }

    @Test("an edit made while a send is out stays marked (red if the changeId check is dropped)")
    func editDuringSendStaysMarked() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addFavorites(store, account, ["MP-1"])
        let fake = FakeAccountTransport()
        fake.duringAdd = {
            _ = try? await store.editFavorite(owner: account.owner, songId: self.song("MP-1")) { current in
                guard let current else { return .unchanged }
                return .save(FavoriteSong(songId: current.songId, title: current.title, songbookAbbreviation: "MP", number: 1, tags: ["Easter"], addedAt: current.addedAt))
            }
        }
        _ = await AccountSyncWorker(store: store, transport: fake).run(account: account)
        let rows = try await store.savedFavoriteRows(owner: account.owner)
        #expect(rows.count == 1 && rows[0].favorite.tags == ["Easter"] && rows[0].isMarked)
    }

    @Test("a late answer after the account was closed and another opened writes nothing (red if the openId check is dropped)")
    func lateAnswerIgnored() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addFavorites(store, account, ["MP-1"])
        let fake = FakeAccountTransport()
        fake.duringAdd = { _ = try? await store.openAccount(accountId: 8, signInMark: "other") }
        let result = await AccountSyncWorker(store: store, transport: fake).run(account: account)
        #expect(result.ending == .signInChanged)
        #expect(try await marked(store, .account(7)) == ["MP-1"])
        #expect(try await store.savedFavoriteRows(owner: .account(8)).isEmpty)
        #expect(fake.favoriteReads == 0)
    }

    @Test("saving paused keeps every mark and reading still goes on (red if readOnly is ignored)")
    func pausedKeepsMarksAndStillReads() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addFavorites(store, account, ["MP-1"])
        let fake = FakeAccountTransport()
        fake.pausedOnSend = true
        fake.holdFavorite("MP-5")
        let result = await AccountSyncWorker(store: store, transport: fake).run(account: account)
        #expect(result.ending == .paused)
        #expect(try await marked(store, account.owner) == ["MP-1"])
        #expect(fake.favoriteReads == 1)
        #expect(try await store.savedFavoriteRows(owner: account.owner).map(\.favorite.songId.rawValue).contains("MP-5"))
    }

    @Test("a request made while the worker runs makes it go round once more, and does not start a second run")
    func goesRoundOnceMore() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addFavorites(store, account, ["MP-1"])
        let fake = FakeAccountTransport()
        let worker = AccountSyncWorker(store: store, transport: fake)
        let inner = InnerResult()
        fake.duringAdd = { await inner.set(await worker.run(account: account).ending) }
        let result = await worker.run(account: account)
        #expect(await inner.value == .alreadyRunning)
        #expect(result.ending == .finished)
        #expect(fake.favoriteReads == 2)
    }
}

private actor InnerResult {
    private(set) var value: AccountSyncRunResult.Ending?
    private(set) var done = false
    func set(_ ending: AccountSyncRunResult.Ending) { value = ending }
    func markDone() { done = true }
}
