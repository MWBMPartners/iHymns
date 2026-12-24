// LANRemoteIdentityStoreTests.swift
// IHLiveTests
//
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: Proves the TV keeps the same identity for ever, never piles up
// Keychain items, and never guesses when the Keychain says something odd.
//
// Every test uses a pretend Keychain (`InMemorySecItemClient`); nothing here
// can reach a real one.
import Foundation
import IHKeychain
import IHKeychainTestSupport
import Security
import Testing
@testable import IHLive

@Suite("LANRemoteIdentityStore persistence")
struct LANRemoteIdentityStoreTests {
    private let client = InMemorySecItemClient()
    private var store: LANRemoteIdentityStore { LANRemoteIdentityStore(client: client) }

    private var keyCount: Int { client.count(ofClass: kSecClassKey) }
    private var recordCount: Int { client.count(ofClass: kSecClassGenericPassword) }

    @Test("a hundred loads keep one key, one certificate record and one fingerprint")
    func noGrowth() throws {
        let first = try store.loadOrCreate()
        #expect(first.outcome == .created)
        for _ in 0..<100 {
            let again = try store.loadOrCreate()
            #expect(again.outcome == .loaded)
            #expect(again.identity.fingerprint == first.identity.fingerprint)
        }
        #expect(client.items.count == 2)
        #expect(keyCount == 1)
        #expect(recordCount == 1)
        #expect(client.count(ofClass: kSecClassCertificate) == 0)
        _ = try first.identity.makeServerTLSOptions()
    }

    @Test("generating identities never touches a Keychain")
    func generationIsInMemory() throws {
        var fingerprints = Set<String>()
        for _ in 0..<20 { fingerprints.insert(try LANRemoteIdentityFactory.generateSelfSigned().fingerprint) }
        #expect(fingerprints.count == 20)
        #expect(client.callCount == 0)
    }

    @Test("fifty loads at once make one identity")
    func concurrentLoads() async throws {
        let shared = client
        let fingerprints = try await withThrowingTaskGroup(of: String.self) { group in
            for _ in 0..<50 {
                group.addTask { try LANRemoteIdentityStore(client: shared).loadOrCreate().identity.fingerprint }
            }
            var seen = Set<String>()
            for try await value in group { seen.insert(value) }
            return seen
        }
        #expect(fingerprints.count == 1)
        #expect(client.items.count == 2)
    }

    @Test("any answer other than success or not-found stops the load and writes nothing")
    func unexpectedStatusChangesNothing() throws {
        let original = try store.loadOrCreate().identity.fingerprint
        let before = client.snapshot()
        for status in [errSecInteractionNotAllowed, errSecNotAvailable, errSecAuthFailed] {
            client.fail(.copy, call: 1, with: status)
            #expect(throws: LANRemoteIdentityError.self) { try store.loadOrCreate() }
            client.fail(.copy, call: 2, with: status)
            #expect(throws: LANRemoteIdentityError.self) { try store.loadOrCreate() }
        }
        #expect(client.snapshot() == before)
        #expect(try store.loadOrCreate().identity.fingerprint == original)
    }

    @Test("a failure at each step of creation leaves nothing behind")
    func failedCreationRollsBack() throws {
        // add 1 = certificate record, add 2 = key; copy 3 and 4 = read-back.
        let failures: [(InMemorySecItemClient.Operation, Int)] = [(.add, 1), (.add, 2), (.copy, 3), (.copy, 4)]
        for (operation, call) in failures {
            let fresh = InMemorySecItemClient()
            fresh.fail(operation, call: call, with: errSecInternalComponent)
            #expect(throws: LANRemoteIdentityError.self) { try LANRemoteIdentityStore(client: fresh).loadOrCreate() }
            #expect(fresh.items.isEmpty, "\(operation.rawValue) call \(call)")
        }
    }

    @Test("a failed rollback is reported, not swallowed")
    func failedRollbackSurfaces() {
        client.fail(.add, call: 2, with: errSecInternalComponent)
        client.fail(.delete, call: 1, with: errSecInteractionNotAllowed)
        #expect {
            try store.loadOrCreate()
        } throws: { error in
            guard case LANRemoteIdentityError.rollbackFailed = error else { return false }
            return true
        }
    }

    @Test("a process killed between the two writes leaves at most one record, which the next launch reuses")
    func interruptedCreation() throws {
        client.fail(.add, call: 2, with: errSecInternalComponent)
        client.fail(.delete, call: 1, with: errSecInternalComponent)
        #expect(throws: LANRemoteIdentityError.self) { try store.loadOrCreate() }
        #expect(client.items.count == 1)
        #expect(try store.loadOrCreate().outcome == .replacedUnrecoverable)
        #expect(client.items.count == 2)
    }

    @Test("a lost certificate record is rebuilt from a leftover certificate, with the same fingerprint")
    func restoresRecordFromCertificateItem() throws {
        let original = try store.loadOrCreate().identity
        client.removeAll { $0.attributes[kSecClass as String] as? String == kSecClassGenericPassword as String }
        client.seed([
            kSecClass as String: kSecClassCertificate,
            kSecValueData as String: original.certificateDER
        ])
        let restored = try store.loadOrCreate()
        #expect(restored.outcome == .restoredCertificateRecord)
        #expect(restored.identity.fingerprint == original.fingerprint)
    }

    @Test("a key with no certificate anywhere is kept and re-certified")
    func keyOnly() throws {
        let original = try store.loadOrCreate().identity
        client.removeAll { $0.attributes[kSecClass as String] as? String == kSecClassGenericPassword as String }
        let next = try store.loadOrCreate()
        #expect(next.outcome == .replacedUnrecoverable)
        #expect(next.identity.fingerprint != original.fingerprint)
        #expect(keyCount == 1)
        #expect(recordCount == 1)
    }

    @Test("a record whose key is gone gets a new key, updated in place")
    func recordOnly() throws {
        let original = try store.loadOrCreate().identity
        client.removeAll { $0.attributes[kSecClass as String] as? String == kSecClassKey as String }
        let next = try store.loadOrCreate()
        #expect(next.outcome == .replacedUnrecoverable)
        #expect(next.identity.fingerprint != original.fingerprint)
        #expect(client.items.count == 2)
    }

    @Test("a key saved without our tag is still found by its public half, so pairings survive")
    func untaggedKeyIsNotReplaced() throws {
        let original = try store.loadOrCreate().identity
        let keys = client.items.filter { $0.attributes[kSecClass as String] as? String == kSecClassKey as String }
        client.removeAll { $0.attributes[kSecClass as String] as? String == kSecClassKey as String }
        for key in keys {
            var attributes = key.attributes
            attributes[kSecAttrApplicationTag as String] = nil
            client.seed(attributes)
        }
        let loaded = try store.loadOrCreate()
        #expect(loaded.outcome == .loaded)
        #expect(loaded.identity.fingerprint == original.fingerprint)
        #expect(client.items.count == 2)
    }

    @Test("a record that matches no key stops the load and changes nothing")
    func mismatchStops() throws {
        _ = try store.loadOrCreate()
        let other = try LANRemoteIdentityFactory.generateSelfSigned().certificateDER
        _ = client.update(
            [kSecClass as String: kSecClassGenericPassword], [kSecValueData as String: other]
        )
        let before = client.snapshot()
        #expect(throws: LANRemoteIdentityError.persistentIdentityInconsistent) { try store.loadOrCreate() }
        #expect(client.snapshot() == before)
    }

    @Test("unrelated items are never touched, even a certificate with the same name")
    func unrelatedItemsUntouched() throws {
        let foreignCertificate = try LANRemoteIdentityFactory.generateSelfSigned().certificateDER
        client.seed([kSecClass as String: kSecClassCertificate, kSecValueData as String: foreignCertificate])
        client.seed([
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: "com.example.other",
            kSecAttrAccount as String: "someone",
            kSecValueData as String: Data("secret".utf8)
        ])
        let foreign = client.snapshot()
        _ = try store.loadOrCreate()
        try store.reset()
        #expect(client.snapshot() == foreign)
    }

    @Test("reset() reports a delete that failed")
    func resetReportsFailure() throws {
        _ = try store.loadOrCreate()
        client.fail(.delete, call: 1, with: errSecInteractionNotAllowed)
        #expect(throws: LANRemoteIdentityError.self) { try store.reset() }
    }

    @Test("reset() then loading again makes a different identity")
    func resetThenNew() throws {
        let first = try store.loadOrCreate().identity
        try store.reset()
        #expect(client.items.isEmpty)
        #expect(try store.loadOrCreate().identity.fingerprint != first.fingerprint)
    }

    @Test("success with no value is not absence, including legacy certificate reads")
    func malformedSuccess() throws {
        _ = try store.loadOrCreate()
        client.removeAll { $0.attributes[kSecClass as String] as? String == kSecClassGenericPassword as String }
        let before = client.snapshot()
        client.fail(.copy, call: 3, with: errSecSuccess)
        #expect(throws: LANRemoteIdentityError.self) { try store.loadOrCreate() }
        #expect(client.snapshot() == before)
    }

    @Test("invalid public certificate data cannot cause key replacement")
    func corruptRecordWithoutKey() throws {
        _ = try store.loadOrCreate()
        client.removeAll { $0.attributes[kSecClass as String] as? String == kSecClassKey as String }
        #expect(client.update([kSecClass as String: kSecClassGenericPassword],
                              [kSecValueData as String: Data([1])]) == errSecSuccess)
        let before = client.snapshot()
        #expect(throws: LANRemoteIdentityError.self) { try store.loadOrCreate() }
        #expect(client.snapshot() == before)
    }

    @Test("a failed replacement key write preserves the old certificate")
    func replacementFailure() throws {
        _ = try store.loadOrCreate()
        client.removeAll { $0.attributes[kSecClass as String] as? String == kSecClassKey as String }
        let before = client.snapshot()
        client.fail(.add, with: errSecInteractionNotAllowed)
        #expect(throws: LANRemoteIdentityError.self) { try store.loadOrCreate() }
        #expect(client.snapshot() == before)
    }

    @Test("expired credentials renew once with the same key")
    func renewExpired() throws {
        let old = try LANRemoteIdentityFactory.makeCredential(commonName: "TV", validityDays: 0)
        client.seed([kSecClass as String: kSecClassKey, kSecAttrKeyClass as String: kSecAttrKeyClassPrivate,
                     kSecAttrApplicationTag as String: Data(LANRemoteIdentityStore.persistentLabel.utf8),
                     kSecValueRef as String: old.privateKey])
        client.seed([kSecClass as String: kSecClassGenericPassword,
                     kSecAttrService as String: LANRemoteIdentityStore.certificateDERService,
                     kSecAttrAccount as String: LANRemoteIdentityStore.persistentLabel,
                     kSecValueData as String: old.certificateDER])
        let renewed = try store.loadOrCreate()
        #expect(renewed.outcome == .replacedUnrecoverable)
        #expect(try store.loadOrCreate().identity.fingerprint == renewed.identity.fingerprint)
        #expect(client.items.count == 2)
    }

}

// Failed writes and ambiguous legacy migrations must preserve recoverable data.
extension LANRemoteIdentityStoreTests {
    @Test("missing persistent references never cause a broad rollback or duplicate keys")
    func missingReferences() throws {
        for call in [1, 2] {
            let memory = InMemorySecItemClient()
            let identityStore = LANRemoteIdentityStore(client: memory)
            memory.omitReference(onAdd: call)
            #expect(throws: LANRemoteIdentityError.persistentIdentityInconsistent) { try identityStore.loadOrCreate() }
            #expect(memory.items.count == call)
            let repaired = try identityStore.loadOrCreate()
            #expect(repaired.outcome == (call == 1 ? .replacedUnrecoverable : .loaded))
            #expect(try identityStore.loadOrCreate().identity.fingerprint == repaired.identity.fingerprint)
            #expect(memory.items.count == 2)
        }
    }

    @Test("a failed restore after an interrupted replacement stays recoverable")
    func interruptedReplacement() throws {
        _ = try store.loadOrCreate()
        client.removeAll { $0.attributes[kSecClass as String] as? String == kSecClassKey as String }
        client.fail(.add, with: errSecNotAvailable)
        client.fail(.update, call: 2, with: errSecNotAvailable)
        #expect(throws: LANRemoteIdentityError.self) { try store.loadOrCreate() }
        #expect(recordCount == 1)
        #expect(keyCount == 0)
        let repaired = try store.loadOrCreate()
        #expect(repaired.outcome == .replacedUnrecoverable)
        #expect(try store.loadOrCreate().identity.fingerprint == repaired.identity.fingerprint)
        #expect(client.items.count == 2)
    }

    @Test("multiple legacy pins for the same key require explicit recovery")
    func ambiguousLegacyPins() throws {
        let original = try store.loadOrCreate().identity
        let item = try #require(client.items.first { $0.attributes[kSecValueRef as String] != nil })
        let key = unsafeDowncast(try #require(item.attributes[kSecValueRef as String] as AnyObject?), to: SecKey.self)
        let other = try LANRemoteIdentityFactory.makeCredential(commonName: "Second", reusing: key)
        client.removeAll { $0.attributes[kSecClass as String] as? String == kSecClassGenericPassword as String }
        for der in [original.certificateDER, other.certificateDER] {
            client.seed([kSecClass as String: kSecClassCertificate, kSecValueData as String: der])
        }
        let before = client.snapshot()
        #expect(throws: LANRemoteIdentityError.persistentIdentityInconsistent) { try store.loadOrCreate() }
        #expect(client.snapshot() == before)
    }
}
