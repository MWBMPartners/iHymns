// AppRootViewModelLaunchScopeTests.swift
// IHFeaturesTests
//
// ELI5: At launch the app first asks the site how things are, before it has signed anyone back in, so
// the "what may this reader see" part of that answer is about a signed-out person. These tests prove it
// is not acted on until the app knows who is signed in (#2602, D-257): a signed-in licensed reader keeps
// their saved songs, and a signed-out one is still treated as before.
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

@Suite("AppRootViewModel launch content scope (#2602)", .serialized)
struct AppRootViewModelLaunchScopeTests {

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
        func load() async throws -> String? { "older-shared-token" }
    }

    private struct FixedIdentity: DeviceIdentityProviding {
        func installId() async throws -> String { "install-1234-abcd" }
    }

    private static func response(status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    private static func action(of request: URLRequest) -> String {
        (request.url?.query ?? "").split(separator: "&").first { $0.hasPrefix("action=") }.map { String($0.dropFirst("action=".count)) } ?? ""
    }

    /// The signed-out answer is "public-domain"; the signed-in one is whatever `signedInStatus` says.
    private static func serve(authMe: Int = 200, signedInStatus: Int = 200, offline: Bool = false) {
        MockURLProtocol.requestHandler = { request in
            if offline { throw URLError(.notConnectedToInternet) }
            let signedIn = request.value(forHTTPHeaderField: "Authorization") != nil
            switch Self.action(of: request) {
            case "app_status":
                if !signedIn { return (Self.response(status: 200), Data(#"{"contentScope":"public-domain"}"#.utf8)) }
                return (Self.response(status: signedInStatus), Data(#"{"contentScope":"licensed"}"#.utf8))
            case "auth_me":
                return (Self.response(status: authMe), Data(#"{"user":{"id":7,"username":"jane","display_name":"Jane","role":"user"}}"#.utf8))
            default:
                return (Self.response(status: 503), Data())
            }
        }
    }

    /// Runs one launch with a saved song on the device and a licensed reader remembered from last time.
    @MainActor
    private func launch(
        tokenStore: any TokenStoring,
        support: DeviceSignInSupport? = nil
    ) async throws -> (viewModel: AppRootViewModel, savedSongs: Int, remembered: ContentScope?) {
        let suite = "test.launchscope.\(UUID().uuidString)"
        let defaults = UserDefaults(suiteName: suite) ?? .standard
        defer { defaults.removePersistentDomain(forName: suite) }
        let memory = ContentScopeMemory(defaults: defaults)
        memory.save(.licensed)

        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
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

        return (viewModel, try await viewModel.offlineStore.savedSongCount(), memory.load())
    }

    private func locked(_ body: @Sendable () async throws -> Void) async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            try await body()
        }
    }

    @Test("A saved sign-in keeps its saved songs: the signed-out answer is not acted on")
    func savedSignInKeepsSongs() async throws {
        try await locked {
            Self.serve()
            let result = try await launch(tokenStore: MemoryStore("own-device-token"))
            #expect(result.savedSongs == 1)
            #expect(result.remembered == .licensed)
            #expect(await result.viewModel.appStatus?.contentScope == .licensed)
        }
    }

    @Test("A saved sign-in whose status read fails changes nothing")
    func savedSignInStatusReadFails() async throws {
        try await locked {
            Self.serve(signedInStatus: 503)
            let result = try await launch(tokenStore: MemoryStore("own-device-token"))
            #expect(result.savedSongs == 1)
            #expect(result.remembered == .licensed)
            // With its own sign-in there is one status read, so a failed one leaves no status (#2607).
            #expect(await result.viewModel.appStatus == nil)
        }
    }

    @Test("The older shared sign-in keeps its saved songs too")
    func sharedSignInKeepsSongs() async throws {
        try await locked {
            Self.serve()
            let support = DeviceSignInSupport(
                enrolKeyStore: MemoryStore(), legacyReader: SharedToken(),
                deviceIdentity: FixedIdentity(), signInState: DeviceSignInState(store: MemoryStore())
            )
            let result = try await launch(tokenStore: MemoryStore(), support: support)
            #expect(await result.viewModel.sessionState.isSignedIn)
            #expect(result.savedSongs == 1)
            #expect(result.remembered == .licensed)
        }
    }

    @Test("With no saved sign-in the launch answer still applies")
    func noSignInAppliesTheAnswer() async throws {
        try await locked {
            Self.serve()
            let result = try await launch(tokenStore: MemoryStore())
            #expect(result.savedSongs == 0)
            #expect(result.remembered == .publicDomain)
        }
    }

    @Test("A saved sign-in that is rejected is signed out, so the launch answer applies")
    func rejectedSignInAppliesTheAnswer() async throws {
        try await locked {
            Self.serve(authMe: 401)
            let result = try await launch(tokenStore: MemoryStore("dead-token"))
            #expect(await result.viewModel.sessionState == .signedOut)
            #expect(result.savedSongs == 0)
            #expect(result.remembered == .publicDomain)
        }
    }

    @Test("An offline start changes nothing")
    func offlineStartChangesNothing() async throws {
        try await locked {
            Self.serve(offline: true)
            let result = try await launch(tokenStore: MemoryStore("own-device-token"))
            #expect(result.savedSongs == 1)
            #expect(result.remembered == .licensed)
        }
    }

    @Test("A saved sign-in that cannot be read is not taken for signed out")
    func unreadableSignInChangesNothing() async throws {
        try await locked {
            Self.serve()
            let result = try await launch(tokenStore: UnreadableStore())
            #expect(result.savedSongs == 1)
            #expect(result.remembered == .licensed)
        }
    }
}
