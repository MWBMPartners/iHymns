// SignInGateTests.swift
// IHAPITests
//
// ELI5: Until the app knows who is signed in, reads that say who is asking wait. The status read and
// requests that need a sign-in do not (#2607, D-261).
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI

@Suite("Reads wait for the sign-in to be known (#2607)", .serialized)
struct SignInGateTests {

    @Test("A held read goes only after the sign-in is known, carrying it; the status read does not wait")
    func gate() async throws {
        let seen = Log()
        let session = MockURLProtocol.makeSession { request in
            seen.add("\(request.url?.query ?? "") \(request.value(forHTTPHeaderField: "Authorization") ?? "-")")
            // swiftlint:disable:next force_unwrapping
            let ok = HTTPURLResponse(url: request.url!, statusCode: 200, httpVersion: nil, headerFields: nil)!
            return (ok, Data("{}".utf8))
        }
        let client = APIClient(environment: .dev, session: session, holdsSongsUntilSignInIsKnown: true)
        let held = Task { _ = try? await client.performIdempotentGET(.songsIndex) }
        _ = try await client.appStatus()
        try await Task.sleep(for: .milliseconds(100))
        #expect(seen.all == ["action=app_status -"])

        await client.updateBearerToken("t")
        await client.markSignInKnown()
        await held.value
        #expect(seen.all.last == "action=songs_index Bearer t")
    }

    @Test("A client built without the gate holds nothing")
    func noGate() async throws {
        let seen = Log()
        let session = MockURLProtocol.makeSession { request in
            seen.add("sent")
            // swiftlint:disable:next force_unwrapping
            let ok = HTTPURLResponse(url: request.url!, statusCode: 200, httpVersion: nil, headerFields: nil)!
            return (ok, Data("{}".utf8))
        }
        _ = try await APIClient(environment: .dev, session: session).performIdempotentGET(.songsIndex)
        #expect(seen.all == ["sent"])
    }
}

private final class Log: @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String] = []
    func add(_ v: String) { lock.lock(); values.append(v); lock.unlock() }
    var all: [String] { lock.lock(); defer { lock.unlock() }; return values }
}
