// AppleReviewFixTests.swift
// IHFeaturesTests
//
// ELI5: Proves the faults found by the check of the new bottom bar stay fixed (#2580): the history
// screen empties for a new person, offline Shuffle only picks saved songs, sign-out always drops the
// song list, and an empty answer from the server does not wipe a held list.
//
// Uses a pretend server, an in-memory store and a Spotlight spy. Never the Keychain (rule #60).
import Foundation
import Testing
import IHAPITestSupport
import IHAppSupport
import IHTestFixtures
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Apple review fixes (#2580)", .serialized)
struct AppleReviewFixTests {

    private actor SpySpotlight: SpotlightIndexing {
        private(set) var deletes = 0
        func indexEntries(_ entries: [SpotlightIndexEntry], inDomain domain: String) async throws {}
        func deleteDomain(_ domain: String) async throws { deletes += 1 }
    }

    private actor NoToken: TokenStoring {
        func save(_ token: String) async throws {}
        func load() async throws -> String? { nil }
        func delete() async throws {}
    }

    private static let history = Data(#"{"history":[{"songId":"MP-1","title":"One","number":1,"songbook":"MP"}]}"#.utf8)
    private static let emptyIndex = Data(#"{"songs":[]}"#.utf8)

    @MainActor
    private func makeViewModel(spy: SpySpotlight, status: Int, body: Data) throws -> AppRootViewModel {
        let session = MockURLProtocol.makeSession { request in
            // swiftlint:disable:next force_unwrapping
            (HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil, headerFields: nil)!, body)
        }
        let apiClient = APIClient(environment: .dev, session: session, retryBaseDelaySeconds: 0.001)
        return AppRootViewModel(
            sessionController: SessionController(tokenStore: NoToken(), apiClient: apiClient),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            spotlightIndexer: SpotlightIndexer(
                index: spy,
                defaults: UserDefaults(suiteName: "test.spotlight.\(UUID().uuidString)") ?? .standard
            )
        )
    }

    private static func memory(_ scope: ContentScope?) -> ContentScopeMemory {
        let memory = ContentScopeMemory(defaults: UserDefaults(suiteName: "test.scope.\(UUID().uuidString)") ?? .standard)
        if let scope { memory.save(scope) }
        return memory
    }

    private static func summaries() throws -> [SongSummary] {
        try APIClient.decodeSongsIndex(from: ContractFixtures.songsIndex())
    }

    // MARK: - History

    @MainActor
    private func history(_ answer: @escaping @Sendable () -> (Int, Data)) async throws -> (AppRootViewModel, ViewingHistoryModel) {
        let viewModel = try await RequestHarness.makeViewModel { name in
            name == "song_history" ? answer() : RequestHarness.okEmpty(name)
        }
        viewModel.sessionState = .signedIn(token: "t")
        return (viewModel, ViewingHistoryModel(rootViewModel: viewModel))
    }

    @Test("History is emptied for a reset, a signed-out person and another person")
    func historyEmptied() async throws {
        try await MockTransportLock.shared.withLock { () async throws in try await self.checkHistoryEmptied() }
    }

    @MainActor
    private func checkHistoryEmptied() async throws {
        defer { MockURLProtocol.requestHandler = nil }
        let offline = RequestFlag(false)
        let (viewModel, model) = try await history { offline.value ? (503, Data()) : (200, Self.history) }

        await model.load()
        #expect(model.songs.count == 1)
        model.reset()
        #expect(model.songs.isEmpty && !model.hasLoaded)

        await model.load()
        viewModel.sessionState = .signedOut
        await model.load()
        #expect(model.songs.isEmpty && model.problem == nil)

        // Another person whose own list cannot be read must not be left looking at the first one's.
        viewModel.sessionState = .signedIn(token: "t")
        await model.load()
        #expect(model.songs.count == 1)
        viewModel.currentUser = nil
        offline.value = true
        await model.load()
        #expect(model.songs.isEmpty)
    }

    @Test("A 401 empties the history")
    func historyRejected() async throws {
        try await MockTransportLock.shared.withLock { () async throws in try await self.checkHistoryRejected() }
    }

    @MainActor
    private func checkHistoryRejected() async throws {
        defer { MockURLProtocol.requestHandler = nil }
        let rejected = RequestFlag(false)
        let (_, model) = try await history { rejected.value ? (401, Data()) : (200, Self.history) }
        await model.load()
        #expect(model.songs.count == 1)
        rejected.value = true
        await model.load()
        #expect(model.songs.isEmpty)
        #expect(model.problem != nil)
    }

    // MARK: - Shuffle, sign-out and the empty answer

    @Test("Offline Shuffle straight after launch picks only a saved song")
    @MainActor
    func shuffleBeforeTheFirstLoad() async throws {
        let viewModel = try makeViewModel(spy: SpySpotlight(), status: 503, body: Data())
        let summaries = try Self.summaries()
        try await viewModel.offlineStore.replaceAllSongSummaries(summaries)
        let detail = try APIClient.decodeSongDetail(from: ContractFixtures.songDetail())
        try await viewModel.offlineStore.saveSongForOffline(detail)

        // With the saved song as the current one, any unsaved song would be preferred.
        let outcome = await viewModel.shuffle(current: detail.songId)

        guard case .song(let song) = outcome else { Issue.record("no song: \(outcome)"); return }
        #expect(song.songId == detail.songId)
    }

    @Test("Sign-out empties the stored list and Spotlight whatever the app knew about the account")
    @MainActor
    func signOutAlwaysEmptiesTheList() async throws {
        for scope in [ContentScope.publicDomain, nil] {
            let spy = SpySpotlight()
            let viewModel = try makeViewModel(spy: spy, status: 503, body: Data())
            try await viewModel.offlineStore.replaceAllSongSummaries(try Self.summaries())

            await MainActor.run { viewModel.contentScopeMemory = Self.memory(scope) }
            await viewModel.clearContentScopeAtSignOut()

            #expect(try await viewModel.offlineStore.allSongSummaries().isEmpty)
            #expect(await spy.deletes >= 1)
        }
    }

    @Test("An empty answer keeps a held list and Spotlight")
    @MainActor
    func emptyAnswerKeepsTheHeldList() async throws {
        let spy = SpySpotlight()
        let viewModel = try makeViewModel(spy: spy, status: 200, body: Self.emptyIndex)
        let summaries = try Self.summaries()
        try await viewModel.offlineStore.replaceAllSongSummaries(summaries)

        await viewModel.loadCatalogue()
        await viewModel.settleCatalogueWork()

        #expect(viewModel.loadedCatalogue.count == summaries.count)
        #expect(try await viewModel.offlineStore.allSongSummaries().count == summaries.count)
        #expect(await spy.deletes == 0)
    }

    @Test("After the allowed songs change, an empty answer leaves nothing held (rule 57)")
    @MainActor
    func emptyAnswerAfterAScopeChange() async throws {
        let spy = SpySpotlight()
        let viewModel = try makeViewModel(spy: spy, status: 200, body: Self.emptyIndex)
        try await viewModel.offlineStore.replaceAllSongSummaries(try Self.summaries())

        await viewModel.applyContentScope(.publicDomain, memory: Self.memory(.licensed))
        await viewModel.settleCatalogueWork()

        #expect(viewModel.loadedCatalogue.isEmpty)
        #expect(try await viewModel.offlineStore.allSongSummaries().isEmpty)
        #expect(await spy.deletes >= 1)
    }
}
