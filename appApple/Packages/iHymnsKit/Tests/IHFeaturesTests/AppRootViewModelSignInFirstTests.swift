// AppRootViewModelSignInFirstTests.swift
// IHFeaturesTests
//
// ELI5: At launch the app first finds the sign-in saved on the device, and only then asks the site
// for songs, so a signed-in person gets their full list straight away (#2607, D-261).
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

@Suite("Find the sign-in first, then ask (#2607)", .serialized)
struct AppRootViewModelSignInFirstTests {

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

    /// What was asked, in order, with the sign-in each request carried.
    private final class Asked: @unchecked Sendable {
        private let lock = NSLock()
        private var values: [(action: String, bearer: String?)] = []
        /// Signalled by every `songs_index`, so another answer can be held until it arrives.
        let songsArrived = DispatchSemaphore(value: 0)
        private var heldTooLong = false
        func add(_ action: String, _ bearer: String?) { lock.lock(); values.append((action, bearer)); lock.unlock() }
        func holdUntilSongs() {
            if songsArrived.wait(timeout: .now() + 5) == .timedOut { lock.lock(); heldTooLong = true; lock.unlock() }
        }
        var songsWaited: Bool { lock.lock(); defer { lock.unlock() }; return heldTooLong }
        func bearers(_ action: String) -> [String?] {
            lock.lock(); defer { lock.unlock() }
            return values.filter { $0.action == action }.map(\.bearer)
        }
    }

    private struct Site {
        var offline = false
        var slow: String?
        var deviceSignin = false
    }

    private static let songs = Data(#"{"songs":[]}"#.utf8)

    private static func answer(_ site: Site, _ asked: Asked) -> @Sendable (URLRequest) throws -> (HTTPURLResponse, Data) {
        { request in
            let action = (request.url?.query ?? "").split(separator: "&").first { $0.hasPrefix("action=") }
                .map { String($0.dropFirst("action=".count)) } ?? ""
            let bearer = request.value(forHTTPHeaderField: "Authorization").map { String($0.dropFirst("Bearer ".count)) }
            asked.add(action, bearer)
            if site.offline { throw URLError(.notConnectedToInternet) }
            if action == "songs_index" { asked.songsArrived.signal() }
            // Only the first such request is held: that is the one the launch itself makes.
            if action == site.slow, asked.bearers(action).count == 1 { asked.holdUntilSongs() }
            // swiftlint:disable:next force_unwrapping
            let url = request.url!
            func reply(_ status: Int, _ body: String) -> (HTTPURLResponse, Data) {
                // swiftlint:disable:next force_unwrapping
                (HTTPURLResponse(url: url, statusCode: status, httpVersion: nil, headerFields: nil)!, Data(body.utf8))
            }
            let user = #"{"id":7,"username":"jane","display_name":"Jane","role":"user"}"#
            switch action {
            case "app_status":
                let scope = bearer == nil ? "public-domain" : "licensed"
                return reply(200, #"{"contentScope":"\#(scope)","deviceSignin":\#(site.deviceSignin)}"#)
            case "auth_me": return reply(200, #"{"user":\#(user)}"#)
            case "auth_device_enrol":
                return reply(200, #"{"token":"new-token","user":\#(user),"device":{"id":"abc"},"expiresAt":"2027-12-24 09:00:00"}"#)
            case "songs_index": return (reply(200, "").0, songs)
            default: return reply(503, "")
            }
        }
    }

    private struct Launched {
        let viewModel: AppRootViewModel
        let asked: Asked
        let savedSongs: Int
        let remembered: ContentScope?
    }

    /// One launch the way the app does it: the client holds song reads, and a screen asks for the list
    /// before the sign-in lookup has begun.
    @MainActor
    private func launch(
        _ site: Site = Site(), tokenStore: any TokenStoring, support: DeviceSignInSupport? = nil
    ) async throws -> Launched {
        let asked = Asked()
        let suite = "test.signinfirst.\(UUID().uuidString)"
        let defaults = UserDefaults(suiteName: suite) ?? .standard
        defer { defaults.removePersistentDomain(forName: suite) }
        let memory = ContentScopeMemory(defaults: defaults)
        memory.save(.licensed)
        let apiClient = APIClient(
            environment: .dev, session: MockURLProtocol.makeSession(handler: Self.answer(site, asked)),
            retryBaseDelaySeconds: 0.001, holdsSongsUntilSignInIsKnown: true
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

        let screen = Task { await viewModel.loadCatalogueIfNeeded() }
        try await Task.sleep(for: .milliseconds(50))
        #expect(asked.bearers("songs_index").isEmpty)
        async let first: Void = viewModel.restoreSessionIfNeeded()
        async let second: Void = viewModel.restoreSessionIfNeeded()
        _ = await (first, second)
        await screen.value
        await viewModel.settleCatalogueWork()
        return Launched(
            viewModel: viewModel, asked: asked,
            savedSongs: try await viewModel.offlineStore.savedSongCount(), remembered: memory.load()
        )
    }

    private func sharedSupport() -> DeviceSignInSupport {
        DeviceSignInSupport(
            enrolKeyStore: MemoryStore(), legacyReader: SharedToken(),
            deviceIdentity: FixedIdentity(), signInState: DeviceSignInState(store: MemoryStore())
        )
    }

    @Test("A saved sign-in: every status read and the one song list carry it")
    func ownSignIn() async throws {
        let result = try await launch(tokenStore: MemoryStore("own"))
        #expect(result.asked.bearers("app_status") == ["own"])
        #expect(result.asked.bearers("songs_index") == ["own"])
        #expect(result.savedSongs == 1 && result.remembered == .licensed)
    }

    @Test("Songs do not wait for a slow account check")
    func slowAccountCheck() async throws {
        let result = try await launch(Site(slow: "auth_me"), tokenStore: MemoryStore("own"))
        #expect(!result.asked.songsWaited)
        #expect(result.asked.bearers("songs_index") == ["own"])
    }

    @Test("The older shared sign-in: songs wait, then carry the new one")
    func sharedSignIn() async throws {
        let result = try await launch(Site(deviceSignin: true), tokenStore: MemoryStore(), support: sharedSupport())
        #expect(result.asked.bearers("songs_index") == ["new-token"])
        #expect(result.asked.bearers("app_status") == [nil, "new-token"])
        #expect(result.savedSongs == 1 && result.remembered == .licensed)
    }

    @Test("Nothing saved: one status read, and songs do not wait for it")
    func nothingSaved() async throws {
        let result = try await launch(Site(slow: "app_status"), tokenStore: MemoryStore())
        #expect(!result.asked.songsWaited)
        #expect(result.asked.bearers("app_status") == [nil])
        #expect(result.asked.bearers("songs_index").allSatisfy { $0 == nil })
        #expect(result.savedSongs == 0 && result.remembered == .publicDomain)
    }

    @Test("A saved sign-in that cannot be read: songs load signed out and nothing is emptied")
    func unreadable() async throws {
        let result = try await launch(tokenStore: UnreadableStore())
        #expect(result.asked.bearers("songs_index") == [nil])
        #expect(result.savedSongs == 1 && result.remembered == .licensed)
    }

    @Test("A saved song opens offline")
    @MainActor
    func offlineSavedSong() async throws {
        let result = try await launch(Site(offline: true), tokenStore: MemoryStore("own"))
        let songId = try APIClient.decodeSongDetail(from: ContractFixtures.songDetail()).songId
        let song = SongDetailViewModel(songId: songId, rootViewModel: result.viewModel)
        await song.load()
        guard case .loaded = song.loadState else {
            Issue.record("the saved song did not open")
            return
        }
    }
}
