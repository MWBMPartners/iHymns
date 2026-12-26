// AccountWaitingChangesTests.swift
// IHFeaturesTests
//
// ELI5: Checks what happens to changes that are waiting to be sent (favourites and set lists) when the signed-in
// account changes, when a request is only read by the site, when a request carries too many items, and when two
// quick taps on one heart reach the site in the wrong order.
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

@Suite("Waiting changes and the account (#2300)", .serialized)
struct AccountWaitingChangesTests {

    private static func favourite(_ id: String) throws -> FavoriteSong {
        FavoriteSong(songId: try #require(SongID(rawValue: id)), title: id, songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date())
    }

    /// Wraps the harness's server so every request's action is recorded first.
    private static func recording(_ log: RequestLog, then online: @escaping @Sendable (URLRequest) throws -> (HTTPURLResponse, Data)) -> @Sendable (URLRequest) throws -> (HTTPURLResponse, Data) {
        { request in
            log.add(RequestHarness.action(of: request))
            return try online(request)
        }
    }

    @Test("A change waiting from another account is not sent when someone else signs in, even with nothing to show")
    func waitingChangeFromAnotherAccountNotSent() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                log.add(RequestHarness.action(of: request))
                if RequestHarness.action(of: request) == "user_setlists_sync" { log.add("body:" + String(decoding: RequestHarness.bodyData(of: request), as: UTF8.self)) }
                return try online(request)
            }
            viewModel.syncMonitor.owner.setOwner(5)   // the device's items were last agreed with another account
            let song = try #require(SongID(rawValue: "MP-0003"))
            try await viewModel.offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: song, operation: .remove, favorite: nil))
            try await viewModel.offlineStore.enqueuePendingSetlistOp(PendingSetlistOp(setlistId: "gone", operation: .delete, snapshot: nil))
            await viewModel.decideAfterSignIn(interactive: false)
            #expect(log.count("favorites_remove") == 0)
            #expect(!log.all.contains { $0.hasPrefix("body:") && $0.contains("gone") })
            #expect(try await viewModel.offlineStore.pendingFavoriteOps().isEmpty)
            #expect(try await viewModel.offlineStore.pendingSetlistOps().isEmpty)
        }
    }

    @Test("A change waiting from the same account is still sent after it signs in again")
    func waitingChangeFromSameAccountStillSent() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = Self.recording(log, then: online)
            viewModel.syncMonitor.owner.setOwner(7)
            let song = try #require(SongID(rawValue: "MP-0003"))
            try await viewModel.offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: song, operation: .remove, favorite: nil))
            await viewModel.decideAfterSignIn(interactive: false)
            #expect(log.count("favorites_remove") == 1)
        }
    }

    @Test("A saved sign-in that was not accepted at launch shows none of the account's favourites")
    func rejectedSignInShowsNoAccountFavourites() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            let song = try #require(SongID(rawValue: "MP-0004"))
            try await viewModel.offlineStore.upsertFavorite(try Self.favourite("MP-0004"))
            viewModel.hasLoadedFavoritesFromCache = false
            await viewModel.loadFavoritesIfNeeded()
            #expect(viewModel.isFavorite(song))
            try await viewModel.sessionController.signOut()
            viewModel.hasLoadedFavoritesFromCache = false
            viewModel.hasFinishedSessionRestore = true
            await viewModel.loadFavoritesIfNeeded()
            #expect(!viewModel.isFavorite(song))
            // The favourite is still saved on the device for that person's next sign-in.
            #expect(try await viewModel.offlineStore.allFavorites().count == 1)
        }
    }

    @Test("A device with no recorded account still shows its own favourites while signed out")
    func deviceOwnFavouritesStillShown() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            let song = try #require(SongID(rawValue: "MP-0004"))
            try await viewModel.offlineStore.upsertFavorite(try Self.favourite("MP-0004"))
            try await viewModel.sessionController.signOut()
            viewModel.hasLoadedFavoritesFromCache = false
            viewModel.hasFinishedSessionRestore = true
            await viewModel.loadFavoritesIfNeeded()
            #expect(viewModel.isFavorite(song))
        }
    }

    @Test("The first read of the set lists after signing in records the account's clock reading for the next send")
    func firstReadRecordsReading() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            #expect(viewModel.setlistSyncStateStore.syncedAt(forUser: 7) == nil)
            await viewModel.refreshSetlistsFromServer()
            #expect(viewModel.setlistSyncStateStore.syncedAt(forUser: 7) == "2026-12-26 10:00:00")
        }
    }

    @Test("An edit to a set list that was deleted elsewhere is kept as a new list")
    func editedListDeletedElsewhereIsKept() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            let list = try await RequestHarness.localSetlist(viewModel, name: "Sunday")
            let online = try #require(MockURLProtocol.requestHandler)
            let deletedId = list.id
            MockURLProtocol.requestHandler = { request in
                guard RequestHarness.action(of: request) == "user_setlists_sync" else { return try online(request) }
                // The account refuses the deleted list and keeps every other list it is given.
                let object = try JSONSerialization.jsonObject(with: RequestHarness.bodyData(of: request)) as? [String: Any]
                let sent = (object?["setlists"] as? [[String: Any]] ?? []).filter { ($0["id"] as? String) != deletedId }
                let reply: [String: Any] = ["setlists": sent, "syncedAt": "2026-12-26 10:00:00", "tombstones": [["id": deletedId, "reason": "user"]]]
                return (RequestHarness.response(status: 200), try JSONSerialization.data(withJSONObject: reply))
            }
            let entry = SetlistSongEntry(songId: try #require(SongID(rawValue: "MP-0001")), title: "T", songbookAbbreviation: "MP", number: 1)
            await viewModel.addSong(entry, to: list.id)
            let kept = viewModel.setlists.filter { $0.name == "Sunday" && $0.id != deletedId }
            #expect(kept.count == 1)
            #expect(kept.first?.songs.count == 1)
            // The kept copy is sent on with the same chain of sends, and the account took it.
            #expect(try await viewModel.offlineStore.pendingSetlistOps().isEmpty)
            #expect(try await viewModel.offlineStore.allSetlists().contains { $0.id == kept.first?.id })
        }
    }

    @Test("Adding and then removing a favourite ends removed even when the add reaches the site last")
    func addThenRemoveEndsRemoved() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let accountHasIt = RequestFlag(false)
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                switch RequestHarness.action(of: request) {
                case "favorites_sync":
                    Thread.sleep(forTimeInterval: 0.5)
                    accountHasIt.value = true
                    return (RequestHarness.response(status: 200), Data(#"{"favorites":[{"id":"MP-0009","tags":[]}]}"#.utf8))
                case "favorites_remove":
                    accountHasIt.value = false
                    return (RequestHarness.response(status: 200), Data(#"{"ok":true}"#.utf8))
                default: return try online(request)
                }
            }
            let song = try #require(SongID(rawValue: "MP-0009"))
            async let add: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 9)
            try await Task.sleep(for: .milliseconds(150))
            async let remove: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 9)
            _ = await (add, remove)
            #expect(!viewModel.isFavorite(song))
            #expect(accountHasIt.value == false)
            #expect(try await viewModel.offlineStore.pendingFavoriteOps().isEmpty)
        }
    }

    @Test("A send the site only read (saving paused) does not clear the waiting favourite")
    func readOnlyAnswerKeepsWaitingFavourite() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                guard RequestHarness.action(of: request) == "favorites_sync" else { return try online(request) }
                return (RequestHarness.response(status: 200), Data(#"{"favorites":[],"syncedAt":null,"truncated":false,"cap":500,"readOnly":true}"#.utf8))
            }
            let song = try #require(SongID(rawValue: "MP-0010"))
            await viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 10)
            #expect(try await viewModel.offlineStore.pendingFavoriteOps().count == 1)
            #expect(viewModel.syncMonitor.refused)
            #expect(viewModel.isFavorite(song))
        }
    }

    @Test("More than 500 favourites are sent in groups of at most 500 and every one reaches the account")
    func manyFavouritesSentInGroups() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let sizes = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                guard RequestHarness.action(of: request) == "favorites_sync" else { return try online(request) }
                let object = try JSONSerialization.jsonObject(with: RequestHarness.bodyData(of: request)) as? [String: Any]
                let items = object?["favorites"] as? [[String: Any]] ?? []
                sizes.add(String(items.count))
                let taken = Array(items.prefix(500))
                let reply: [String: Any] = ["favorites": taken, "truncated": items.count > 500]
                return (RequestHarness.response(status: 200), try JSONSerialization.data(withJSONObject: reply))
            }
            for index in 1...550 {
                try await viewModel.offlineStore.upsertFavorite(try Self.favourite(String(format: "MP-%04d", index)))
            }
            viewModel.hasLoadedFavoritesFromCache = false
            await viewModel.loadFavoritesIfNeeded()
            viewModel.syncMonitor.mergeQuestion = MergeQuestion(userId: 7, favorites: 550, setlists: 0)
            await viewModel.answerMergeQuestion(.add)
            #expect(sizes.all.compactMap(Int.init).allSatisfy { $0 <= 500 })
            #expect(sizes.all.compactMap(Int.init).reduce(0, +) == 550)
            #expect(try await viewModel.offlineStore.pendingFavoriteOps().isEmpty)
        }
    }

    @Test("Keep Only on This Device keeps the items set aside and sends nothing")
    func keepOnDeviceSendsNothing() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = Self.recording(log, then: online)
            let song = try #require(SongID(rawValue: "MP-0011"))
            try await viewModel.offlineStore.upsertFavorite(try Self.favourite("MP-0011"))
            try await viewModel.offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: song, operation: .add, favorite: try Self.favourite("MP-0011")))
            viewModel.hasLoadedFavoritesFromCache = false
            await viewModel.loadFavoritesIfNeeded()
            viewModel.syncMonitor.mergeQuestion = MergeQuestion(userId: 7, favorites: 1, setlists: 0)
            await viewModel.answerMergeQuestion(.keepOnDevice)
            #expect(log.count("favorites_sync") == 0)
            #expect(try await viewModel.offlineStore.pendingFavoriteOps().isEmpty)
            #expect(viewModel.syncMonitor.setAside.load().favorites.count == 1)
            #expect(viewModel.syncMonitor.owner.ownerId == 7)
        }
    }
}
