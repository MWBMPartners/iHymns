// AccountSyncWorkerTests.swift
// IHFeaturesTests
//
// ELI5: Checks the helper that sends unsent favourites and set lists to the account, using a pretend account that
// can be told to misbehave: cut a request short, pause saving, refuse one list, or change who is signed in mid-way.
//
// DETAILED: #2300 steps S4 and S5. Each test names the change that must turn it red (plan section 8). The pretend
// account keeps its own favourites and set lists and answers like the real one: every answer carries its full lists.
import Foundation
import Testing
@testable import IHAPI
@testable import IHFeatures
@testable import IHModels
@testable import IHPersistence

/// Says "yes" the first time it is asked and "no" after.
final class AskedOnce: @unchecked Sendable {
    private let lock = NSLock()
    private var done = false
    func first() -> Bool { lock.withLock { defer { done = true }; return !done } }
}

/// A pretend account.
final class FakeAccountTransport: AccountSyncTransport, @unchecked Sendable {
    private let lock = NSLock()
    private func locked<T>(_ body: () -> T) -> T { lock.withLock(body) }
    private var favoritesOnAccount: [String: FavoriteEntry] = [:]
    private var listsOnAccount: [String: Setlist] = [:]
    private(set) var addGroupSizes: [Int] = []
    private(set) var removedFavorites: [String] = []
    private(set) var removedLists: [String] = []
    private(set) var sentLists: [(id: String, since: String, age: Int)] = []
    private(set) var favoriteReads = 0
    var limit = FavoritesSyncOutcome.requestLimit
    var pausedOnSend = false
    var refuseList: (String, Int)?
    var duringAdd: (@Sendable () async -> Void)?
    var duringSend: (@Sendable (String) async -> Void)?

    func holdFavorite(_ id: String) { locked { favoritesOnAccount[id] = FavoriteEntry(songId: SongID(rawValue: id)!) } }
    func holdList(_ list: Setlist) { locked { listsOnAccount[list.id] = list } }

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

    func sendSetlist(_ setlist: Setlist, accountUpdatedAt: String, ageSeconds: Int) async throws -> SetlistSyncResult {
        locked { sentLists.append((setlist.id, accountUpdatedAt, ageSeconds)) }
        await duringSend?(setlist.id)
        if pausedOnSend { throw APIError.server(status: 409, message: AccountReason.accountWritesOffHere.rawValue) }
        if let refuseList, refuseList.0 == setlist.id { throw APIError.server(status: refuseList.1, message: nil) }
        locked { listsOnAccount[setlist.id] = Setlist(id: setlist.id, name: setlist.name, songs: setlist.songs, createdAt: "2026-12-01 08:00:00", updatedAt: "2026-12-26 10:00:00") }
        return SetlistSyncResult(setlists: allLists(), syncedAt: "2026-12-26 10:00:00")
    }

    func removeSetlist(id: String, accountUpdatedAt: String) async throws -> SetlistSyncResult {
        locked { removedLists.append(id); listsOnAccount[id] = nil }
        return SetlistSyncResult(setlists: allLists(), syncedAt: "2026-12-26 10:00:00")
    }

    func readSetlists() async throws -> [Setlist] { allLists() }

    private func allFavorites() -> [FavoriteEntry] { locked { Array(favoritesOnAccount.values) } }
    private func allLists() -> [Setlist] { locked { Array(listsOnAccount.values) } }
}

@Suite("The account sync worker (#2300 S4 and S5)", .serialized)
struct AccountSyncWorkerTests {
    private func song(_ raw: String) -> SongID { SongID(rawValue: raw)! }

    private func favorite(_ raw: String) -> FavoriteSong {
        FavoriteSong(songId: song(raw), title: raw, songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date(timeIntervalSince1970: 100))
    }

    private func addFavorites(_ store: OfflineStore, _ account: AccountOnDevice, _ ids: [String]) async throws {
        for id in ids { _ = try await store.editFavorite(owner: account.owner, songId: song(id)) { _ in .save(self.favorite(id)) } }
    }

    private func addList(_ store: OfflineStore, _ account: AccountOnDevice, _ id: String, at editedAt: Date = Date()) async throws {
        _ = try await store.editSetlist(owner: account.owner, setlistId: id, now: editedAt) { _ in .save(Setlist(id: id, name: id)) }
    }

    private func marked(_ store: OfflineStore, _ owner: SavedOwner) async throws -> [String] {
        let favorites = try await store.savedFavoriteRows(owner: owner).filter(\.isMarked).map(\.favorite.songId.rawValue)
        let lists = try await store.savedSetlistRows(owner: owner).filter(\.isMarked).map(\.setlist.id)
        return favorites + lists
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
        try await addList(store, account, "slist-a")
        let fake = FakeAccountTransport()
        fake.pausedOnSend = true
        fake.holdFavorite("MP-5")
        let result = await AccountSyncWorker(store: store, transport: fake).run(account: account)
        #expect(result.ending == .paused)
        #expect(Set(try await marked(store, account.owner)) == ["MP-1", "slist-a"])
        #expect(fake.favoriteReads == 1)
        #expect(try await store.savedFavoriteRows(owner: account.owner).map(\.favorite.songId.rawValue).contains("MP-5"))
    }

    @Test("a set list that is held back (waiting out its Undo time) is not sent while the others are (red if the held ids are ignored)")
    func heldBackListIsNotSent() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addList(store, account, "slist-a", at: Date(timeIntervalSince1970: 10))
        try await addList(store, account, "slist-b", at: Date(timeIntervalSince1970: 20))
        let fake = FakeAccountTransport()
        let worker = AccountSyncWorker(store: store, transport: fake, heldBack: { ["slist-a"] })
        let result = await worker.run(account: account)
        #expect(result.ending == .finished)
        #expect(fake.sentLists.map(\.id) == ["slist-b"])
        #expect(try await marked(store, account.owner) == ["slist-a"])
    }

    @Test("T7: a delete saved after the rows were read is not sent, even though the held list (read later) is empty (red if the held list is read before the rows)")
    func deleteSavedBetweenReadsIsNotSent() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addList(store, account, "slist-x", at: Date(timeIntervalSince1970: 10))
        try await addList(store, account, "slist-y", at: Date(timeIntervalSince1970: 20))
        _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-y") { _ in .remove }
        let fake = FakeAccountTransport()
        let owner = account.owner
        // The held closure saves a delete of X at the moment it is asked, and answers with the earlier (empty) list.
        let asked = AskedOnce()
        let worker = AccountSyncWorker(store: store, transport: fake, heldBack: {
            if asked.first() { _ = try? await store.removeSetlistForUndo(owner: owner, setlistId: "slist-x") }
            return []
        })
        let result = await worker.run(account: account)
        #expect(result.ending == .finished)
        #expect(fake.removedLists == ["slist-y"])
        #expect(try await marked(store, account.owner).contains("slist-x"))
    }

    @Test("T8: a removal whose Undo finishes just before it would be sent is not sent (red if the still-removed check is dropped or runs before the held check)")
    func undoFinishingBeforeSendIsNotSent() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addList(store, account, "slist-x")
        let removal = try await store.removeSetlistForUndo(owner: account.owner, setlistId: "slist-x")
        let receipt = try #require(removal.receipt)
        let fake = FakeAccountTransport()
        let worker = AccountSyncWorker(store: store, transport: fake, heldBack: {
            _ = try? await store.restoreSetlist(receipt)
            return []
        })
        let result = await worker.run(account: account)
        #expect(result.ending == .finished)
        #expect(fake.removedLists.isEmpty)
        #expect(try await store.savedSetlistRows(owner: account.owner).first?.isRemoved == false)
    }

    @Test("when the caller says do not send, nothing is sent and reading still goes on (red if the flag is ignored)")
    func notSendingStillReads() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addFavorites(store, account, ["MP-1"])
        try await addList(store, account, "slist-a")
        let fake = FakeAccountTransport()
        fake.holdFavorite("MP-5")
        let result = await AccountSyncWorker(store: store, transport: fake).run(account: account, sending: false)
        #expect(result.ending == .paused)
        #expect(Set(try await marked(store, account.owner)) == ["MP-1", "slist-a"])
        #expect(fake.favoriteReads == 1)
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

    // MARK: - Set lists (S5)

    @Test("each marked list goes in its own request, oldest edit first, with its own time and age")
    func oneRequestPerList() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        let base = Date(timeIntervalSince1970: 1_000)
        try await addList(store, account, "slist-b", at: base.addingTimeInterval(50))
        try await addList(store, account, "slist-a", at: base)
        let fake = FakeAccountTransport()
        let worker = AccountSyncWorker(store: store, transport: fake, now: { base.addingTimeInterval(100) })
        let result = await worker.run(account: account)
        #expect(result.ending == .finished)
        #expect(fake.sentLists.map(\.id) == ["slist-a", "slist-b"])
        #expect(fake.sentLists.map(\.age) == [100, 50])
        #expect(fake.sentLists.allSatisfy { $0.since.isEmpty })   // the request builder (not the worker) adds the fixed date
        #expect(try await marked(store, account.owner).isEmpty)
    }

    @Test("one list the account refuses as too large stays marked and the others still go (red if the run stops at the first refusal)")
    func oversizeListDoesNotStopTheRest() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        let base = Date(timeIntervalSince1970: 1_000)
        try await addList(store, account, "slist-a", at: base)
        try await addList(store, account, "slist-big", at: base.addingTimeInterval(1))
        try await addList(store, account, "slist-c", at: base.addingTimeInterval(2))
        let fake = FakeAccountTransport()
        fake.refuseList = ("slist-big", 413)
        let result = await AccountSyncWorker(store: store, transport: fake).run(account: account)
        #expect(result.ending == .finished)
        #expect(result.refusedLists.keys.sorted() == ["slist-big"])
        #expect(try await marked(store, account.owner) == ["slist-big"])
        #expect(fake.sentLists.map(\.id) == ["slist-a", "slist-big", "slist-c"])
    }

    @Test("a failed request stops the run, leaves marks and does not read")
    func failureStops() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addList(store, account, "slist-a")
        let fake = FakeAccountTransport()
        fake.refuseList = ("slist-a", 500)
        let result = await AccountSyncWorker(store: store, transport: fake).run(account: account)
        guard case .failed = result.ending else { Issue.record("expected failed, got \(result.ending)"); return }
        #expect(try await marked(store, account.owner) == ["slist-a"])
        #expect(fake.favoriteReads == 0)
    }

    @Test("a list removed here is sent as a removal and its row goes")
    func removedListGoes() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addList(store, account, "slist-a")
        let fake = FakeAccountTransport()
        let worker = AccountSyncWorker(store: store, transport: fake)
        _ = await worker.run(account: account)
        _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-a") { _ in .remove }
        let result = await worker.run(account: account)
        #expect(result.ending == .finished)
        #expect(try await store.savedSetlistRows(owner: account.owner).isEmpty)
    }

    @Test("a list edited again while its request is out is sent again and the newest edit is what the account ends with")
    func editDuringListSend() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        try await addList(store, account, "slist-a")
        let fake = FakeAccountTransport()
        let edited = InnerResult()
        fake.duringSend = { _ in
            guard await !edited.done else { return }
            await edited.markDone()
            _ = try? await store.editSetlist(owner: account.owner, setlistId: "slist-a") { current in
                guard var list = current else { return .unchanged }
                list.name = "Newer"
                return .save(list)
            }
        }
        let worker = AccountSyncWorker(store: store, transport: fake)
        _ = await worker.run(account: account)
        #expect(try await marked(store, account.owner) == ["slist-a"])   // the first answer did not clear the newer edit
        _ = await worker.run(account: account)
        #expect(try await marked(store, account.owner).isEmpty)
        #expect(try await store.savedSetlistRows(owner: account.owner).first?.setlist.name == "Newer")
    }
}

private actor InnerResult {
    private(set) var value: AccountSyncRunResult.Ending?
    private(set) var done = false
    func set(_ ending: AccountSyncRunResult.Ending) { value = ending }
    func markDone() { done = true }
}
