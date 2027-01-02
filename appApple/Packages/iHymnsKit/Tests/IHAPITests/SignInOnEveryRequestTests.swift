// SignInOnEveryRequestTests.swift
// IHAPITests
//
// ELI5: Every request says who is asking (#2607, D-261): the sign-in goes with every song request,
// never with the requests that sign somebody in or with usage statistics, and no cookie is used.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHModels

@Suite("Every request says who is asking (#2607)", .serialized)
struct SignInOnEveryRequestTests {

    private static func response(status: Int, headers: [String: String] = [:]) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: status, httpVersion: nil, headerFields: headers)!
    }

    private static func songEndpoints() throws -> [Endpoint] {
        let id = try #require(SongID(rawValue: "MP-1008"))
        return [
            .songsIndex, .songDetail(id: id), .songbooks, .search(query: "grace"),
            .searchByNumber(songbookAbbreviation: "MP", number: 1), .songLinks(id: id), .relatedSongs(id: id),
            .songOfTheDay(hemisphere: "north", country: "GB"), .work(slug: "a"), .creditPerson(.slug("a")),
            .liveFollowJoin(code: "ABC"), .liveFollowPoll(code: "ABC", since: 0, token: nil),
            try .serviceJoin(code: "ABC", presenceDeviceId: "d", role: "follower"),
            .servicePoll(presenceToken: "p", since: 0), try .songRequest(title: "A hymn"),
        ]
    }

    @Test("Song requests carry the sign-in when there is one, and none when there is not")
    func songRequestsCarryTheSignIn() throws {
        for endpoint in try Self.songEndpoints() {
            let signedIn = APIClient.makeURLRequest(for: endpoint, in: .dev, bearerToken: "t")
            #expect(signedIn.value(forHTTPHeaderField: "Authorization") == "Bearer t", "\(endpoint.action)")
            let signedOut = APIClient.makeURLRequest(for: endpoint, in: .dev)
            #expect(signedOut.value(forHTTPHeaderField: "Authorization") == nil, "\(endpoint.action)")
        }
    }

    @Test("The requests that sign somebody in, and usage statistics, never carry it")
    func signInRequestsCarryNothing() throws {
        let device = DeviceSignInDetails.current(installId: "install-1234-abcd")
        let endpoints: [Endpoint] = [
            try .authLogin(username: "a", password: "b"), try .authEmailLoginRequest(email: "a@b.c"),
            try .authEmailLoginVerify(email: "a@b.c", code: "1"), try .authEmailLoginVerify(token: "t"),
            try .authRegister(username: "a", password: "b", displayName: nil, email: "a@b.c"),
            try .authForgotPassword(usernameOrEmail: "a"), .authDeviceCodeRequest,
            try .authDeviceCodePoll(deviceCode: "c", device: device),
            try .authEnrolKeyRedeem(enrolKey: "k", device: device),
            try .analyticsIngest(events: [], platform: "ios"),
        ]
        for endpoint in endpoints {
            let request = APIClient.makeURLRequest(for: endpoint, in: .dev, bearerToken: "t")
            #expect(request.value(forHTTPHeaderField: "Authorization") == nil, "\(endpoint.action)")
        }
    }

    @Test("No request uses cookie handling")
    func noCookieHandling() throws {
        for endpoint in try Self.songEndpoints() + [.appStatus, .authMe, .authLogout] {
            #expect(APIClient.makeURLRequest(for: endpoint, in: .dev, bearerToken: "t").httpShouldHandleCookies == false, "\(endpoint.action)")
        }
    }

    @Test("A read in flight when the sign-in changes is asked again and returns the second answer")
    func inFlightReadIsAskedAgain() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let seen = SeenSignIns()
            let release = DispatchSemaphore(value: 0)
            MockURLProtocol.requestHandler = { request in
                let who = request.value(forHTTPHeaderField: "Authorization") ?? "-"
                if seen.add(who) == 1 {
                    _ = release.wait(timeout: .now() + 5)
                    return (Self.response(status: 200), Data(#"[]"#.utf8))
                }
                return (Self.response(status: 200), Data(#"{"songbooks":[{"id":"MP","name":"Mission Praise","songCount":1}]}"#.utf8))
            }
            defer { MockURLProtocol.requestHandler = nil }
            let client = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), bearerToken: "first")

            let read = Task { try await client.performIdempotentGET(.songbooks) }
            for _ in 0..<300 where seen.all.isEmpty { try await Task.sleep(for: .milliseconds(10)) }
            await client.updateBearerToken("second")
            release.signal()

            let data = try await read.value
            #expect(String(decoding: data, as: UTF8.self).contains("Mission Praise"))
            #expect(seen.all == ["Bearer first", "Bearer second"])
        }
    }

    @Test("`licensed` on an answer header is noted once, only for a request that carried a sign-in")
    func heardLicensed() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let value = SeenSignIns()
            MockURLProtocol.requestHandler = { request in
                let word = request.url?.query?.contains("action=songbooks") == true ? "licensed" : "public-domain"
                _ = value.add(word)
                return (Self.response(status: 200, headers: ["X-iHymns-Content-Scope": word]), Data("{}".utf8))
            }
            defer { MockURLProtocol.requestHandler = nil }

            let signedOut = APIClient(environment: .dev, session: MockURLProtocol.makeSession())
            _ = try await signedOut.performIdempotentGET(.songbooks)
            #expect(await signedOut.takeHeardLicensed() == false)

            let client = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), bearerToken: "t")
            _ = try await client.performIdempotentGET(.songsIndex)
            #expect(await client.takeHeardLicensed() == false)
            _ = try await client.performIdempotentGET(.songbooks)
            await client.updateBearerToken(nil)
            #expect(await client.takeHeardLicensed() == true)
            #expect(await client.takeHeardLicensed() == false)
        }
    }

    @Test("A redirect to another host loses the sign-in")
    func redirectStripsAuthorization() async throws {
        var original = URLRequest(url: try #require(URL(string: "https://dev.ihymns.app/api")))
        original.setValue("Bearer t", forHTTPHeaderField: "Authorization")
        var next = URLRequest(url: try #require(URL(string: "https://elsewhere.example/api")))
        next.setValue("Bearer t", forHTTPHeaderField: "Authorization")
        let away = RedirectCookieGuard.sanitised(next, originalHost: original.url?.host)
        #expect(away.value(forHTTPHeaderField: "Authorization") == nil)
        let same = RedirectCookieGuard.sanitised(original, originalHost: original.url?.host)
        #expect(same.value(forHTTPHeaderField: "Authorization") == "Bearer t")
    }
}

private final class SeenSignIns: @unchecked Sendable {
    private let lock = NSLock()
    private var values: [String] = []
    /// Adds and returns how many there are now.
    func add(_ v: String) -> Int { lock.lock(); defer { lock.unlock() }; values.append(v); return values.count }
    var all: [String] { lock.lock(); defer { lock.unlock() }; return values }
}
