// AppRootViewModelRoomAndUnknownTests.swift
// IHFeaturesTests
//
// ELI5: Following a licensed church's live service says nothing about the person, and a sign-in the
// device could not read or check is "not known", not "signed out" (#2607, D-261).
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

@Suite("A room is not the person, and unread is not signed out (#2607)", .serialized)
struct AppRootViewModelRoomAndUnknownTests {

    private actor MemoryStore: TokenStoring {
        private var value: String?
        init(_ value: String? = nil) { self.value = value }
        func save(_ token: String) async throws { value = token }
        func load() async throws -> String? { value }
        func delete() async throws { value = nil }
    }

    private struct UnreadableStore: TokenStoring {
        struct Unreadable: Error {}
        func save(_ token: String) async throws {}
        func load() async throws -> String? { throw Unreadable() }
        func delete() async throws {}
    }

    private struct SharedToken: LegacyTokenReading {
        var unreadable = false
        func load() async throws -> String? {
            if unreadable { throw UnreadableStore.Unreadable() }
            return nil
        }
    }

    private struct FixedIdentity: DeviceIdentityProviding {
        func installId() async throws -> String { "install-1234-abcd" }
    }

    private static let roomToken = String(repeating: "r", count: 43)

    /// The pretend site. A request with the room's cookie is answered for the licensed room.
    private final class Site: @unchecked Sendable {
        private let lock = NSLock()
        private var _word = "public-domain"
        private var _headerForPerson: String?
        private var _redeem = 401
        private var _statusFailures = 0
        private var _statusCookies: [String?] = []

        private func read<T>(_ value: () -> T) -> T { lock.lock(); defer { lock.unlock() }; return value() }
        var word: String { get { read { _word } } set { read { _word = newValue } } }
        var headerForPerson: String? { get { read { _headerForPerson } } set { read { _headerForPerson = newValue } } }
        /// The status of a key redeem; 0 = the request times out.
        var redeem: Int { get { read { _redeem } } set { read { _redeem = newValue } } }
        var statusFailures: Int { get { read { _statusFailures } } set { read { _statusFailures = newValue } } }
        var statusCookies: [String?] { read { _statusCookies } }

        func answer(_ request: URLRequest) throws -> (HTTPURLResponse, Data) {
            let action = (request.url?.query ?? "").split(separator: "&").first { $0.hasPrefix("action=") }
                .map { String($0.dropFirst("action=".count)) } ?? ""
            let cookie = request.value(forHTTPHeaderField: "Cookie")
            let scope = cookie != nil ? "licensed" : headerForPerson
            // swiftlint:disable:next force_unwrapping
            let url = request.url!
            func reply(_ code: Int, _ body: String) -> (HTTPURLResponse, Data) {
                let headers = scope.map { ["X-iHymns-Content-Scope": $0] }
                // swiftlint:disable:next force_unwrapping
                return (HTTPURLResponse(url: url, statusCode: code, httpVersion: nil, headerFields: headers)!, Data(body.utf8))
            }
            switch action {
            case "app_status":
                let fail = read { () -> Bool in
                    _statusCookies.append(cookie)
                    if _statusFailures > 0 { _statusFailures -= 1; return true }
                    return false
                }
                if fail { return reply(503, "") }
                return reply(200, #"{"contentScope":"\#(cookie != nil ? "licensed" : word)","deviceSignin":true}"#)
            case "auth_me": return reply(200, #"{"user":{"id":7,"username":"jane","display_name":"Jane","role":"user"}}"#)
            case "auth_logout": return reply(200, "{}")
            case "auth_enrol_key_redeem":
                if redeem == 0 { throw URLError(.timedOut) }
                return reply(redeem, "")
            case "search": return reply(200, "{}")
            case "songbooks": return reply(200, #"{"songbooks":[]}"#)
            case "songs_index": return reply(200, #"{"songs":[]}"#)
            default: return reply(503, "")
            }
        }
    }

    private struct Launched {
        let viewModel: AppRootViewModel
        let memory: ContentScopeMemory
        let apiClient: APIClient
        func saved() async throws -> Int { try await viewModel.offlineStore.savedSongCount() }
    }

    @MainActor
    private func launch(
        _ site: Site, remembered: ContentScope, tokenStore: any TokenStoring = MemoryStore(),
        support: DeviceSignInSupport? = nil
    ) async throws -> Launched {
        let memory = ContentScopeMemory(defaults: UserDefaults(suiteName: "test.room.\(UUID().uuidString)") ?? .standard)
        memory.save(remembered)
        let apiClient = APIClient(
            environment: .dev, session: MockURLProtocol.makeSession { try site.answer($0) }, retryBaseDelaySeconds: 0.001
        )
        let viewModel = AppRootViewModel(
            sessionController: SessionController(tokenStore: tokenStore, apiClient: apiClient, deviceSignIn: support),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient)
        )
        viewModel.contentScopeMemory = memory
        viewModel.contentScopeCenter = NotificationCenter()
        try await viewModel.offlineStore.saveSongForOffline(APIClient.decodeSongDetail(from: ContractFixtures.songDetail()))
        await viewModel.restoreSessionIfNeeded()
        await viewModel.settleCatalogueWork()
        return Launched(viewModel: viewModel, memory: memory, apiClient: apiClient)
    }

    @Test("Following a licensed church's service: saved songs stay, on the front and at sign-out")
    @MainActor
    func followingAService() async throws {
        let site = Site()
        let app = try await launch(site, remembered: .publicDomain, tokenStore: MemoryStore("own"))
        await app.apiClient.updateServicePresenceToken(Self.roomToken)
        _ = try await app.apiClient.performIdempotentGET(.search(query: "a"))

        // Back to the front.
        await app.viewModel.pollSavingStatus()
        await app.viewModel.settleCatalogueWork()
        #expect(site.statusCookies.allSatisfy { $0 == nil })
        #expect(app.memory.load() == .publicDomain)
        #expect(try await app.saved() == 1)

        _ = try await app.apiClient.performIdempotentGET(.search(query: "a"))
        try await app.viewModel.sessionController.signOut()
        await app.viewModel.clearContentScopeAtSignOut()
        await app.viewModel.settleCatalogueWork()
        #expect(try await app.saved() == 1)
    }

    @Test("A `licensed` heard before the site said public-domain is forgotten")
    @MainActor
    func publicDomainForgetsHeard() async throws {
        let site = Site()
        let app = try await launch(site, remembered: .publicDomain, tokenStore: MemoryStore("own"))
        site.headerForPerson = "licensed"
        _ = try await app.apiClient.performIdempotentGET(.songbooks)
        site.headerForPerson = nil
        await app.viewModel.pollSavingStatus()

        try await app.viewModel.sessionController.signOut()
        await app.viewModel.clearContentScopeAtSignOut()
        await app.viewModel.settleCatalogueWork()
        #expect(try await app.saved() == 1)
    }

    private func support(key: any TokenStoring, sharedUnreadable: Bool = false) -> DeviceSignInSupport {
        DeviceSignInSupport(
            enrolKeyStore: key, legacyReader: SharedToken(unreadable: sharedUnreadable),
            deviceIdentity: FixedIdentity(), signInState: DeviceSignInState(store: MemoryStore())
        )
    }

    private static let key = "ihek1_" + String(repeating: "a", count: 64)

    @MainActor
    private func expectNothingCleared(_ site: Site, _ support: DeviceSignInSupport, _ label: String) async throws {
        let app = try await launch(site, remembered: .licensed, support: support)
        #expect(try await app.saved() == 1, "\(label)")
        #expect(app.memory.load() == .licensed, "\(label)")
        #expect(!app.viewModel.sessionState.isSignedIn, "\(label)")
    }

    @Test("A sign-in that cannot be read from the Keychain clears nothing")
    @MainActor
    func unreadable() async throws {
        try await expectNothingCleared(Site(), support(key: MemoryStore(), sharedUnreadable: true), "shared sign-in")
        try await expectNothingCleared(Site(), support(key: UnreadableStore()), "key")
    }

    @Test("An automatic key that could not be checked just now clears nothing")
    @MainActor
    func passingKeyFailure() async throws {
        for status in [503, 429, 0] {
            let site = Site()
            site.redeem = status
            try await expectNothingCleared(site, support(key: MemoryStore(Self.key)), "redeem \(status)")
        }
        let site = Site()
        site.statusFailures = 3
        try await expectNothingCleared(site, support(key: MemoryStore(Self.key)), "switch not read")
    }

    @Test("A key the site refuses for good is a sign-out: the word is acted on")
    @MainActor
    func refusedKey() async throws {
        let app = try await launch(Site(), remembered: .licensed, support: support(key: MemoryStore(Self.key)))
        #expect(try await app.saved() == 0)
        #expect(app.memory.load() == .publicDomain)
    }
}
