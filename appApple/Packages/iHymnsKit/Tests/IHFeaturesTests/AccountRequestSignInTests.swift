// AccountRequestSignInTests.swift
// IHFeaturesTests
//
// ELI5: Checks that a request to the account belongs to the person who was signed in when it started. If they
// sign out (or someone else signs in) while it is still running, it stops: nothing more is asked, written or sent,
// and nothing crashes.
//
// DETAILED: #2300. Each request is tied to its sign-in inside `APIClient` (`SignIn`, `.notSignedIn`), so a retried
// read and every request of a settings run use the sign-in they started with and stop when it changed. The settings
// run also keeps nothing in its notebook after sign-out.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHModels

@Suite("Requests belong to the sign-in they started with (#2300)", .serialized)
struct AccountRequestSignInTests {

    @Test("A settings run stops after sign-out and does not send or save", arguments: [true, false])
    func settingsRunStopsAfterSignOut(someoneSignsInAfter: Bool) async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let seen = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            viewModel.appStatus = AppStatus(profileSync: true)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if RequestHarness.action(of: request) == "profile_sync" {
                    if request.httpMethod == "POST" {
                        seen.add((request.value(forHTTPHeaderField: "Authorization") ?? "-") + String(decoding: RequestHarness.bodyData(of: request), as: UTF8.self))
                    } else {
                        Thread.sleep(forTimeInterval: 0.8)
                    }
                    return (RequestHarness.response(status: 200), Data(#"{"cursor":0}"#.utf8))
                }
                return try online(request)
            }
            async let run: Void = viewModel.syncProfileSettings()
            try await Task.sleep(for: .milliseconds(200))
            try await viewModel.signOut(discardUnsent: true)
            if someoneSignsInAfter { try await viewModel.sessionController.signIn(token: "SECOND") }
            await run
            #expect(seen.all.isEmpty, "sent \(seen.all)")
        }
    }

    @Test("A read that is retried after sign-out ends without a crash and without another request")
    func retriedReadAfterSignOutEnds() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let attempts = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if RequestHarness.action(of: request) == "favorites" {
                    attempts.add(request.value(forHTTPHeaderField: "Authorization") ?? "-")
                    Thread.sleep(forTimeInterval: 0.6)
                    throw URLError(.networkConnectionLost)
                }
                return try online(request)
            }
            async let refresh: Void = viewModel.refreshFavoritesFromServer()
            try await Task.sleep(for: .milliseconds(200))
            try await viewModel.signOut(discardUnsent: true)
            await refresh
            #expect(attempts.all == ["Bearer t"], "attempts \(attempts.all)")
        }
    }

    @Test("A request that needs a sign-in, with none in place, throws notSignedIn instead of crashing")
    func requestWithNoSignInThrows() async throws {
        let client = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
        await #expect(throws: APIError.notSignedIn) { _ = try await client.profileSyncRead(cursor: 0) }
    }

    @Test("A request tied to one sign-in is not sent once a different sign-in is in place")
    func requestTiedToEarlierSignInStops() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let sent = RequestLog()
            MockURLProtocol.requestHandler = { request in
                sent.add(RequestHarness.action(of: request))
                return (RequestHarness.response(status: 200), Data(#"{"cursor":0}"#.utf8))
            }
            let client = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
            await client.updateBearerToken("first")
            let first = await client.currentSignIn()
            await client.updateBearerToken("second")
            await #expect(throws: APIError.notSignedIn) { _ = try await client.profileSyncRead(cursor: 0, signedInAs: first) }
            #expect(sent.all.isEmpty)
            _ = try await client.profileSyncRead(cursor: 0, signedInAs: await client.currentSignIn())
            #expect(sent.all == ["profile_sync"])
        }
    }
}
