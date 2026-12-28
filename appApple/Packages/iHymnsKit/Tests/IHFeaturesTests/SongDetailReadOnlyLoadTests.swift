// SongDetailReadOnlyLoadTests.swift
// IHFeaturesTests
//
// ELI5: The "other language" page beside the words loads a song nobody opened. Checks that loading it
// records nothing: no "recently viewed" entry, no server song view, and no extra network calls.
//
// DETAILED (#2283, phase-2 review finding): the companion used `loadIfNeeded()`, which marks the song as
// viewed. `loadForReadingOnly()` fetches the one record and stops.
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

@Suite("Song detail read-only load (#2283)", .serialized)
struct SongDetailReadOnlyLoadTests {

    private actor MemoryStore: TokenStoring {
        private var value: String?
        func save(_ token: String) async throws { value = token }
        func load() async throws -> String? { value }
        func delete() async throws { value = nil }
    }

    private static func response(status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    @MainActor
    private func makeViewModel() throws -> AppRootViewModel {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
        return AppRootViewModel(
            sessionController: SessionController(tokenStore: MemoryStore(), apiClient: apiClient),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient)
        )
    }

    @Test("loadForReadingOnly fetches the song and records no view, no history and no other call")
    func readOnlyRecordsNothing() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let fixture = try ContractFixtures.songDetail()
            let actions = LockedStrings()
            MockURLProtocol.requestHandler = { request in
                let query = request.url?.query ?? ""
                actions.append(query.split(separator: "&").first { $0.hasPrefix("action=") }.map(String.init) ?? "?")
                return (Self.response(status: 200), fixture)
            }
            defer { MockURLProtocol.requestHandler = nil }

            let root = try await makeViewModel()
            let before = await root.recentlyViewedSongs.count
            let songId = try #require(SongID(rawValue: "MP-0031"))
            let model = await SongDetailViewModel(songId: songId, rootViewModel: root)

            await model.loadForReadingOnly()
            // Let any background work a (wrong) implementation would start run.
            for _ in 0..<50 { await Task.yield() }
            try await Task.sleep(nanoseconds: 150_000_000)

            guard case .loaded(let detail) = await model.loadState else {
                Issue.record("Expected .loaded, got \(await model.loadState)")
                return
            }
            #expect(detail.title == "Amazing grace")
            #expect(await root.recentlyViewedSongs.count == before)
            #expect(actions.all == ["action=song_detail"])
        }
    }
}

/// A tiny thread-safe list of strings for a network-handler closure.
private final class LockedStrings: @unchecked Sendable {
    private let lock = NSLock()
    private var items: [String] = []
    func append(_ value: String) { lock.lock(); items.append(value); lock.unlock() }
    var all: [String] { lock.lock(); defer { lock.unlock() }; return items }
}
