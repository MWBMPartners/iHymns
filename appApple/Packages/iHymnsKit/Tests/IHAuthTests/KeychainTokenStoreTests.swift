// Tests verified credential removal with an in-memory Keychain.
// Copyright © 2026 MWBM Partners. All rights reserved.

import IHKeychainTestSupport
import Security
import Testing
@testable import IHAuth

@Suite("Keychain token deletion")
struct KeychainTokenStoreTests {
    @Test("an accepted delete that leaves the token is reported and can be retried")
    func acceptedDeleteRequiresAbsence() async throws {
        let client = InMemorySecItemClient()
        let store = KeychainTokenStore(service: "test.device-token", synchronizable: false, client: client)
        try await store.save("example-token")
        client.fail(.delete, with: errSecSuccess)
        await #expect(throws: KeychainTokenDeletionError.itemStillPresent) { try await store.delete() }
        #expect(client.items.count == 1)
        try await store.delete()
        try await store.delete()
        #expect(client.items.isEmpty)
    }

    @Test("an unreadable verification result is reported even after deletion succeeded")
    func verificationFailureDoesNotReportSuccess() async throws {
        let client = InMemorySecItemClient()
        let store = KeychainTokenStore(service: "test.device-token", synchronizable: false, client: client)
        try await store.save("example-token")
        client.fail(.copy, with: errSecInteractionNotAllowed)
        await #expect(throws: KeychainError.self) { try await store.delete() }
        #expect(client.items.isEmpty)
        try await store.delete()
    }
}
