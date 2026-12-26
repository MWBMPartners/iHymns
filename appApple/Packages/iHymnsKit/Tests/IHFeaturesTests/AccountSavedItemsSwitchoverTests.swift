// AccountSavedItemsSwitchoverTests.swift
// IHFeaturesTests
//
// ELI5: Checks the screens' view of favourites and set lists now comes from the saved items store: an old or foreign
// picture is ignored, edits made offline are still there after a restart, and nothing can be edited while the account
// is still being connected.
//
// DETAILED: #2300 step S6. Real view model, real in-memory store, pretend server. Never the Keychain (rule #60).
// Each test names the change that must turn it red.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Saved items on screen (#2300 S6)", .serialized)
struct AccountSavedItemsSwitchoverTests {
    private actor MemoryStore: TokenStoring {
        private var value: String?
        func save(_ token: String) async throws { value = token }
        func load() async throws -> String? { value }
        func delete() async throws { value = nil }
    }

    private func favorite(_ raw: String) throws -> FavoriteSong {
        FavoriteSong(songId: try #require(SongID(rawValue: raw)), title: raw, songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date(timeIntervalSince1970: 100))
    }

    @MainActor
    private func makeViewModel(store: OfflineStore) throws -> AppRootViewModel {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
        // swiftlint:disable:next force_unwrapping
        let defaults = UserDefaults(suiteName: "ih-switchover-tests-\(UUID().uuidString)")!
        return AppRootViewModel(
            sessionController: SessionController(tokenStore: MemoryStore(), apiClient: apiClient),
            apiClient: apiClient, offlineStore: store, liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            setlistSyncStateStore: SetlistSyncStateStore(defaults: defaults),
            setlistEditStampStore: SetlistEditStampStore(defaults: defaults),
            profileSync: ProfileSyncCoordinator(schema: try ProfileSchema.bundled(), defaults: defaults)
        )
    }

    private func snapshot(_ owner: SavedOwner, _ number: Int, favorites: [FavoriteSong]) -> SavedItemsSnapshot {
        SavedItemsSnapshot(number: number, owner: owner, favorites: favorites, setlists: [], unsentCount: 0, deviceOnlyCount: 0)
    }

    @Test("an older snapshot is ignored and a newer one is shown (red if the number check is dropped)")
    func olderSnapshotIgnored() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            let viewModel = try makeViewModel(store: try OfflineStore(path: nil))
            viewModel.syncMonitor.savedOwner = .device
            viewModel.show(snapshot(.device, 5, favorites: [try favorite("MP-1")]))
            #expect(viewModel.favorites.map(\.songId.rawValue) == ["MP-1"])
            viewModel.show(snapshot(.device, 4, favorites: []))
            #expect(viewModel.favorites.map(\.songId.rawValue) == ["MP-1"])
            viewModel.show(snapshot(.device, 6, favorites: [try favorite("MP-2")]))
            #expect(viewModel.favorites.map(\.songId.rawValue) == ["MP-2"])
        }
    }

    @Test("a snapshot for an owner that is not on screen is ignored (red if the owner check is dropped)")
    func otherOwnerIgnored() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            let viewModel = try makeViewModel(store: try OfflineStore(path: nil))
            viewModel.syncMonitor.savedOwner = .account(7)
            viewModel.show(snapshot(.account(8), 5, favorites: [try favorite("MP-1")]))
            #expect(viewModel.favorites.isEmpty)
            viewModel.show(snapshot(.account(7), 5, favorites: [try favorite("MP-2")]))
            #expect(viewModel.favorites.map(\.songId.rawValue) == ["MP-2"])
        }
    }

    @Test("edits made offline are still there, marked, after a restart (red if the sign-in mark is not recognised)")
    func offlineEditsSurviveRestart() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let store = try OfflineStore(path: nil)
            let first = try makeViewModel(store: store)
            MockURLProtocol.requestHandler = { request in
                let name = RequestHarness.action(of: request)
                if name == "auth_me" { return (RequestHarness.response(status: 200), Data(#"{"user":{"id":7,"username":"j","display_name":"J","role":"user"}}"#.utf8)) }
                if name == "favorites_sync" || name == "user_setlists_sync" { return (RequestHarness.response(status: 503), Data()) }
                return (RequestHarness.response(status: 200), Data(#"{"favorites":[],"setlists":[]}"#.utf8))
            }
            try await first.sessionController.signIn(token: "t")
            await first.refreshCurrentUser()
            let song = try #require(SongID(rawValue: "MP-9"))
            await first.toggleFavorite(songId: song, title: "Nine", songbookAbbreviation: "MP", number: 9)
            #expect(first.isFavorite(song))

            // A new launch on the same store: the same sign-in, no network at all.
            MockURLProtocol.requestHandler = { _ in throw URLError(.notConnectedToInternet) }
            let second = try makeViewModel(store: store)
            try await second.sessionController.signIn(token: "t")
            await second.loadFavoritesIfNeeded()
            #expect(second.isFavorite(song))
            let account = try #require(try await store.openAccount())
            #expect(try await store.savedFavoriteRows(owner: account.owner).filter(\.isMarked).count == 1)
            #expect(second.syncMonitor.isConnecting == false)
        }
    }

    @Test("while the account is still being connected nothing can be edited (red if connecting is treated as the device)")
    func connectingAllowsNoEdits() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let store = try OfflineStore(path: nil)
            let viewModel = try makeViewModel(store: store)
            MockURLProtocol.requestHandler = { _ in throw URLError(.notConnectedToInternet) }
            try await viewModel.sessionController.signIn(token: "t")   // signed in, but who it is is not known yet
            await viewModel.loadFavoritesIfNeeded()
            #expect(viewModel.syncMonitor.isConnecting)
            let song = try #require(SongID(rawValue: "MP-9"))
            await viewModel.toggleFavorite(songId: song, title: "Nine", songbookAbbreviation: "MP", number: 9)
            _ = await viewModel.createSetlist(name: "Nope")
            #expect(viewModel.favorites.isEmpty)
            #expect(viewModel.setlists.isEmpty)
            #expect(try await store.savedFavoriteRows(owner: .device).isEmpty)
            #expect(try await store.savedSetlistRows(owner: .device).isEmpty)
        }
    }
}
