// TVHomeViewModelTests.swift
// IHFeaturesTests
//
// ELI5: Checks that when who is signed in changes, the TV Home forgets what it was showing, and that
// signing out turns "This is my own TV" back off.
//
// DETAILED: H1 (#2343). Uses a mock network and in-memory stores; no Keychain (rule #60).
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("TVHomeViewModel (H1, #2343)", .serialized)
struct TVHomeViewModelTests {
    private actor InMemoryTokenStore: TokenStoring {
        private var token: String?
        func save(_ token: String) async throws { self.token = token }
        func load() async throws -> String? { token }
        func delete() async throws { token = nil }
    }

    @MainActor
    private func make(defaults: UserDefaults) throws -> (TVHomeViewModel, RecentlyProjectedStore) {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession())
        let root = AppRootViewModel(
            sessionController: SessionController(tokenStore: InMemoryTokenStore(), apiClient: apiClient),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            recentSearchesStore: RecentSearchesStore(defaults: defaults, key: "recents"),
            recentlyViewedStore: RecentlyViewedStore(defaults: defaults, key: "viewed")
        )
        let store = RecentlyProjectedStore(defaults: defaults, key: "projected")
        return (TVHomeViewModel(rootViewModel: root, store: store, defaults: defaults), store)
    }

    @Test("A scope reset empties the notebook; sign-out also turns the own-TV switch off")
    func scopeResetClears() async throws {
        try await MockTransportLock.shared.withLock {
            MockURLProtocol.requestHandler = { _ in
                (HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: 500, httpVersion: nil, headerFields: nil)!, Data())
            }
            defer { MockURLProtocol.requestHandler = nil }
            try await Self.runScopeReset(self)
        }
    }

    @MainActor
    private static func runScopeReset(_ suiteOwner: TVHomeViewModelTests) async throws {
        let suite = UserDefaults(suiteName: "ihtest.tvhome.\(UUID().uuidString)")!
        let (model, store) = try suiteOwner.make(defaults: suite)
        await model.recordProjected(SongID(songbookAbbreviation: "MP", number: 1))
        #expect(model.recentlyProjected.count == 1)
        TVHomeSettings.setOwnTV(true, suite)

        await model.handleScopeReset(reason: ContentScopeReset.Reason.scopeChanged.rawValue)
        #expect(model.recentlyProjected.isEmpty && store.load().isEmpty)
        #expect(TVHomeSettings.isOwnTV(suite))   // a scope change alone keeps the switch

        await model.handleScopeReset(reason: ContentScopeReset.Reason.signedOut.rawValue)
        #expect(!TVHomeSettings.isOwnTV(suite))
    }

    @Test("Until the catalogue is loaded Home shows no tiles")
    @MainActor
    func noTilesBeforeCatalogue() async throws {
        let suite = UserDefaults(suiteName: "ihtest.tvhome.\(UUID().uuidString)")!
        let (model, _) = try make(defaults: suite)
        await model.recordProjected(SongID(songbookAbbreviation: "MP", number: 1))
        #expect(model.state == .loading)
        #expect(model.shelves(ownTV: true).isEmpty)
    }
}
