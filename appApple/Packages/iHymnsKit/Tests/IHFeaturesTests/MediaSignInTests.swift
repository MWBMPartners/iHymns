// MediaSignInTests.swift
// IHFeaturesTests
//
// ELI5: The app's own file fetching says who is asking, and a refused file never replaces the copy
// already saved on the device (#2607).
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

@Suite("The app's media fetching (#2607)", .serialized)
struct MediaSignInTests {

    private actor MemoryStore: TokenStoring {
        func save(_ token: String) async throws {}
        func load() async throws -> String? { nil }
        func delete() async throws {}
    }

    private static func answer(_ request: URLRequest, _ status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    @MainActor
    private func makeViewModel() throws -> AppRootViewModel {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), bearerToken: "t",
                                  retryBaseDelaySeconds: 0.001)
        let folder = FileManager.default.temporaryDirectory.appendingPathComponent("MediaSignIn-\(UUID().uuidString)")
        return AppRootViewModel(
            sessionController: SessionController(tokenStore: MemoryStore(), apiClient: apiClient),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil, mediaCacheDirectory: folder),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient)
        )
    }

    private static func detailFixture() throws -> Data {
        guard var json = try JSONSerialization.jsonObject(with: ContractFixtures.songDetail()) as? [String: Any],
              var song = json["song"] as? [String: Any] else { throw URLError(.cannotParseResponse) }
        song["media"] = [[
            "id": 42, "kind": "audio", "fileName": "a.mp3", "mimeType": "audio/mpeg",
            "sizeBytes": 100, "annotation": "", "sortOrder": 0, "streamUrl": "/song-media/42",
        ]]
        json["song"] = song
        return try JSONSerialization.data(withJSONObject: json)
    }

    @Test("A revalidation the site refuses leaves the saved file as it was", arguments: [403, 404])
    func refusedRevalidationKeepsTheFile(status: Int) async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let asked = LockedCounter()
            MockURLProtocol.requestHandler = { request in
                if request.url?.path == "/song-media/42" {
                    _ = asked.increment()
                    return (Self.answer(request, status), Data("<html>no</html>".utf8))
                }
                return (Self.answer(request, 200), try Self.detailFixture())
            }
            defer { MockURLProtocol.requestHandler = nil }

            let viewModel = try await makeViewModel()
            let songId = try #require(SongID(rawValue: "MP-0031"))
            let asset = SongMediaAsset(
                id: 42, kind: SongMediaAsset.Kind.audio, fileName: "a.mp3", mimeType: "audio/mpeg",
                sizeBytes: 5, annotation: "", sortOrder: 0, streamUrl: "/song-media/42"
            )
            let saved = try await viewModel.offlineStore.cacheMedia(songId: songId, asset: asset, data: Data("saved".utf8))
            let old = Date().addingTimeInterval(-(MediaCacheRevalidationPolicy.defaultStaleAfter + 3_600))
            try await viewModel.offlineStore.markCachedMediaValidated(songId: songId, mediaAssetId: 42, at: old)

            await SongDetailViewModel(songId: songId, rootViewModel: viewModel).load()

            #expect(asked.current == 1)
            #expect(try Data(contentsOf: saved) == Data("saved".utf8))
        }
    }

    @Test("The app's fetcher carries the sign-in and throws on a refusal")
    func fetcherCarriesSignIn() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let signedIn = LockedCounter()
            MockURLProtocol.requestHandler = { request in
                if request.value(forHTTPHeaderField: "Authorization") == "Bearer t" { _ = signedIn.increment() }
                return (Self.answer(request, 403), Data())
            }
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel()
            let url = try #require(await viewModel.mediaURL(forStreamPath: "/song-media/42"))
            let fetch = await viewModel.mediaFetcher
            await #expect(throws: APIError.self) { _ = try await fetch(url) }
            #expect(signedIn.current == 1)
        }
    }
}
