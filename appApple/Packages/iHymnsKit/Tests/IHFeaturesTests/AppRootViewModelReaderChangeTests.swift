// AppRootViewModelReaderChangeTests.swift
// IHFeaturesTests
//
// ELI5: When the person changes, Home and Songbooks start again, and a download that was running for
// the earlier person stops without writing anything more (#2607, D-261, #2603).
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

@Suite("When the person changes, screens and downloads follow (#2607)", .serialized)
struct AppRootViewModelReaderChangeTests {

    private actor MemoryStore: TokenStoring {
        func save(_ token: String) async throws {}
        func load() async throws -> String? { nil }
        func delete() async throws {}
    }

    @MainActor
    private func makeViewModel(
        handler: @escaping @Sendable (URLRequest) throws -> (HTTPURLResponse, Data)
    ) throws -> AppRootViewModel {
        let apiClient = APIClient(
            environment: .dev, session: MockURLProtocol.makeSession(handler: handler), retryBaseDelaySeconds: 0.001
        )
        let folder = FileManager.default.temporaryDirectory.appendingPathComponent("ReaderChange-\(UUID().uuidString)")
        return AppRootViewModel(
            sessionController: SessionController(tokenStore: MemoryStore(), apiClient: apiClient),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil, mediaCacheDirectory: folder),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient)
        )
    }

    private static func ok(_ request: URLRequest, _ body: Data) -> (HTTPURLResponse, Data) {
        // swiftlint:disable:next force_unwrapping
        (HTTPURLResponse(url: request.url!, statusCode: 200, httpVersion: nil, headerFields: nil)!, body)
    }

    @Test("Home and Songbooks load once, and again only after the person changes")
    @MainActor
    func screensReload() async throws {
        let home = LockedCounter()
        let books = LockedCounter()
        let viewModel = try makeViewModel { request in
            let query = request.url?.query ?? ""
            if query.contains("action=song_of_the_day") { home.increment() }
            if query.contains("action=songbooks") { books.increment() }
            return Self.ok(request, Data("{}".utf8))
        }
        let homeScreen = HomeViewModel(rootViewModel: viewModel)
        let booksScreen = SongbooksViewModel(rootViewModel: viewModel)
        func show() async {
            await homeScreen.loadIfNeeded()
            await booksScreen.loadIfNeeded()
        }

        await show()
        await show()
        #expect(home.current == 1 && books.current == 1)

        viewModel.launch.readerChange += 1
        await show()
        #expect(home.current == 2 && books.current == 2)
    }

    @Test("A songbook download stops when the person signs out and writes nothing afterwards")
    @MainActor
    func downloadStops() async throws {
        let asked = LockedCounter()
        let release = DispatchSemaphore(value: 0)
        let viewModel = try makeViewModel { request in
            if asked.increment() == 1 { _ = release.wait(timeout: .now() + 5) }
            return Self.ok(request, try ContractFixtures.songDetail())
        }
        let songs = Array(try APIClient.decodeSongsIndex(from: ContractFixtures.songsIndex()).prefix(3))
        let download = SongbookBulkSaveViewModel(rootViewModel: viewModel)
        download.start(songs: songs, includeMedia: false)
        for _ in 0..<500 where asked.current == 0 { try await Task.sleep(for: .milliseconds(10)) }

        viewModel.syncMonitor.startNewSession()
        release.signal()
        for _ in 0..<500 where download.phase == .running { try await Task.sleep(for: .milliseconds(10)) }

        #expect(download.phase == .cancelled)
        #expect(asked.current == 1)
        #expect(try await viewModel.offlineStore.savedSongCount() == 0)
    }

    @Test("A file that arrives after sign-out is not kept")
    @MainActor
    func lateMediaNotKept() async throws {
        let viewModel = try makeViewModel { Self.ok($0, Data()) }
        var detail = try APIClient.decodeSongDetail(from: ContractFixtures.songDetail())
        detail = try Self.withAudio(detail)
        await viewModel.cacheAllMedia(for: detail) { _ in
            await MainActor.run { viewModel.syncMonitor.startNewSession() }
            return Data("abc".utf8)
        }
        #expect(await viewModel.cachedMedia(forSong: detail.songId).isEmpty)
    }

    private static func withAudio(_ plain: SongDetail) throws -> SongDetail {
        guard var json = try JSONSerialization.jsonObject(with: ContractFixtures.songDetail()) as? [String: Any],
              var song = json["song"] as? [String: Any] else { return plain }
        song["media"] = [[
            "id": 42, "kind": "audio", "fileName": "a.mp3", "mimeType": "audio/mpeg",
            "sizeBytes": 3, "annotation": "", "sortOrder": 0, "streamUrl": "/song-media/42",
        ]]
        json["song"] = song
        return try APIClient.decodeSongDetail(from: JSONSerialization.data(withJSONObject: json))
    }
}
