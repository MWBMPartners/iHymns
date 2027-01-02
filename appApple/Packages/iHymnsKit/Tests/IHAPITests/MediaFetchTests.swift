// MediaFetchTests.swift
// IHAPITests
//
// ELI5: A song's files say who is asking too, but only to our own site, and a refusal is an error
// rather than something to save (#2607, D-261).
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI

@Suite("Media says who is asking (#2607)", .serialized)
struct MediaFetchTests {

    private static func answer(_ request: URLRequest, _ status: Int, _ headers: [String: String] = [:]) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil, headerFields: headers)!
    }

    private static let ours = URL(string: "https://dev.ihymns.app/song-media/42")!

    private func client(token: String? = "t") -> APIClient {
        APIClient(environment: .dev, session: MockURLProtocol.makeSession(), bearerToken: token)
    }

    private func served(_ status: Int, _ headers: [String: String] = [:], body: String = "abc",
                        _ run: @Sendable (SeenRequests) async throws -> Void) async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let seen = SeenRequests()
            MockURLProtocol.requestHandler = { request in
                seen.add(request)
                return (Self.answer(request, status, headers), Data(body.utf8))
            }
            defer { MockURLProtocol.requestHandler = nil }
            try await run(seen)
        }
    }

    @Test("The site's own host gets the sign-in; another host does not; no cookies either way")
    func onlyOurHost() async throws {
        try await served(200, ["ETag": "\"e\""]) { seen in
            let first = try await client().fetchMedia(Self.ours)
            #expect(first == .fetched(data: Data("abc".utf8), etag: "\"e\"", lastModified: nil))
            _ = try await client().fetchMedia(try #require(URL(string: "https://elsewhere.example/song-media/42")))
            _ = try await client(token: nil).fetchMedia(Self.ours)
            #expect(seen.all.map { $0.value(forHTTPHeaderField: "Authorization") } == ["Bearer t", nil, nil])
            #expect(seen.all.allSatisfy { $0.httpShouldHandleCookies == false })
        }
    }

    @Test("A refused or missing file throws", arguments: [401, 403, 404, 500])
    func refusedThrows(status: Int) async throws {
        try await served(status) { _ in
            await #expect(throws: APIError.server(status: status, message: nil)) {
                _ = try await client().fetchMedia(Self.ours)
            }
        }
    }

    @Test("304 is not modified, and the old tag is sent")
    func notModified() async throws {
        try await served(304, body: "") { seen in
            let result = try await client().fetchMedia(Self.ours, ifNoneMatch: "\"old\"")
            #expect(result == .notModified)
            #expect(seen.all.first?.value(forHTTPHeaderField: "If-None-Match") == "\"old\"")
        }
    }

    @Test("A file saved on the device is read without a request")
    func savedFile() async throws {
        let file = FileManager.default.temporaryDirectory.appendingPathComponent("media-\(UUID().uuidString)")
        try Data("saved".utf8).write(to: file)
        defer { try? FileManager.default.removeItem(at: file) }
        try await served(500) { seen in
            let result = try await client().fetchMedia(file)
            #expect(result == .fetched(data: Data("saved".utf8), etag: nil, lastModified: nil))
            #expect(seen.all.isEmpty)
        }
    }

    @Test("A sign-in that changed while a file was on its way throws")
    func signInChanged() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let seen = SeenRequests()
            let release = DispatchSemaphore(value: 0)
            MockURLProtocol.requestHandler = { request in
                seen.add(request)
                _ = release.wait(timeout: .now() + 5)
                return (Self.answer(request, 200), Data("abc".utf8))
            }
            defer { MockURLProtocol.requestHandler = nil }
            let client = client(token: "first")
            let read = Task { try await client.fetchMedia(Self.ours) }
            for _ in 0..<300 where seen.all.isEmpty { try await Task.sleep(for: .milliseconds(10)) }
            await client.updateBearerToken("second")
            release.signal()
            await #expect(throws: APIError.notSignedIn) { _ = try await read.value }
        }
    }

    @Test("The audio cookie is made only for the site's song files, and only when signed in")
    func audioCookie() async throws {
        let cookie = try #require(await client().mediaCookie(for: Self.ours))
        #expect(cookie.name == "ihymns_auth" && cookie.value == "t")
        #expect(cookie.domain == "dev.ihymns.app" && cookie.path == "/song-media/" && cookie.isSecure)
        #expect(await client(token: nil).mediaCookie(for: Self.ours) == nil)
        for other in ["https://elsewhere.example/song-media/42", "https://dev.ihymns.app/api", "http://dev.ihymns.app/song-media/42",
                      "file:///song-media/42"] {
            let url = try #require(URL(string: other))
            let made = await client().mediaCookie(for: url)
            #expect(made == nil, "\(other)")
        }
    }
}

private final class SeenRequests: @unchecked Sendable {
    private let lock = NSLock()
    private var values: [URLRequest] = []
    func add(_ v: URLRequest) { lock.lock(); values.append(v); lock.unlock() }
    var all: [URLRequest] { lock.lock(); defer { lock.unlock() }; return values }
}
