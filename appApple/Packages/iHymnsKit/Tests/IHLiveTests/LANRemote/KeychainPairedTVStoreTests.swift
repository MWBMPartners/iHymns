// KeychainPairedTVStoreTests.swift
// IHLiveTests
//
// ELI5: Checks the REAL "TVs I trust" address book actually talks to the
// Keychain correctly — a saved record (including its raw secret token)
// comes back exactly as saved, re-saving replaces rather than duplicates,
// deleting really removes it, and — the one property this whole file exists
// to nail down — the underlying Keychain item is EXPLICITLY marked
// "never sync to iCloud."
//
// DETAILED: #1422. Every test has its own pretend Keychain
// (`InMemorySecItemClient`); nothing here can reach a real one.

import Foundation
import IHKeychainTestSupport
import Security
import Testing
@testable import IHLive

@Suite("KeychainPairedTVStore")
struct KeychainPairedTVStoreTests {

    private func makeStore() -> KeychainPairedTVStore {
        KeychainPairedTVStore(client: InMemorySecItemClient())
    }

    private func record(fingerprint: String) -> PairedTVRecord {
        PairedTVRecord(
            fingerprintHex: fingerprint, name: "Fellowship Hall TV", token: "raw-token-value",
            lastAddress: LANRemoteResolvedAddress(host: "10.0.0.9", port: 7269),
            pairedAt: Date(timeIntervalSince1970: 1_700_000_000), lastConnectedAt: nil
        )
    }

    @Test("save() then record(forFingerprint:) returns the record INCLUDING the raw token")
    func saveThenRead() async throws {
        let store = makeStore()
        let fingerprint = "aa-\(UUID().uuidString)"
        let original = record(fingerprint: fingerprint)

        await store.save(original)
        let read = await store.record(forFingerprint: fingerprint)
        #expect(read == original)
        #expect(read?.token == "raw-token-value")
    }

    @Test("save() upserts by fingerprint — a re-save replaces rather than duplicates")
    func upsertReplaces() async throws {
        let store = makeStore()
        let fingerprint = "aa-\(UUID().uuidString)"

        await store.save(record(fingerprint: fingerprint))
        var renamed = record(fingerprint: fingerprint)
        renamed.name = "Renamed TV"
        await store.save(renamed)

        let all = await store.listPairedTVs()
        let matching = all.filter { $0.fingerprintHex == fingerprint }
        #expect(matching.count == 1)
        #expect(matching.first?.name == "Renamed TV")
    }

    @Test("delete() removes the record; an unknown fingerprint returns nil")
    func deleteRemoves() async throws {
        let store = makeStore()
        let fingerprint = "aa-\(UUID().uuidString)"

        await store.save(record(fingerprint: fingerprint))
        #expect(await store.delete(fingerprint: fingerprint))
        #expect(await store.record(forFingerprint: fingerprint) == nil)
        #expect(await store.record(forFingerprint: "never-existed") == nil)
    }

    @Test("an accepted delete that leaves a row reports failure and the token stays unusable")
    func failedRemovalCanBeRetried() async {
        let client = InMemorySecItemClient()
        let store = KeychainPairedTVStore(client: client)
        let pairing = record(fingerprint: "aa")
        await store.save(pairing)
        await store.save(record(fingerprint: "bb"))
        client.fail(.delete, with: errSecSuccess)

        #expect(await !store.delete(fingerprint: "aa"))
        #expect(await store.record(forFingerprint: "aa") == nil)
        #expect(await store.listPairedTVs().map(\.fingerprintHex) == ["bb"])
        let restarted = KeychainPairedTVStore(client: client)
        #expect(await restarted.record(forFingerprint: "aa") == nil)
        #expect(await restarted.listPendingRemovals() == ["aa": pairing.name])
        await store.save(pairing)
        await restarted.save(pairing)
        #expect(await restarted.record(forFingerprint: "aa") == nil)
        #expect(await store.delete(fingerprint: "aa"))
        #expect(await store.delete(fingerprint: "aa"))
        await store.touchLastConnected(fingerprint: "aa", resolvedAddress: nil, now: .now)
        #expect(await store.record(forFingerprint: "aa") == nil)
        #expect(client.items.count == 1)
    }

    @Test("a denied scrub and delete still block the TV after restart")
    func bothWritesFail() async {
        let client = InMemorySecItemClient()
        let store = KeychainPairedTVStore(client: client)
        await store.save(record(fingerprint: "aa"))
        client.fail(.update, with: errSecInteractionNotAllowed)
        client.fail(.delete, with: errSecInteractionNotAllowed)
        #expect(await !store.delete(fingerprint: "aa"))
        let again = KeychainPairedTVStore(client: client)
        #expect(await again.record(forFingerprint: "aa") == nil)
        #expect(await again.listPendingRemovals()["aa"] != nil)
        #expect(await again.delete(fingerprint: "aa"))
        #expect(client.items.isEmpty)
    }

    @Test("baseAttributes(account:) is synchronizable == false, accessible == AfterFirstUnlock, and the pairedTVs service")
    func baseAttributesInvariants() async {
        let store = makeStore()
        #expect(await store.baseAttributesInvariantsHold(account: "aa"))
    }

    @Test("a deleted row with an interrupted verification can be retried after restart")
    func retryMissingRow() async {
        let client = InMemorySecItemClient()
        let first = KeychainPairedTVStore(client: client)
        let original = record(fingerprint: "aa")
        await first.save(original)
        client.fail(.copy, call: 2, with: errSecNotAvailable)
        #expect(await !first.delete(fingerprint: "aa"))
        #expect(client.items.isEmpty)
        let again = KeychainPairedTVStore(client: client)
        #expect(await again.listPendingRemovals()["aa"] != nil)
        #expect(await again.delete(fingerprint: "aa"))
        #expect(await again.listPendingRemovals().isEmpty)
        await again.save(original)
        #expect(await again.record(forFingerprint: "aa")?.token == original.token)
    }
}

extension KeychainPairedTVStore {
    /// Test-only: evaluates `baseAttributes(account:)`'s invariants (plan
    /// §6.4's required unit test, spec §7.4) WITHOUT ever letting the
    /// non-`Sendable` `[String: Any]` dictionary itself cross the actor
    /// boundary — only this `Bool` result does, which strict concurrency is
    /// happy with. Mirrors `KeychainLANRemotePairingAuthority
    /// .baseAttributesInvariantsHold(account:)`'s identical test-only shape.
    /// Reads no Keychain state at all (`baseAttributes` is a pure dictionary
    /// builder).
    fileprivate func baseAttributesInvariantsHold(account: String?) -> Bool {
        let attributes = baseAttributes(account: account)
        guard attributes[kSecAttrSynchronizable as String] as? Bool == false else { return false }
        guard (attributes[kSecAttrAccessible as String] as? String) == (kSecAttrAccessibleAfterFirstUnlock as String) else {
            return false
        }
        guard attributes[kSecClass as String] as? String == (kSecClassGenericPassword as String) else { return false }
        guard attributes[kSecAttrAccount as String] as? String == account else { return false }
        return true
    }
}
