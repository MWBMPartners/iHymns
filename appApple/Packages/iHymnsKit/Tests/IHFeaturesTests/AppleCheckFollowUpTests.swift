// AppleCheckFollowUpTests.swift
// IHFeaturesTests
//
// ELI5: Two faults a check found (#2580). A song page that iPhone briefly says has gone must still show
// its song, and an app that has never heard which kind of reader it has must not keep the full library
// once the server says "public-domain only".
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

@Suite("Apple check follow-ups (#2580)", .serialized)
struct AppleCheckFollowUpTests {

    private static func response(_ status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    private actor Tokens: TokenStoring {
        func save(_ token: String) async throws {}
        func load() async throws -> String? { nil }
        func delete() async throws {}
    }

    /// Records deletions, and can run something while the index is being emptied.
    private actor Index: SpotlightIndexing {
        private(set) var deletions = 0
        private var during: (@Sendable () async -> Void)?
        func setDuring(_ work: @escaping @Sendable () async -> Void) { during = work }
        func indexEntries(_ entries: [SpotlightIndexEntry], inDomain domain: String) async throws {}
        func deleteDomain(_ domain: String) async throws {
            deletions += 1
            // Once only: the reload's own re-index empties the index again.
            let work = during
            during = nil
            await work?()
        }
    }

    @MainActor
    private func makeViewModel(index: Index = Index()) throws -> AppRootViewModel {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession())
        return AppRootViewModel(
            sessionController: SessionController(tokenStore: Tokens(), apiClient: apiClient),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            spotlightIndexer: SpotlightIndexer(index: index, defaults: UserDefaults(suiteName: "test.followup.\(UUID().uuidString)") ?? .standard)
        )
    }

    private static func memory() -> (ContentScopeMemory, String) {
        let suite = "test.followup.scope.\(UUID().uuidString)"
        return (ContentScopeMemory(defaults: UserDefaults(suiteName: suite) ?? .standard), suite)
    }

    @Test("A song still loads when the page's own task is cancelled")
    func cancelledPageTaskStillLoads() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let detail = try ContractFixtures.songDetail()
            let asked = LockedCounter()
            let release = DispatchSemaphore(value: 0)
            MockURLProtocol.requestHandler = { request in
                guard request.url?.query?.contains("action=song_detail") == true else { return (Self.response(503), Data()) }
                _ = asked.increment()
                _ = release.wait(timeout: .now() + 5)
                return (Self.response(200), detail)
            }
            defer { MockURLProtocol.requestHandler = nil }
            let root = try await makeViewModel()
            let id = try #require(SongID(rawValue: "CP-1"))
            let model = await SongDetailViewModel(songId: id, rootViewModel: root)

            let page = Task { await model.loadIfNeeded() }
            for _ in 0..<300 where asked.current == 0 { try await Task.sleep(for: .milliseconds(10)) }
            page.cancel()
            release.signal()
            await page.value

            let state = await model.loadState
            guard case .loaded = state else {
                Issue.record("expected a loaded song, got \(state)")
                return
            }
        }
    }

    @Test("A first answer of public-domain empties what was stored, and saved songs; licensed keeps them")
    func firstPublicDomainAnswerEmpties() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            MockURLProtocol.requestHandler = { _ in (Self.response(503), Data()) }
            defer { MockURLProtocol.requestHandler = nil }
            let summaries = try APIClient.decodeSongsIndex(from: ContractFixtures.songsIndex())
            let detail = try APIClient.decodeSongDetail(from: ContractFixtures.songDetail())

            for (scope, keeps) in [(ContentScope.licensed, true), (.publicDomain, false)] {
                let (memory, suite) = Self.memory()
                defer { UserDefaults(suiteName: suite)?.removePersistentDomain(forName: suite) }
                let index = Index()
                let viewModel = try await makeViewModel(index: index)
                try await viewModel.offlineStore.upsert(summaries)
                try await viewModel.offlineStore.saveSongForOffline(detail)

                await viewModel.applyContentScope(scope, memory: memory)

                #expect(memory.load() == scope)
                #expect(try await viewModel.offlineStore.allSongSummaries().isEmpty != keeps)
                #expect(try await viewModel.offlineStore.allSavedSongs().isEmpty != keeps)
                #expect(await index.deletions == (keeps ? 0 : 1))
            }
        }
    }

    @Test("After the stored list is told to go, an empty answer is believed even if it is still there")
    func emptyAnswerTrustedAfterClear() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            MockURLProtocol.requestHandler = { _ in (Self.response(200), Data(#"{"songs":[]}"#.utf8)) }
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel()
            await viewModel.forgetStoredSongList()
            // As if the delete had failed and the old list were still stored.
            try await viewModel.offlineStore.upsert(APIClient.decodeSongsIndex(from: ContractFixtures.songsIndex()))

            await viewModel.loadCatalogue()
            await viewModel.settleCatalogueWork()

            #expect(await viewModel.loadedCatalogue.isEmpty)
        }
    }

    @Test("A screen that asks for the list while sign-out clears it still gets an answer")
    func askDuringSignOutIsAnswered() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let full = try ContractFixtures.songsIndex()
            MockURLProtocol.requestHandler = { _ in (Self.response(200), full) }
            defer { MockURLProtocol.requestHandler = nil }
            let (memory, suite) = Self.memory()
            defer { UserDefaults(suiteName: suite)?.removePersistentDomain(forName: suite) }
            let index = Index()
            let viewModel = try await makeViewModel(index: index)
            await index.setDuring { _ = await viewModel.startCatalogueLoad() }

            await viewModel.clearContentScopeAtSignOut(memory: memory)
            await viewModel.settleCatalogueWork()

            let state = await viewModel.catalogueLoadState
            guard case .loaded(let songs) = state else {
                Issue.record("expected a loaded list, got \(state)")
                return
            }
            #expect(!songs.isEmpty)
        }
    }
}
