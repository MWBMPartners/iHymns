// AppRootViewModelScopeCasesTests.swift
// IHFeaturesTests
//
// ELI5: What the device keeps and shows when the person changes: signing in, signing out, and the
// site not answering (#2607, D-261, plan section 4).
import Foundation
import Testing
import IHAPITestSupport
import IHTestFixtures
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Who may see what, when the person changes (#2607)", .serialized)
struct AppRootViewModelScopeCasesTests {

    private actor MemoryStore: TokenStoring {
        private var value: String?
        func save(_ token: String) async throws { value = token }
        func load() async throws -> String? { value }
        func delete() async throws { value = nil }
    }

    /// The pretend site. `status` answers `app_status` for a sign-in (nil = it fails).
    private final class Site: @unchecked Sendable {
        private let lock = NSLock()
        private var _status: @Sendable (String?) -> String? = { _ in "public-domain" }
        private var _header: String?
        private var _silent = false
        private var _holdSignedOutStatus = false
        let release = DispatchSemaphore(value: 0)
        private var _signedOutStatusReads = 0

        private func read<T>(_ value: () -> T) -> T { lock.lock(); defer { lock.unlock() }; return value() }
        var status: @Sendable (String?) -> String? { get { read { _status } } set { read { _status = newValue } } }
        var header: String? { get { read { _header } } set { read { _header = newValue } } }
        var silent: Bool { get { read { _silent } } set { read { _silent = newValue } } }
        var holdSignedOutStatus: Bool { get { read { _holdSignedOutStatus } } set { read { _holdSignedOutStatus = newValue } } }
        var signedOutStatusReads: Int { read { _signedOutStatusReads } }

        func answer(_ request: URLRequest) throws -> (HTTPURLResponse, Data) {
            let action = (request.url?.query ?? "").split(separator: "&").first { $0.hasPrefix("action=") }
                .map { String($0.dropFirst("action=".count)) } ?? ""
            let bearer = request.value(forHTTPHeaderField: "Authorization")
            // swiftlint:disable:next force_unwrapping
            let url = request.url!
            func reply(_ code: Int, _ body: Data) -> (HTTPURLResponse, Data) {
                let headers = header.map { ["X-iHymns-Content-Scope": $0] }
                // swiftlint:disable:next force_unwrapping
                return (HTTPURLResponse(url: url, statusCode: code, httpVersion: nil, headerFields: headers)!, body)
            }
            switch action {
            case "app_status":
                if silent { _ = release.wait(timeout: .now() + 10); throw URLError(.timedOut) }
                let scope = status(bearer)
                if bearer == nil {
                    let held = read { () -> Bool in _signedOutStatusReads += 1; return _holdSignedOutStatus }
                    if held { _ = release.wait(timeout: .now() + 5) }
                }
                guard let scope else { return reply(503, Data()) }
                return reply(200, Data(#"{"contentScope":"\#(scope)"}"#.utf8))
            case "auth_me":
                return reply(200, Data(#"{"user":{"id":7,"username":"jane","display_name":"Jane","role":"user"}}"#.utf8))
            case "auth_logout":
                return reply(200, Data("{}".utf8))
            case "songs_index":
                return reply(200, bearer == nil ? Data(#"{"songs":[]}"#.utf8) : try ContractFixtures.songsIndex())
            default:
                return reply(503, Data())
            }
        }
    }

    @MainActor
    private func launched(_ site: Site, remembered: ContentScope?) async throws -> (AppRootViewModel, ContentScopeMemory) {
        let memory = ContentScopeMemory(defaults: UserDefaults(suiteName: "test.scopecases.\(UUID().uuidString)") ?? .standard)
        if let remembered { memory.save(remembered) }
        let apiClient = APIClient(
            environment: .dev, session: MockURLProtocol.makeSession { try site.answer($0) }, retryBaseDelaySeconds: 0.001
        )
        let viewModel = AppRootViewModel(
            sessionController: SessionController(tokenStore: MemoryStore(), apiClient: apiClient),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient)
        )
        viewModel.contentScopeMemory = memory
        viewModel.contentScopeCenter = NotificationCenter()
        await viewModel.restoreSessionIfNeeded()
        await viewModel.settleCatalogueWork()
        return (viewModel, memory)
    }

    @MainActor
    private func signIn(_ viewModel: AppRootViewModel) async throws {
        try await viewModel.sessionController.signIn(token: "t")
        await viewModel.syncAfterSignIn()
        await viewModel.settleCatalogueWork()
    }

    @MainActor
    private func signOut(_ viewModel: AppRootViewModel) async throws {
        try await viewModel.sessionController.signOut()
        await viewModel.clearContentScopeAtSignOut()
        await viewModel.settleCatalogueWork()
    }

    private func saveASong(_ viewModel: AppRootViewModel) async throws {
        try await viewModel.offlineStore.saveSongForOffline(APIClient.decodeSongDetail(from: ContractFixtures.songDetail()))
    }

    @Test("A list loaded signed out is fetched again at sign-in, even when the status read fails")
    @MainActor
    func fullListAfterSignIn() async throws {
        let site = Site()
        site.status = { $0 == nil ? "public-domain" : nil }
        let (viewModel, _) = try await launched(site, remembered: nil)
        await viewModel.loadCatalogue()
        #expect(viewModel.loadedCatalogue.isEmpty)
        let before = viewModel.readerChange

        try await signIn(viewModel)

        #expect(!viewModel.loadedCatalogue.isEmpty)
        #expect(viewModel.readerChange == before + 1)
    }

    @Test("A signed-out status answer that arrives after a sign-in is ignored")
    @MainActor
    func lateAnswerIgnored() async throws {
        let site = Site()
        site.status = { _ in nil }
        let (viewModel, memory) = try await launched(site, remembered: .licensed)
        site.status = { $0 == nil ? "public-domain" : "licensed" }
        site.holdSignedOutStatus = true
        let reads = site.signedOutStatusReads
        let late = Task { await viewModel.loadAppStatus() }
        for _ in 0..<300 where site.signedOutStatusReads == reads { try await Task.sleep(for: .milliseconds(10)) }
        try await viewModel.sessionController.signIn(token: "t")
        site.release.signal()
        _ = await late.value
        #expect(viewModel.appStatus == nil)
        #expect(memory.load() == .licensed)
    }

    @Test("Sign-out finishes within the limit when the site does not answer")
    @MainActor
    func signOutDoesNotWaitForever() async throws {
        let site = Site()
        site.status = { _ in "licensed" }
        let (viewModel, _) = try await launched(site, remembered: .licensed)
        try await signIn(viewModel)
        site.silent = true
        viewModel.launch.quickStatusLimit = .milliseconds(200)
        let started = ContinuousClock.now
        try await signOut(viewModel)
        #expect(ContinuousClock.now - started < .seconds(5))
        site.release.signal()
    }

    @Test("A licence heard only on an answer header empties the device at sign-out")
    @MainActor
    func heardLicensedOnHeader() async throws {
        let site = Site()
        site.status = { _ in nil }
        let (viewModel, _) = try await launched(site, remembered: .publicDomain)
        site.header = "licensed"
        try await signIn(viewModel)
        try await saveASong(viewModel)
        try await signOut(viewModel)
        #expect(try await viewModel.offlineStore.savedSongCount() == 0)
    }

    @Test("A public-domain answer header empties nothing")
    @MainActor
    func publicDomainHeaderKeeps() async throws {
        let site = Site()
        site.status = { _ in nil }
        let (viewModel, _) = try await launched(site, remembered: .publicDomain)
        site.header = "public-domain"
        try await signIn(viewModel)
        try await saveASong(viewModel)
        try await signOut(viewModel)
        #expect(try await viewModel.offlineStore.savedSongCount() == 1)
    }

    @Test("The five-minute status read acts on the word")
    @MainActor
    func pollActsOnTheWord() async throws {
        let site = Site()
        site.status = { _ in "licensed" }
        let (viewModel, memory) = try await launched(site, remembered: nil)
        try await signIn(viewModel)
        try await saveASong(viewModel)
        site.status = { _ in "public-domain" }
        await viewModel.pollSavingStatus()
        #expect(memory.load() == .publicDomain)
        #expect(try await viewModel.offlineStore.savedSongCount() == 0)
    }
}
