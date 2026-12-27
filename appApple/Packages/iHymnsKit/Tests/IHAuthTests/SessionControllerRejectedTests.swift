// SessionControllerRejectedTests.swift
// IHAuthTests
//
// ELI5: Checks what happens when the account says "this sign-in is no longer good" during a normal request: this
// device becomes signed out and forgets its own copy, but an answer about an earlier sign-in never ends a newer one.
//
// DETAILED: #2300 plan section 4. In-memory token store and a pretend network only, never the Keychain (rule #60).
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth

@Suite("SessionController: a rejected sign-in", .serialized)
struct SessionControllerRejectedTests {
    private func makeController() -> (controller: SessionController, store: InMemoryTokenStore) {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
        let store = InMemoryTokenStore()
        return (SessionController(tokenStore: store, apiClient: apiClient), store)
    }

    @Test("a rejected sign-in signs this device out and removes its own copy (red if the state stays signed in)")
    func endsTheSignIn() async throws {
        try await MockTransportLock.shared.withLock {
            let (controller, store) = makeController()
            try await controller.signIn(token: "t1")
            await controller.endRejectedSignIn(ifStill: "t1")
            #expect(await controller.state == .signedOut)
            #expect(try await store.load() == nil)
        }
    }

    @Test("an answer about an earlier sign-in does not end a newer one (red if the token is not compared)")
    func ignoresAnEarlierSignIn() async throws {
        try await MockTransportLock.shared.withLock {
            let (controller, store) = makeController()
            try await controller.signIn(token: "t2")
            await controller.endRejectedSignIn(ifStill: "t1")
            #expect(await controller.state == .signedIn(token: "t2"))
            #expect(try await store.load() == "t2")
        }
    }
}
