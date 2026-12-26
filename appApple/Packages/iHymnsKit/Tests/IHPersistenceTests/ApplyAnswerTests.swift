// ApplyAnswerTests.swift
// IHPersistenceTests
//
// ELI5: Checks what happens to the device's saved favourites when the account answers: a mark clears only for the
// right edit, the right account and a real save, and a full read never touches an unsent row.
//
// DETAILED: #2300 step S4 (rules R6 and R7). Each test names the change that must turn it red (plan section 8).
import Foundation
import GRDB
import Testing
@testable import IHPersistence
import IHModels

@Suite("Applying account answers to favourites (#2300 S4)")
struct ApplyAnswerTests {
    private func song(_ raw: String) throws -> SongID { try #require(SongID(rawValue: raw)) }

    private func favorite(_ raw: String, tags: [String] = []) throws -> FavoriteSong {
        FavoriteSong(songId: try song(raw), title: raw, songbookAbbreviation: "MP", number: 1, tags: tags, addedAt: Date(timeIntervalSince1970: 100))
    }

    /// An open account with one marked favourite; returns what was sent.
    private func openWithMarked(_ store: OfflineStore, ids: [String]) async throws -> (AccountOnDevice, [SentChange]) {
        let account = try await store.openAccount(accountId: 7, signInMark: "mark")
        var sent: [SentChange] = []
        for id in ids {
            _ = try await store.editFavorite(owner: account.owner, songId: try song(id)) { _ in .save(try! favorite(id)) }
        }
        for row in try await store.savedFavoriteRows(owner: account.owner) {
            sent.append(SentChange(itemId: row.favorite.songId.rawValue, changeId: row.changeId))
        }
        return (account, sent)
    }

    @Test("a real save clears the mark; an edit made while the request was out keeps it (red if the changeId check is dropped)")
    func newerEditStaysMarked() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithMarked(store, ids: ["MP-1", "MP-2"])
        // MP-2 is edited again after the request was built.
        _ = try await store.editFavorite(owner: account.owner, songId: try song("MP-2")) { current in .save(current ?? (try! favorite("MP-2", tags: ["x"]))) }
        let answer = [FavoriteEntry(songId: try song("MP-1")), FavoriteEntry(songId: try song("MP-2"))]
        let result = try await store.applyFavoriteAddAnswer(openId: account.openId, sent: sent, account: answer, readOnly: false, truncated: false)
        #expect(result.status == .applied && result.cleared == 1)
        let rows = try await store.savedFavoriteRows(owner: account.owner)
        #expect(rows.first { $0.favorite.songId.rawValue == "MP-1" }?.isMarked == false)
        #expect(rows.first { $0.favorite.songId.rawValue == "MP-2" }?.isMarked == true)
    }

    @Test("an answer for an account that is no longer the open one writes nothing (red if the openId check is dropped)")
    func staleAnswerIgnored() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithMarked(store, ids: ["MP-1"])
        _ = try await store.closeAccount(openId: account.openId)
        _ = try await store.openAccount(accountId: 7, signInMark: "other-mark")
        let result = try await store.applyFavoriteAddAnswer(
            openId: account.openId, sent: sent, account: [FavoriteEntry(songId: try song("MP-1"))], readOnly: false, truncated: false
        )
        #expect(result.status == .stale && result.snapshot == nil)
        #expect(try await store.savedFavoriteRows(owner: .account(7)).first?.isMarked == true)
    }

    @Test("a paused (read-only) answer keeps every mark (red if readOnly is ignored)")
    func pausedKeepsMarks() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithMarked(store, ids: ["MP-1"])
        let result = try await store.applyFavoriteAddAnswer(
            openId: account.openId, sent: sent, account: [FavoriteEntry(songId: try song("MP-1"))], readOnly: true, truncated: false
        )
        #expect(result.status == .paused && result.cleared == 0)
        #expect(try await store.savedFavoriteRows(owner: account.owner).first?.isMarked == true)
    }

    @Test("a cut-short (truncated) answer is not a save (red if truncated is treated as saved)")
    func truncatedIsNotASave() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithMarked(store, ids: ["MP-1"])
        let result = try await store.applyFavoriteAddAnswer(
            openId: account.openId, sent: sent, account: [FavoriteEntry(songId: try song("MP-1"))], readOnly: false, truncated: true
        )
        #expect(result.status == .notSaved && result.cleared == 0)
        #expect(try await store.savedFavoriteRows(owner: account.owner).first?.isMarked == true)
    }

    @Test("an item the account did not return stays marked (red if every sent item is cleared)")
    func notReturnedStaysMarked() async throws {
        let store = try OfflineStore(path: nil)
        let (account, sent) = try await openWithMarked(store, ids: ["MP-1", "MP-2"])
        let result = try await store.applyFavoriteAddAnswer(
            openId: account.openId, sent: sent, account: [FavoriteEntry(songId: try song("MP-1"))], readOnly: false, truncated: false
        )
        #expect(result.cleared == 1)
        #expect(try await store.savedFavoriteRows(owner: account.owner).filter(\.isMarked).map(\.favorite.songId.rawValue) == ["MP-2"])
    }

    @Test("a removal clears only the edit that was sent: a re-add made meanwhile stays (red if the changeId check is dropped)")
    func removalAnswer() async throws {
        let store = try OfflineStore(path: nil)
        let (account, _) = try await openWithMarked(store, ids: ["MP-1"])
        _ = try await store.editFavorite(owner: account.owner, songId: try song("MP-1")) { _ in .remove }
        let removal = try #require(try await store.savedFavoriteRows(owner: account.owner).first)
        let sent = SentChange(itemId: "MP-1", changeId: removal.changeId)
        // The person adds it back while the removal request is out.
        _ = try await store.editFavorite(owner: account.owner, songId: try song("MP-1")) { _ in .save(try! favorite("MP-1")) }
        let first = try await store.applyFavoriteRemovalAnswer(openId: account.openId, sent: sent)
        #expect(first.cleared == 0)
        #expect(try await store.savedFavoriteRows(owner: account.owner).first?.isRemoved == false)
        // Removing again and answering for that edit deletes the row.
        _ = try await store.editFavorite(owner: account.owner, songId: try song("MP-1")) { _ in .remove }
        let again = try #require(try await store.savedFavoriteRows(owner: account.owner).first)
        let done = try await store.applyFavoriteRemovalAnswer(openId: account.openId, sent: SentChange(itemId: "MP-1", changeId: again.changeId))
        #expect(done.cleared == 1)
        #expect(try await store.savedFavoriteRows(owner: account.owner).isEmpty)
    }

    @Test("a full read leaves marked rows alone, replaces unmarked ones and removes unmarked ones the account lacks (red if marked rows are overwritten)")
    func fullReadChangesUnmarkedOnly() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "mark")
        _ = try await store.editFavorite(owner: account.owner, songId: try song("MP-1")) { _ in .save(try! favorite("MP-1", tags: ["mine"])) }
        // MP-2 and MP-3 are confirmed rows (unmarked); MP-3 is gone from the account.
        for id in ["MP-2", "MP-3"] {
            _ = try await store.editFavorite(owner: account.owner, songId: try song(id)) { _ in .save(try! favorite(id)) }
        }
        let sent = try await store.savedFavoriteRows(owner: account.owner).filter { $0.favorite.songId.rawValue != "MP-1" }
            .map { SentChange(itemId: $0.favorite.songId.rawValue, changeId: $0.changeId) }
        _ = try await store.applyFavoriteAddAnswer(
            openId: account.openId, sent: sent, account: sent.map { FavoriteEntry(songId: try! song($0.itemId)) }, readOnly: false, truncated: false
        )
        let account2 = [FavoriteEntry(songId: try song("MP-1"), tags: ["theirs"]), FavoriteEntry(songId: try song("MP-2"), tags: ["new"]), FavoriteEntry(songId: try song("MP-4"))]
        _ = try await store.applyFavoritesRead(openId: account.openId, account: account2)
        let rows = try await store.savedFavoriteRows(owner: account.owner)
        #expect(rows.map(\.favorite.songId.rawValue) == ["MP-1", "MP-2", "MP-4"])
        #expect(rows.first { $0.favorite.songId.rawValue == "MP-1" }?.favorite.tags == ["mine"])
        #expect(rows.first { $0.favorite.songId.rawValue == "MP-2" }?.favorite.tags == ["new"])
    }

    @Test("a full read for an account that is no longer open writes nothing")
    func staleReadIgnored() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "mark")
        _ = try await store.closeAccount(openId: account.openId)
        let result = try await store.applyFavoritesRead(openId: account.openId, account: [FavoriteEntry(songId: try song("MP-9"))])
        #expect(result.status == .stale)
        #expect(try await store.savedFavoriteRows(owner: account.owner).isEmpty)
    }
}
