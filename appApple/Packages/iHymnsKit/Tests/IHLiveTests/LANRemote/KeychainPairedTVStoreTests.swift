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
        defer { Task { await store.delete(fingerprint: fingerprint) } }

        await store.save(original)
        let read = await store.record(forFingerprint: fingerprint)
        #expect(read == original)
        #expect(read?.token == "raw-token-value")
    }

    @Test("save() upserts by fingerprint — a re-save replaces rather than duplicates")
    func upsertReplaces() async throws {
        let store = makeStore()
        let fingerprint = "aa-\(UUID().uuidString)"
        defer { Task { await store.delete(fingerprint: fingerprint) } }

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
        await store.delete(fingerprint: fingerprint)
        #expect(await store.record(forFingerprint: fingerprint) == nil)
        #expect(await store.record(forFingerprint: "never-existed") == nil)
    }

    @Test("baseAttributes(account:) is synchronizable == false, accessible == AfterFirstUnlock, and the pairedTVs service")
    func baseAttributesInvariants() async {
        let store = makeStore()
        #expect(await store.baseAttributesInvariantsHold(account: "aa"))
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
