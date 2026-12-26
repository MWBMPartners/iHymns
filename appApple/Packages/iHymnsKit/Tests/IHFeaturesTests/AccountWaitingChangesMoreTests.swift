// AccountWaitingChangesMoreTests.swift
// IHFeaturesTests
//
// ELI5: More checks on what happens to saved items and waiting changes around sign-in: items left from another
// account are set aside, a failed profile read still holds everything, every group of favourites is checked against
// the sign-in, only favourites the account returned leave the queue, a change made during a bulk add is not undone,
// an edited list that was deleted elsewhere is kept, and a first send quotes the account's clock reading.
//
// DETAILED: #2300. Real view model and offline store over a pretend server (`RequestHarness`), private
// `UserDefaults`, never the Keychain (rule #60).
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHModels
@testable import IHPersistence

@Suite("Waiting changes and the account, part two (#2300)", .serialized)
struct AccountWaitingChangesMoreTests {

    private static func favourite(_ id: String) throws -> FavoriteSong {
        FavoriteSong(songId: try #require(SongID(rawValue: id)), title: id, songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date())
    }

    @Test("Items and waiting changes left from another account are set aside and never sent")
    func otherAccountItemsSetAside() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                let name = RequestHarness.action(of: request)
                log.add(name)
                if name == "user_setlists_sync" || name == "favorites_sync" {
                    log.add("body:" + String(decoding: RequestHarness.bodyData(of: request), as: UTF8.self))
                }
                return try online(request)
            }
            viewModel.syncMonitor.owner.setOwner(5)
            let kept = try Self.favourite("MP-0021")
            try await viewModel.offlineStore.upsertFavorite(kept)
            try await viewModel.offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: kept.songId, operation: .add, favorite: kept))
            let list = try await RequestHarness.localSetlist(viewModel, name: "Other account list")
            try await viewModel.offlineStore.enqueuePendingSetlistOp(PendingSetlistOp(setlistId: list.id, operation: .upsert, snapshot: list))
            viewModel.hasLoadedFavoritesFromCache = false
            await viewModel.loadFavoritesIfNeeded()
            await viewModel.decideAfterSignIn(interactive: false)
            #expect(viewModel.syncMonitor.mergeQuestion == nil)
            #expect(viewModel.favorites.isEmpty)
            #expect(viewModel.setlists.isEmpty)
            #expect(try await viewModel.offlineStore.allFavorites().isEmpty)
            #expect(try await viewModel.offlineStore.pendingFavoriteOps().isEmpty)
            #expect(try await viewModel.offlineStore.pendingSetlistOps().isEmpty)
            let aside = viewModel.syncMonitor.setAside.load()
            #expect(aside.favorites.count == 1)
            #expect(aside.setlists.count == 1)
            #expect(!log.all.contains { $0.hasPrefix("body:") && ($0.contains("MP-0021") || $0.contains("Other account list")) })
        }
    }

    @Test("When the profile cannot be read, a waiting removal alone still holds everything")
    func unreadableProfileHoldsWaitingRemoval() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                log.add(RequestHarness.action(of: request))
                return try online(request)
            }
            viewModel.syncMonitor.owner.setOwner(5)
            viewModel.currentUser = nil
            let song = try #require(SongID(rawValue: "MP-0022"))
            try await viewModel.offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: song, operation: .remove, favorite: nil))
            await viewModel.decideAfterSignIn(interactive: false)
            #expect(viewModel.syncMonitor.ownerUnknown)
            #expect(log.count("favorites_remove") == 0)
            #expect(try await viewModel.offlineStore.pendingFavoriteOps().count == 1)
        }
    }

    @Test("A sign-in change between two groups of favourites stops the next group from being sent")
    func signInCheckedBeforeEachGroup() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                guard RequestHarness.action(of: request) == "favorites_sync" else { return try online(request) }
                log.add("favorites_sync")
                let object = try JSONSerialization.jsonObject(with: RequestHarness.bodyData(of: request)) as? [String: Any]
                let items = object?["favorites"] as? [[String: Any]] ?? []
                return (RequestHarness.response(status: 200), try JSONSerialization.data(withJSONObject: ["favorites": items]))
            }
            var items: [FavoriteSong] = []
            for index in 1...550 { items.append(try Self.favourite(String(format: "MP-%04d", index))) }
            let session = viewModel.syncMonitor.sessionNumber
            _ = try? await viewModel.sendFavoriteAdds(items, session: session) { _ in
                viewModel.syncMonitor.startNewSession()   // the sign-in changes after the first group was taken
            }
            #expect(log.count("favorites_sync") == 1)
        }
    }

    @Test("A favourite the account does not return stays waiting")
    func unreturnedFavouriteStaysWaiting() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                guard RequestHarness.action(of: request) == "favorites_sync" else { return try online(request) }
                return (RequestHarness.response(status: 200), Data(#"{"favorites":[]}"#.utf8))
            }
            let song = try #require(SongID(rawValue: "MP-0023"))
            await viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 23)
            #expect(try await viewModel.offlineStore.pendingFavoriteOps().count == 1)
            #expect(viewModel.isFavorite(song))
        }
    }

    @Test("A song removed while its group of a bulk add is being sent ends up removed")
    func removalDuringBulkAddIsNotUndone() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let account = AccountSongs()
            let viewModel = try await RequestHarness.makeViewModel()
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                switch RequestHarness.action(of: request) {
                case "favorites_sync":
                    log.add("favorites_sync")
                    let object = try JSONSerialization.jsonObject(with: RequestHarness.bodyData(of: request)) as? [String: Any]
                    let items = object?["favorites"] as? [[String: Any]] ?? []
                    if log.count("favorites_sync") == 2 { Thread.sleep(forTimeInterval: 0.6) }
                    account.add(items.compactMap { $0["id"] as? String })
                    return (RequestHarness.response(status: 200), try JSONSerialization.data(withJSONObject: ["favorites": items]))
                case "favorites_remove":
                    let object = try JSONSerialization.jsonObject(with: RequestHarness.bodyData(of: request)) as? [String: Any]
                    if let id = object?["song_id"] as? String { account.remove(id) }
                    return (RequestHarness.response(status: 200), Data(#"{"ok":true}"#.utf8))
                default: return try online(request)
                }
            }
            for index in 1...550 { try await viewModel.offlineStore.upsertFavorite(try Self.favourite(String(format: "MP-%04d", index))) }
            viewModel.hasLoadedFavoritesFromCache = false
            await viewModel.loadFavoritesIfNeeded()
            let target = try #require(viewModel.favorites.last)
            viewModel.syncMonitor.mergeQuestion = MergeQuestion(userId: 7, favorites: 550, setlists: 0)
            async let answer: Void = viewModel.answerMergeQuestion(.add)
            for _ in 0..<200 where log.count("favorites_sync") < 2 { try await Task.sleep(for: .milliseconds(20)) }
            await viewModel.toggleFavorite(songId: target.songId, title: "T", songbookAbbreviation: "MP", number: 1)
            await answer
            #expect(!viewModel.isFavorite(target.songId))
            #expect(!account.contains(target.songId.rawValue))
            #expect(try await viewModel.offlineStore.pendingFavoriteOps().isEmpty)
        }
    }

    @Test("A list edited here and deleted elsewhere is kept as a new list even when another list changes during the send")
    func editedListKeptWhenAnotherChangeLands() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            viewModel.setlistSyncStateStore.record("2026-12-26 09:00:00", forUser: 7)
            let list = try await RequestHarness.localSetlist(viewModel, name: "Sunday")
            let online = try #require(MockURLProtocol.requestHandler)
            let started = RequestFlag(false)
            let deletedId = list.id
            MockURLProtocol.requestHandler = { request in
                guard RequestHarness.action(of: request) == "user_setlists_sync" else { return try online(request) }
                let object = try JSONSerialization.jsonObject(with: RequestHarness.bodyData(of: request)) as? [String: Any]
                let all = object?["setlists"] as? [[String: Any]] ?? []
                let sent = all.filter { ($0["id"] as? String) != deletedId }
                if sent.count != all.count {
                    started.value = true
                    Thread.sleep(forTimeInterval: 0.5)
                    let reply: [String: Any] = ["setlists": sent, "syncedAt": "2026-12-26 10:00:00", "tombstones": [["id": deletedId, "reason": "user"]]]
                    return (RequestHarness.response(status: 200), try JSONSerialization.data(withJSONObject: reply))
                }
                return (RequestHarness.response(status: 200), try JSONSerialization.data(withJSONObject: ["setlists": sent, "syncedAt": "2026-12-26 10:00:01"]))
            }
            let entry = SetlistSongEntry(songId: try #require(SongID(rawValue: "MP-0001")), title: "T", songbookAbbreviation: "MP", number: 1)
            async let edit: Void = viewModel.addSong(entry, to: list.id)
            for _ in 0..<200 where !started.value { try await Task.sleep(for: .milliseconds(20)) }
            viewModel.syncMonitor.noteSetlistChange("another-list")   // a different list changes while the send is out
            await edit
            let keptId = AppRootViewModel.recoveryCopyId(for: deletedId)
            let stored = try await viewModel.offlineStore.allSetlists()
            #expect(stored.contains { $0.id == keptId && $0.songs.count == 1 })
            #expect(!stored.contains { $0.id == deletedId })
            #expect(!(try await viewModel.offlineStore.pendingSetlistOps()).contains { $0.setlistId == deletedId })
        }
    }

    @Test("The first send of a person's set lists reads the account first and quotes its clock reading")
    func firstSendQuotesReading() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let bodies = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if RequestHarness.action(of: request) == "user_setlists_sync" {
                    bodies.add(String(decoding: RequestHarness.bodyData(of: request), as: UTF8.self))
                }
                return try online(request)
            }
            #expect(viewModel.setlistSyncStateStore.syncedAt(forUser: 7) == nil)
            let list = try await RequestHarness.localSetlist(viewModel, name: "Sunday")
            try await viewModel.offlineStore.enqueuePendingSetlistOp(PendingSetlistOp(setlistId: list.id, operation: .upsert, snapshot: list))
            viewModel.syncMonitor.noteSetlistChange(list.id)
            _ = await viewModel.pushCurrentSetlistsToServer()
            let sent = bodies.all
            #expect(sent.count == 2)
            #expect(!(sent.first ?? "").contains(list.id))
            #expect((sent.last ?? "").contains("2026-12-26 10:00:00"))
            #expect((sent.last ?? "").contains(list.id))
        }
    }
}

/// A thread-safe set of song ids standing in for the account's favourites.
final class AccountSongs: @unchecked Sendable {
    private let lock = NSLock()
    private var ids: Set<String> = []
    func add(_ more: [String]) { lock.lock(); ids.formUnion(more); lock.unlock() }
    func remove(_ id: String) { lock.lock(); ids.remove(id); lock.unlock() }
    func contains(_ id: String) -> Bool { lock.lock(); defer { lock.unlock() }; return ids.contains(id) }
}
