// AppRootViewModelSongPoolTests.swift
// IHFeaturesTests
//
// ELI5: Proves the number pad and shuffle are offered the right songs: the loaded list when there is
// one, the stored list with the saved songs named when there is no connection, nothing when there is
// nothing, and nothing of a licensed reader's after they sign out. (#2580)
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

@Suite("AppRootViewModel song pool (#2580)")
struct AppRootViewModelSongPoolTests {

    private actor InMemoryTokenStore: TokenStoring {
        private var token: String?
        func save(_ token: String) async throws { self.token = token }
        func load() async throws -> String? { token }
        func delete() async throws { token = nil }
    }

    private struct NoSpotlight: SpotlightIndexing {
        func indexEntries(_ entries: [SpotlightIndexEntry], inDomain domain: String) async throws {}
        func deleteDomain(_ domain: String) async throws {}
    }

    /// A view model whose server answers every request with `status` and `body`.
    @MainActor
    private func makeViewModel(status: Int, body: Data) throws -> AppRootViewModel {
        let session = MockURLProtocol.makeSession { request in
            // swiftlint:disable:next force_unwrapping
            (HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil, headerFields: nil)!, body)
        }
        let apiClient = APIClient(environment: .dev, session: session)
        return AppRootViewModel(
            sessionController: SessionController(tokenStore: InMemoryTokenStore(), apiClient: apiClient),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            spotlightIndexer: SpotlightIndexer(
                index: NoSpotlight(),
                defaults: UserDefaults(suiteName: "test.spotlight.\(UUID().uuidString)") ?? .standard
            )
        )
    }

    @Test("A loaded list is the pool, and everything in it can be opened")
    @MainActor
    func online() async throws {
        let viewModel = try makeViewModel(status: 200, body: ContractFixtures.songsIndex())
        await viewModel.loadCatalogue()
        await viewModel.settleCatalogueWork()

        let pool = await viewModel.songPool()

        #expect(pool.songs == viewModel.loadedCatalogue)
        #expect(!pool.songs.isEmpty)
        #expect(!pool.isOffline)
        #expect(pool.songs.allSatisfy { pool.canOpen($0.songId) })
    }

    @Test("With no connection the stored list is used and only saved songs can be opened")
    @MainActor
    func offline() async throws {
        let viewModel = try makeViewModel(status: 503, body: Data())
        let summaries = try APIClient.decodeSongsIndex(from: ContractFixtures.songsIndex())
        try await viewModel.offlineStore.replaceAllSongSummaries(summaries)
        let detail = try APIClient.decodeSongDetail(from: ContractFixtures.songDetail())
        try await viewModel.offlineStore.saveSongForOffline(detail)
        await viewModel.loadCatalogue()

        let pool = await viewModel.songPool()

        #expect(pool.isOffline)
        #expect(pool.songs.count == summaries.count)
        #expect(pool.savedSongIDs == [detail.songId])
        #expect(pool.canOpen(detail.songId))
        let unsaved = summaries.first { $0.songId != detail.songId }
        #expect(unsaved.map { pool.canOpen($0.songId) } == false)
    }

    @Test("Nothing loaded and nothing stored gives an empty pool")
    @MainActor
    func empty() async throws {
        let viewModel = try makeViewModel(status: 503, body: Data())
        await viewModel.loadCatalogue()
        let pool = await viewModel.songPool()
        #expect(pool.songs.isEmpty)
        #expect(pool.savedSongIDs.isEmpty)
    }

    @Test("After a licensed reader signs out the pool holds none of their songs")
    @MainActor
    func signedOut() async throws {
        let suite = "test.songpool.\(UUID().uuidString)"
        defer { UserDefaults(suiteName: suite)?.removePersistentDomain(forName: suite) }
        let memory = ContentScopeMemory(defaults: UserDefaults(suiteName: suite) ?? .standard)
        memory.save(.licensed)
        let viewModel = try makeViewModel(status: 503, body: Data())
        let summaries = try APIClient.decodeSongsIndex(from: ContractFixtures.songsIndex())
        try await viewModel.offlineStore.replaceAllSongSummaries(summaries)

        await MainActor.run { viewModel.contentScopeMemory = memory }
        await viewModel.clearContentScopeAtSignOut()
        await viewModel.settleCatalogueWork()

        #expect(await viewModel.songPool().songs.isEmpty)
    }
}
