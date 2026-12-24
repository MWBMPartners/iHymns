// KeychainPairingAuthorityTests.swift
// IHLiveTests
//
// ELI5: Proves the REAL trusted-remotes notebook actually behaves like a
// notebook — write a remote in, it's now recognized; forget it, it's not
// anymore; ask for the whole list, get everyone back with their names/
// kinds/paired-dates intact; and — the one that matters most — the raw
// secret token is NEVER what's sitting in the Keychain, only its hash.
//
// DETAILED: #1421. Every test has its own pretend Keychain
// (`InMemorySecItemClient`); nothing here can reach a real one.

import Foundation
import Security
import IHKeychainTestSupport
import Testing
@testable import IHLive

@Suite("KeychainLANRemotePairingAuthority")
struct KeychainPairingAuthorityTests {

    @Test("a failed delete blocks reconnect after restart and can be retried")
    func failedRevokeIsReported() async {
        let client = InMemorySecItemClient()
        let authority = KeychainLANRemotePairingAuthority(client: client)
        await authority.registerPairedToken("token-a")
        await authority.registerPairedToken("token-b")
        client.fail(.delete, call: 1, with: errSecInteractionNotAllowed)
        #expect(await !authority.revokePairedToken("token-a"))
        #expect(await !authority.isPairedToken("token-a"))
        #expect(await authority.isPairedToken("token-b"))
        let restarted = KeychainLANRemotePairingAuthority(client: client)
        #expect(await !restarted.isPairedToken("token-a"))
        #expect(await restarted.listPairedRemotes().contains { $0.isRevocationPending })
        #expect(await restarted.revokePairedToken("token-a"))
        #expect(await restarted.revokePairedToken("token-a"))
        #expect(await restarted.isPairedToken("token-b"))
    }

    @Test("failed writes block reconnect in memory and an accepted delete must be verified")
    func revocationFailsClosedAcrossPartialFailures() async {
        let client = InMemorySecItemClient()
        let authority = KeychainLANRemotePairingAuthority(client: client)
        await authority.registerPairedToken("token-a")
        client.fail(.update, with: errSecInteractionNotAllowed)
        client.fail(.delete, with: errSecSuccess)
        #expect(await !authority.revokePairedToken("token-a"))
        #expect(await !authority.isPairedToken("token-a"))
        let restarted = KeychainLANRemotePairingAuthority(client: client)
        #expect(await !restarted.isPairedToken("token-a"))
        await authority.registerPairedToken("token-a")
        #expect(await !authority.isPairedToken("token-a"))
        #expect(await authority.revokePairedToken("token-a"))
        #expect(client.items.isEmpty)
    }

    @Test("a malformed successful response cannot authenticate a remote")
    func malformedResponseDeniesAuthentication() async {
        let client = InMemorySecItemClient()
        let authority = KeychainLANRemotePairingAuthority(client: client)
        await authority.registerPairedToken("token-a")
        client.fail(.copy, with: errSecSuccess)
        #expect(await !authority.isPairedToken("token-a"))
    }

    @Test("a save that fails keeps the pairing already stored")
    func failedResaveKeepsPairing() async {
        let client = InMemorySecItemClient()
        let authority = KeychainLANRemotePairingAuthority(client: client)
        await authority.registerPairedToken("token-a")
        client.fail(.update, call: 1, with: errSecInteractionNotAllowed)
        await authority.registerPairedToken("token-a")
        #expect(await authority.isPairedToken("token-a"))
    }

    private func makeAuthority() -> KeychainLANRemotePairingAuthority {
        KeychainLANRemotePairingAuthority(client: InMemorySecItemClient())
    }

    @Test("registerPairedToken(_:) then isPairedToken(_:) recognizes it; an unknown token is not paired")
    func registerThenIsPaired() async throws {
        let authority = makeAuthority()
        let token = "raw-token-\(UUID().uuidString)"

        await authority.registerPairedToken(token)
        #expect(await authority.isPairedToken(token))
        #expect(await !authority.isPairedToken("some-other-token"))
    }

    @Test("revokePairedToken(_:) makes isPairedToken(_:) false again")
    func revokeByRawToken() async throws {
        let authority = makeAuthority()
        let token = "raw-token-\(UUID().uuidString)"

        await authority.registerPairedToken(token)
        #expect(await authority.isPairedToken(token))

        #expect(await authority.revokePairedToken(token))
        #expect(await !authority.isPairedToken(token))
    }

    @Test("revoke(tokenHash:) — the hash-addressed path Settings actually has — also works")
    func revokeByHash() async throws {
        let authority = makeAuthority()
        let token = "raw-token-\(UUID().uuidString)"
        let hash = LANRemoteFingerprint.sha256Hex(Data(token.utf8))

        await authority.registerPairedToken(token)
        #expect(await authority.isPairedToken(token))

        #expect(await authority.revoke(tokenHash: hash))
        #expect(await !authority.isPairedToken(token))
    }

    @Test("listPairedRemotes() round-trips metadata (name/kind/pairedAt) and sorts newest-first")
    func listRoundTripsMetadataNewestFirst() async throws {
        let authority = makeAuthority()
        let olderToken = "raw-token-older-\(UUID().uuidString)"
        let newerToken = "raw-token-newer-\(UUID().uuidString)"

        let olderDate = Date(timeIntervalSince1970: 1_700_000_000)
        let newerDate = Date(timeIntervalSince1970: 1_700_001_000)
        await authority.registerPairedToken(olderToken, metadata: LANRemotePairingMetadata(name: "Older Phone", kind: .phone, pairedAt: olderDate))
        await authority.registerPairedToken(newerToken, metadata: LANRemotePairingMetadata(name: "Newer iPad", kind: .pad, pairedAt: newerDate))

        let records = await authority.listPairedRemotes()
        let ours = records.filter { $0.metadata.name == "Older Phone" || $0.metadata.name == "Newer iPad" }
        #expect(ours.count == 2)
        #expect(ours.first?.metadata.name == "Newer iPad")
        #expect(ours.first?.metadata.kind == .pad)
        #expect(ours.first?.metadata.pairedAt == newerDate)
        #expect(ours.last?.metadata.name == "Older Phone")
    }

    @Test("The raw token is NEVER stored — only sha256(token) is, as the Keychain item's account")
    func hashAtRestNeverRawToken() async throws {
        let authority = makeAuthority()
        let token = "raw-token-\(UUID().uuidString)"
        let expectedHash = LANRemoteFingerprint.sha256Hex(Data(token.utf8))

        await authority.registerPairedToken(token)

        let records = await authority.listPairedRemotes()
        #expect(records.contains { $0.tokenHashHex == expectedHash })
        #expect(!records.contains { $0.tokenHashHex == token })
    }

    @Test("baseAttributes(account:) is synchronizable == false and accessible == afterFirstUnlock")
    func baseAttributesInvariants() async throws {
        let authority = makeAuthority()
        #expect(await authority.baseAttributesInvariantsHold(account: "some-hash"))
    }

    @Test("a missing pairing row remains discoverable until removal is verified")
    func retryMissingPairing() async throws {
        let client = InMemorySecItemClient()
        let first = KeychainLANRemotePairingAuthority(client: client)
        await first.registerPairedToken("remote")
        client.fail(.copy, call: 2, with: errSecNotAvailable)
        #expect(await !first.revokePairedToken("remote"))
        #expect(client.items.isEmpty)
        let again = KeychainLANRemotePairingAuthority(client: client)
        let pending = try #require(await again.listPairedRemotes().first)
        #expect(pending.isRevocationPending)
        #expect(await again.revoke(tokenHash: pending.tokenHashHex))
        #expect(await again.listPairedRemotes().isEmpty)
    }
}

extension KeychainLANRemotePairingAuthority {
    /// Test-only: evaluates `baseAttributes(account:)`'s three invariants
    /// (plan §6.4's required unit test) WITHOUT ever letting the
    /// non-`Sendable` `[String: Any]` dictionary itself cross the actor
    /// boundary — only this `Bool` result does, which strict concurrency
    /// is happy with.
    fileprivate func baseAttributesInvariantsHold(account: String?) -> Bool {
        let attributes = baseAttributes(account: account)
        guard attributes[kSecAttrSynchronizable as String] as? Bool == false else { return false }
        guard (attributes[kSecAttrAccessible as String] as? String) == (kSecAttrAccessibleAfterFirstUnlock as String) else {
            return false
        }
        guard attributes[kSecClass as String] as? String == (kSecClassGenericPassword as String) else { return false }
        return true
    }
}
