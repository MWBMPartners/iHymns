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

            await MainActor.run { viewModel.contentScopeMemory = memory }
            await viewModel.clearContentScopeAtSignOut()
            await viewModel.settleCatalogueWork()

            let state = await viewModel.catalogueLoadState
            guard case .loaded(let songs) = state else {
                Issue.record("expected a loaded list, got \(state)")
                return
            }
            #expect(!songs.isEmpty)
        }
    }

    // MARK: - Sign-out and saved songs (D-252)

    private static func status(_ word: String) -> Data { Data(#"{"contentScope":"\#(word)"}"#.utf8) }

    /// Signs out with `remembered` on the device, then hears `public-domain` again as the next launch would.
    /// `duringSignOut` is the server's answer to the sign-out's own question; `nil` means offline.
    @MainActor
    private func savedAfterSignOut(
        remembered: ContentScope, duringSignOut: String?, live: ContentScope? = nil
    ) async throws -> (atOnce: Int, recentAtOnce: Int, savedLater: Int, recentLater: Int, word: ContentScope?) {
        let answer = duringSignOut.map(Self.status)
        MockURLProtocol.requestHandler = { request in
            guard let answer, request.url?.query?.contains("action=app_status") == true else { return (Self.response(503), Data()) }
            return (Self.response(200), answer)
        }
        defer { MockURLProtocol.requestHandler = nil }
        let (memory, suite) = Self.memory()
        defer { UserDefaults(suiteName: suite)?.removePersistentDomain(forName: suite) }
        memory.save(remembered)
        let detail = try APIClient.decodeSongDetail(from: ContractFixtures.songDetail())
        let viewModel = try makeViewModel()
        if let live { viewModel.appStatus = AppStatus(captcha: nil, contentScope: live) }
        try await viewModel.offlineStore.saveSongForOffline(detail)
        viewModel.recordRecentlyViewed(detail)

        await MainActor.run { viewModel.contentScopeMemory = memory }
        await viewModel.clearContentScopeAtSignOut()
        let atOnce = try await viewModel.offlineStore.allSavedSongs().count
        let recentAtOnce = viewModel.recentlyViewedSongs.count
        // Saved by the person now using the device.
        try await viewModel.offlineStore.saveSongForOffline(detail)
        viewModel.recordRecentlyViewed(detail)
        await viewModel.applyContentScope(.publicDomain, memory: memory)
        await viewModel.settleCatalogueWork()
        return (atOnce, recentAtOnce, try await viewModel.offlineStore.allSavedSongs().count,
                viewModel.recentlyViewedSongs.count, memory.load())
    }

    @Test("A public-domain reader signs out: saved songs and recently viewed stay, online or offline")
    func publicDomainSignOutKeeps() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            for answer in ["public-domain", nil] {
                let seen = try await self.savedAfterSignOut(remembered: .publicDomain, duringSignOut: answer)
                #expect(seen.atOnce == 1 && seen.recentAtOnce == 1)
                #expect(seen.savedLater == 1 && seen.recentLater == 1)
                #expect(seen.word == .publicDomain)
            }
        }
    }

    @Test("A licensed reader signs out: cleared at once, and what is saved afterwards stays")
    func licensedSignOutClearsOnce() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            // Remembered as licensed, or only heard as licensed by a later status read.
            for (remembered, live) in [(ContentScope.licensed, ContentScope?.none), (.publicDomain, .licensed)] {
                let seen = try await self.savedAfterSignOut(remembered: remembered, duringSignOut: "public-domain", live: live)
                #expect(seen.atOnce == 0 && seen.recentAtOnce == 0)
                #expect(seen.savedLater == 1 && seen.recentLater == 1)
                #expect(seen.word == .publicDomain)
            }
        }
    }

    @Test("A licensed reader signs out offline: cleared at once; the next public-domain answer clears again")
    func licensedSignOutOffline() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let seen = try await self.savedAfterSignOut(remembered: .licensed, duringSignOut: nil)
            #expect(seen.atOnce == 0 && seen.recentAtOnce == 0)
            // Nothing could be remembered, so the first answer that arrives empties once more.
            #expect(seen.savedLater == 0 && seen.recentLater == 0)
            #expect(seen.word == .publicDomain)

            // Heard as licensed only by a later status read: cleared at once, with no network to ask.
            let heard = try await self.savedAfterSignOut(remembered: .publicDomain, duringSignOut: nil, live: .licensed)
            #expect(heard.atOnce == 0 && heard.recentAtOnce == 0)
        }
    }

    @Test("A song that arrives after sign-out is not put in recently viewed")
    func lateSongIsNotRecorded() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let detail = try ContractFixtures.songDetail()
            for signsOut in [true, false] {
                let asked = LockedCounter()
                let release = DispatchSemaphore(value: 0)
                MockURLProtocol.requestHandler = { request in
                    guard request.url?.query?.contains("action=song_detail") == true else { return (Self.response(503), Data()) }
                    _ = asked.increment()
                    _ = release.wait(timeout: .now() + 5)
                    return (Self.response(200), detail)
                }
                defer { MockURLProtocol.requestHandler = nil }
                let root = try await self.makeViewModel()
                await root.clearContentScopedLocalData()
                let model = await SongDetailViewModel(songId: try #require(SongID(rawValue: "CP-1")), rootViewModel: root)

                let page = Task { await model.loadIfNeeded() }
                for _ in 0..<300 where asked.current == 0 { try await Task.sleep(for: .milliseconds(10)) }
                if signsOut { await root.resetLocalUserState() }
                release.signal()
                await page.value

                #expect(await root.recentlyViewedSongs.isEmpty == signsOut)
                await root.clearContentScopedLocalData()
            }
        }
    }
}
