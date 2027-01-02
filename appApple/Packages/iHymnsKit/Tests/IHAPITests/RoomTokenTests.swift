// RoomTokenTests.swift
// IHAPITests
//
// ELI5: The room key (the Service Mode presence token) goes only with reads that are shown and not
// kept, and answers fetched with it are not left in the system's web cache (#2607, D-264).
import Foundation
import Testing
import IHAPITestSupport
import IHTestFixtures
@testable import IHAPI
@testable import IHModels

@Suite("The room key goes only on reads that are shown (#2607, D-264)", .serialized)
struct RoomTokenTests {

    private static let token = String(repeating: "r", count: 43)
    private static let cookie = "ihymns_sf_presence_token=\(token)"

    private static func id() throws -> SongID { try #require(SongID(rawValue: "MP-1008")) }

    private static func sent(_ endpoint: Endpoint) -> String? {
        APIClient.makeURLRequest(for: endpoint, in: .dev, bearerToken: "t", presenceToken: token)
            .value(forHTTPHeaderField: "Cookie")
    }

    @Test("The nine reads that show a service's songs carry it")
    func shownReadsCarryIt() throws {
        let id = try Self.id()
        let endpoints: [Endpoint] = [
            .songDetail(id: id), .search(query: "grace"), .searchByNumber(songbookAbbreviation: "MP", number: 1),
            .songLinks(id: id), .relatedSongs(id: id), .work(slug: "a"), .creditPerson(.slug("a")),
            .servicePoll(presenceToken: "p", since: 0), .liveFollowPoll(code: "ABC", since: 0, token: nil),
        ]
        for endpoint in endpoints { #expect(Self.sent(endpoint) == Self.cookie, "\(endpoint.action)") }
    }

    @Test("Reads that are kept on the device, and everything else, do not")
    func keptReadsDoNot() throws {
        let endpoints: [Endpoint] = [
            .songsIndex, .songOfTheDay(hemisphere: "north", country: "GB"), .songbooks, .favorites, .userSetlists,
            .sharedSetlist(shareId: "abcd1234"), .appStatus, .authMe, .liveFollowJoin(code: "ABC"),
            try .serviceJoin(code: "ABC", presenceDeviceId: "d", role: "congregant"), try .songRequest(title: "A hymn"),
        ]
        for endpoint in endpoints { #expect(Self.sent(endpoint) == nil, "\(endpoint.action)") }
        #expect(Endpoint(action: "anything").sendsRoomToken == false)
    }

    /// A pretend site that lets the session's own web cache keep answers (`MockURLProtocol` forbids it).
    private final class CachingSite: URLProtocol {
        override static func canInit(with request: URLRequest) -> Bool { true }
        override static func canonicalRequest(for request: URLRequest) -> URLRequest { request }
        override func startLoading() {
            // swiftlint:disable:next force_unwrapping
            let response = HTTPURLResponse(url: request.url!, statusCode: 200, httpVersion: "HTTP/1.1",
                                           headerFields: ["Cache-Control": "max-age=3600"])!
            client?.urlProtocol(self, didReceive: response, cacheStoragePolicy: .allowed)
            client?.urlProtocol(self, didLoad: (try? ContractFixtures.songDetail()) ?? Data())
            client?.urlProtocolDidFinishLoading(self)
        }
        override func stopLoading() {}
    }

    private static func cachingSession() -> URLSession {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [CachingSite.self]
        configuration.urlCache = URLCache(memoryCapacity: 4_000_000, diskCapacity: 0)
        return URLSession(configuration: configuration)
    }

    @Test("An answer fetched with the key is not left in the web cache")
    func roomAnswersAreNotCached() async throws {
        let session = Self.cachingSession()
        let cache = try #require(session.configuration.urlCache)
        let client = APIClient(environment: .dev, session: session)
        let id = try Self.id()
        let request = APIClient.makeURLRequest(
            for: .songDetail(id: id, include: APIClient.songDetailIncludeBlocks), in: .dev
        )

        await client.updateServicePresenceToken(Self.token)
        _ = try await client.songDetail(id: id)
        #expect(cache.cachedResponse(for: request) == nil)
        #expect(client.roomSession.configuration.urlCache == nil)

        // Without the key: as before.
        await client.updateServicePresenceToken(nil)
        _ = try await client.songDetail(id: id)
        var kept = false
        for _ in 0..<100 {
            if cache.cachedResponse(for: request) != nil { kept = true; break }
            try await Task.sleep(for: .milliseconds(10))
        }
        #expect(kept)
    }

    @Test("A song says whether it came from the room, also when the room changed while it loaded")
    func fromRoom() async throws {
        let fixture = try ContractFixtures.songDetail()
        let gate = Gate()
        let session = MockURLProtocol.makeSession { request in
            gate.wait()
            // swiftlint:disable:next force_unwrapping
            return (HTTPURLResponse(url: request.url!, statusCode: 200, httpVersion: nil, headerFields: nil)!, fixture)
        }
        let client = APIClient(environment: .dev, session: session)
        let id = try Self.id()

        gate.open()
        #expect(try await client.songDetailAnswer(id: id).fromRoom == false)
        #expect(await client.isInRoom == false)
        await client.updateServicePresenceToken(Self.token)
        #expect(await client.isInRoom)
        #expect(try await client.songDetailAnswer(id: id).fromRoom)

        for (before, after) in [(Self.token, nil), (nil, Self.token)] as [(String?, String?)] {
            await client.updateServicePresenceToken(before)
            gate.close()
            let read = Task { try await client.songDetailAnswer(id: id) }
            for _ in 0..<300 where !gate.isWaiting { try await Task.sleep(for: .milliseconds(10)) }
            await client.updateServicePresenceToken(after)
            gate.open()
            #expect(try await read.value.fromRoom)
        }
    }

    private final class Gate: @unchecked Sendable {
        private let lock = NSCondition()
        private var isOpen = false
        private var waiting = 0
        var isWaiting: Bool { lock.lock(); defer { lock.unlock() }; return waiting > 0 }
        func open() { lock.lock(); isOpen = true; lock.broadcast(); lock.unlock() }
        func close() { lock.lock(); isOpen = false; lock.unlock() }
        func wait() {
            lock.lock()
            defer { lock.unlock() }
            waiting += 1
            let limit = Date().addingTimeInterval(5)
            while !isOpen { if !lock.wait(until: limit) { break } }
            waiting -= 1
        }
    }
}
