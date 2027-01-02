// AppRootViewModelContentScopeTests.swift
// IHFeaturesTests
//
// ELI5: Proves that when the kind of reader changes (#2280), the device empties what it saved for the
// other kind: the cached song list and the Spotlight index, and that a licensed reader signing out does
// the same while an unlicensed one's sign-out does not. Uses a spy for Spotlight (never the real index).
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

@Suite("AppRootViewModel content scope (#2280)", .serialized)
struct AppRootViewModelContentScopeTests {

    private static func response(status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    private actor InMemoryTokenStore: TokenStoring {
        private var token: String?
        func save(_ token: String) async throws { self.token = token }
        func load() async throws -> String? { token }
        func delete() async throws { token = nil }
    }

    private actor SpySpotlightIndex: SpotlightIndexing {
        private(set) var deletedDomains: [String] = []
        func indexEntries(_ entries: [SpotlightIndexEntry], inDomain domain: String) async throws {}
        func deleteDomain(_ domain: String) async throws { deletedDomains.append(domain) }
    }

    private static func memory() -> (ContentScopeMemory, String) {
        let suite = "test.contentscope.vm.\(UUID().uuidString)"
        return (ContentScopeMemory(defaults: UserDefaults(suiteName: suite) ?? .standard), suite)
    }

    @MainActor
    private func makeViewModel(spy: SpySpotlightIndex) throws -> AppRootViewModel {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession())
        let sessionController = SessionController(tokenStore: InMemoryTokenStore(), apiClient: apiClient)
        return AppRootViewModel(
            sessionController: sessionController,
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            spotlightIndexer: SpotlightIndexer(
                index: spy,
                defaults: UserDefaults(suiteName: "test.spotlight.\(UUID().uuidString)") ?? .standard
            )
        )
    }

    @Test("Sign-out drops the song list from memory, and a list asked for before it is ignored")
    func signOutDropsTheSongListAndIgnoresALateAnswer() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let (memory, suite) = Self.memory()
            defer { UserDefaults(suiteName: suite)?.removePersistentDomain(forName: suite) }
            memory.save(.licensed)
            let full = try ContractFixtures.songsIndex()
            let calls = LockedCounter()
            let release = DispatchSemaphore(value: 0)
            MockURLProtocol.requestHandler = { _ in
                if calls.increment() == 1 {
                    _ = release.wait(timeout: .now() + 5)
                    return (Self.response(status: 200), full)
                }
                return (Self.response(status: 503), Data())
            }
            defer { MockURLProtocol.requestHandler = nil }

            let viewModel = try await makeViewModel(spy: SpySpotlightIndex())
            let early = Task { await viewModel.loadCatalogue() }
            for _ in 0..<300 where calls.current == 0 { try await Task.sleep(for: .milliseconds(10)) }
            #expect(calls.current == 1)
            await MainActor.run { viewModel.contentScopeMemory = memory }
            await viewModel.clearContentScopeAtSignOut()
            #expect(await viewModel.loadedCatalogue.isEmpty)
            release.signal()
            await early.value
            await viewModel.loadCatalogueIfNeeded()
            await viewModel.settleCatalogueWork()

            #expect(await viewModel.loadedCatalogue.isEmpty)
            #expect(try await viewModel.offlineStore.allSongSummaries().isEmpty)
        }
    }

    @Test("Emptying removes the cached song list and clears the Spotlight index")
    func clearEmptiesStores() async throws {
        let spy = SpySpotlightIndex()
        let viewModel = try await makeViewModel(spy: spy)
        let summaries = try APIClient.decodeSongsIndex(from: ContractFixtures.songsIndex())
        try await viewModel.offlineStore.upsert(summaries)
        #expect(try await viewModel.offlineStore.allSongSummaries().count == summaries.count)

        await viewModel.clearContentScopedLocalData()

        #expect(try await viewModel.offlineStore.allSongSummaries().isEmpty)
        #expect(await spy.deletedDomains == [SpotlightIndexer.domainIdentifier])
    }

    @Test("Every sign-out empties the song list and Spotlight, and keeps only a public-domain word")
    func signOutEmptiesTheList() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            MockURLProtocol.requestHandler = { _ in (Self.response(status: 503), Data()) }
            defer { MockURLProtocol.requestHandler = nil }
            try await self.checkSignOutEmptiesTheList()
        }
    }

    private func checkSignOutEmptiesTheList() async throws {
        let (licensedMemory, suite1) = Self.memory()
        let (publicMemory, suite2) = Self.memory()
        defer {
            UserDefaults(suiteName: suite1)?.removePersistentDomain(forName: suite1)
            UserDefaults(suiteName: suite2)?.removePersistentDomain(forName: suite2)
        }
        licensedMemory.save(.licensed)
        publicMemory.save(.publicDomain)

        let spyA = SpySpotlightIndex()
        let a = try await makeViewModel(spy: spyA)
        await MainActor.run { a.contentScopeMemory = licensedMemory }
        await a.clearContentScopeAtSignOut()
        #expect(await spyA.deletedDomains.count == 1)
        #expect(licensedMemory.load() == nil)

        let spyB = SpySpotlightIndex()
        let b = try await makeViewModel(spy: spyB)
        await MainActor.run { b.contentScopeMemory = publicMemory }
        await b.clearContentScopeAtSignOut()
        #expect(await spyB.deletedDomains.count == 1)
        #expect(publicMemory.load() == .publicDomain)
    }

    @Test("Sign-out always tells the app to empty what it shows; a scope change does too (S1, #2333)")
    @MainActor
    func resetNotificationPosted() async throws {
        let (publicMemory, suite) = Self.memory()
        defer { UserDefaults(suiteName: suite)?.removePersistentDomain(forName: suite) }
        publicMemory.save(.publicDomain)
        let seen = ResetReasons()
        let center = NotificationCenter()
        let token = center.addObserver(forName: .ihContentScopeDidReset, object: nil, queue: nil) { note in
            if let reason = note.userInfo?[ContentScopeReset.reasonKey] as? String { seen.add(reason) }
        }
        defer { center.removeObserver(token) }

        let viewModel = try await makeViewModel(spy: SpySpotlightIndex())
        viewModel.contentScopeCenter = center
        await MainActor.run { viewModel.contentScopeMemory = publicMemory }
        await viewModel.clearContentScopeAtSignOut()
        #expect(seen.all == ["signedOut"])

        await viewModel.clearContentScopedLocalData()
        #expect(seen.all == ["signedOut", "scopeChanged"])
    }
}

private final class ResetReasons: @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String] = []
    func add(_ v: String) { lock.lock(); values.append(v); lock.unlock() }
    var all: [String] { lock.lock(); defer { lock.unlock() }; return values }
}
