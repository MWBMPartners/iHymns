// LANRemoteIdentityStore.swift
// IHLive/LANRemote
//
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: The TV's "keep the same face forever" box. It holds one private key
// and one copy of the certificate, and rebuilds the same identity from them
// every time the app starts, so paired remotes stay paired.
//
// DETAILED: Exactly two items are ever kept: a private key (tag = the label)
// and a generic password holding the certificate bytes. No certificate item
// is stored (see `LANRemoteIdentity.swift`), so losing one changes nothing.
//
// The rules, in order of importance:
//   1. Any Keychain answer other than success or "not found" stops the load
//      and changes nothing. A locked Keychain must not mint a new identity.
//   2. A new fingerprint (which un-pairs every remote) is made only when the
//      old one is provably impossible to rebuild.
//   3. A half-finished save is undone, and a failed undo is reported.
import Foundation
import IHKeychain
import Security

/// Loads, or on first run creates, the TV's ONE persistent LAN-remote identity.
public struct LANRemoteIdentityStore: Sendable {
    public static let persistentLabel = "app.ihymns.lanremote.identity.v1"
    public static let certificateDERService = "app.ihymns.lanremote.identitycert"

    /// What `loadOrCreate` had to do.
    public enum Outcome: Sendable, Equatable {
        case loaded
        case created
        case restoredCertificateRecord
        /// The old fingerprint could not be rebuilt: remotes must pair again.
        case replacedUnrecoverable
    }

    /// One load at a time in this process.
    private static let lock = NSLock()

    let client: any SecItemClient
    let label: String

    public init(client: any SecItemClient = SystemSecItemClient(), label: String = LANRemoteIdentityStore.persistentLabel) {
        self.client = client
        self.label = label
    }

    public func loadOrCreate(commonName: String = "iHymnsTV") throws -> (identity: LANRemoteIdentity, outcome: Outcome) {
        try Self.lock.withLock {
            try load(commonName: commonName, mayRetry: true)
        }
    }

    private func load(commonName: String, mayRetry: Bool) throws -> (identity: LANRemoteIdentity, outcome: Outcome) {
        let record = try storedCertificate()
        var keys = try storedKeys()

        if let record {
            if keys.isEmpty {
                // Look twice before deciding the key is gone for good.
                Thread.sleep(forTimeInterval: 0.25)
                keys = try storedKeys()
                if keys.isEmpty {
                    // An older save may have left the key without our tag.
                    // Replace only when NO private key fits the record.
                    if let key = matchingKey(for: record, in: try allPrivateKeys()) {
                        return (try LANRemoteIdentityFactory.assemble(certificateDER: record, privateKey: key), .loaded)
                    }
                    return try replaceRecord(commonName: commonName)
                }
            }
            if let key = matchingKey(for: record, in: keys) {
                return (try LANRemoteIdentityFactory.assemble(certificateDER: record, privateKey: key), .loaded)
            }
        } else if keys.isEmpty {
            return try create(commonName: commonName, mayRetry: mayRetry)
        }

        // There is a key but no usable certificate record. An older version
        // may have left the certificate itself in the Keychain.
        for der in try storedCertificateItems() {
            if let key = matchingKey(for: der, in: keys) {
                try writeRecord(der)
                return (try LANRemoteIdentityFactory.assemble(certificateDER: der, privateKey: key), .restoredCertificateRecord)
            }
        }
        // A record that matches no key, and nothing to repair it with: stop.
        guard record == nil, let key = keys.first else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
        let credential = try LANRemoteIdentityFactory.makeCredential(commonName: commonName, reusing: key)
        try writeRecord(credential.certificateDER)
        return (try LANRemoteIdentityFactory.assemble(certificateDER: credential.certificateDER, privateKey: key), .replacedUnrecoverable)
    }

    // MARK: - Writing

    private func create(commonName: String, mayRetry: Bool) throws -> (identity: LANRemoteIdentity, outcome: Outcome) {
        let credential = try LANRemoteIdentityFactory.makeCredential(commonName: commonName)
        let identity = try LANRemoteIdentityFactory.assemble(
            certificateDER: credential.certificateDER, privateKey: credential.privateKey
        )

        // Certificate record first: a process killed here leaves one record,
        // which the next launch overwrites. Nothing can pile up.
        var record = recordQuery()
        record[kSecValueData as String] = credential.certificateDER
        record[kSecAttrAccessible as String] = kSecAttrAccessibleAfterFirstUnlock
        let recordStatus = client.add(record).status
        if recordStatus == errSecDuplicateItem, mayRetry { return try load(commonName: commonName, mayRetry: false) }
        try check(recordStatus, "add-certificate-record")

        let added = addKey(credential.privateKey)
        guard added.status == errSecSuccess else {
            try rollBack(keyRef: nil, original: added.status)
            throw LANRemoteIdentityError.keychainUnavailable(operation: "add-key", status: added.status)
        }
        do {
            guard try storedCertificate() == credential.certificateDER,
                  matchingKey(for: credential.certificateDER, in: try storedKeys()) != nil else {
                throw LANRemoteIdentityError.persistentIdentityInconsistent
            }
        } catch {
            try rollBack(keyRef: added.ref, original: errSecInternalComponent)
            throw error
        }
        return (identity, .created)
    }

    private func replaceRecord(commonName: String) throws -> (identity: LANRemoteIdentity, outcome: Outcome) {
        let credential = try LANRemoteIdentityFactory.makeCredential(commonName: commonName)
        let identity = try LANRemoteIdentityFactory.assemble(
            certificateDER: credential.certificateDER, privateKey: credential.privateKey
        )
        try writeRecord(credential.certificateDER)
        // If this fails, the next launch sees "record, no key" and tries again.
        try check(addKey(credential.privateKey).status, "add-key")
        return (identity, .replacedUnrecoverable)
    }

    private func addKey(_ key: SecKey) -> (status: OSStatus, ref: Data?) {
        var attributes = keyQuery()
        attributes[kSecValueRef as String] = key
        attributes[kSecAttrLabel as String] = label
        attributes[kSecAttrAccessible as String] = kSecAttrAccessibleAfterFirstUnlock
        attributes[kSecReturnPersistentRef as String] = true
        let added = client.add(attributes)
        return (added.status, added.result as? Data)
    }

    private func writeRecord(_ der: Data) throws {
        let updated = client.update(recordQuery(), [kSecValueData as String: der])
        guard updated == errSecItemNotFound else { return try check(updated, "update-certificate-record") }
        var record = recordQuery()
        record[kSecValueData as String] = der
        record[kSecAttrAccessible as String] = kSecAttrAccessibleAfterFirstUnlock
        try check(client.add(record).status, "add-certificate-record")
    }

    /// Removes only what `create` added.
    private func rollBack(keyRef: Data?, original: OSStatus) throws {
        var failure: OSStatus?
        if let keyRef {
            let status = client.delete(withPlatformKeychain([kSecValuePersistentRef as String: keyRef]))
            if status != errSecSuccess, status != errSecItemNotFound { failure = status }
        }
        let status = client.delete(recordQuery())
        if status != errSecSuccess, status != errSecItemNotFound { failure = status }
        if let failure { throw LANRemoteIdentityError.rollbackFailed(original: original, rollback: failure) }
    }

    /// Deletes the persisted identity and checks it is gone. Un-pairs every
    /// remote, so no screen calls this; tests use it with a pretend Keychain.
    func reset() throws {
        for query in [recordQuery(), keyQuery()] {
            let status = client.delete(query)
            if status != errSecItemNotFound { try check(status, "delete") }
        }
        guard try storedCertificate() == nil, try storedKeys().isEmpty else {
            throw LANRemoteIdentityError.persistentIdentityInconsistent
        }
    }

    // MARK: - Reading

    private func storedCertificate() throws -> Data? {
        var query = recordQuery()
        query[kSecReturnData as String] = true
        query[kSecMatchLimit as String] = kSecMatchLimitOne
        let (status, result) = client.copyMatching(query)
        if status == errSecItemNotFound { return nil }
        try check(status, "read-certificate-record")
        guard let data = result as? Data else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
        return data
    }

    private func storedKeys() throws -> [SecKey] {
        try keys(matching: keyQuery())
    }

    /// Every private key this app can see, tagged or not.
    private func allPrivateKeys() throws -> [SecKey] {
        try keys(matching: withPlatformKeychain([
            kSecClass as String: kSecClassKey,
            kSecAttrKeyClass as String: kSecAttrKeyClassPrivate
        ]))
    }

    private func keys(matching base: [String: Any]) throws -> [SecKey] {
        var query = base
        query[kSecReturnRef as String] = true
        query[kSecMatchLimit as String] = kSecMatchLimitAll
        let (status, result) = client.copyMatching(query)
        if status == errSecItemNotFound { return [] }
        try check(status, "read-key")
        guard let values = result as? [AnyObject] else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
        return try values.map { value in
            // An odd answer must stop the load, never read as "no key".
            guard CFGetTypeID(value) == SecKeyGetTypeID() else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
            return unsafeDowncast(value, to: SecKey.self)
        }
    }

    /// Certificate items left by an older version. Read for repair only; the
    /// public keys are compared in code, with no trust evaluation.
    private func storedCertificateItems() throws -> [Data] {
        let query = withPlatformKeychain([
            kSecClass as String: kSecClassCertificate,
            kSecReturnData as String: true,
            kSecMatchLimit as String: kSecMatchLimitAll
        ])
        let (status, result) = client.copyMatching(query)
        if status == errSecItemNotFound { return [] }
        try check(status, "read-certificates")
        return result as? [Data] ?? []
    }

    private func matchingKey(for der: Data, in keys: [SecKey]) -> SecKey? {
        guard let certificate = SecCertificateCreateWithData(nil, der as CFData),
              let publicKey = SecCertificateCopyKey(certificate),
              let wanted = SecKeyCopyExternalRepresentation(publicKey, nil) as Data? else { return nil }
        return keys.first { (try? LANRemoteIdentityFactory.publicKeyData(of: $0)) == wanted }
    }

    // MARK: - Queries

    private func recordQuery() -> [String: Any] {
        withPlatformKeychain([
            kSecClass as String: kSecClassGenericPassword,
            kSecAttrService as String: Self.certificateDERService,
            kSecAttrAccount as String: label
        ])
    }

    private func keyQuery() -> [String: Any] {
        withPlatformKeychain([
            kSecClass as String: kSecClassKey,
            kSecAttrKeyClass as String: kSecAttrKeyClassPrivate,
            kSecAttrApplicationTag as String: Data(label.utf8)
        ])
    }

    /// On a Mac, use the modern keychain only. An unsigned tool then gets an
    /// error instead of writing into the login keychain. No shipping Mac app
    /// uses this store (it is the Apple TV's).
    private func withPlatformKeychain(_ query: [String: Any]) -> [String: Any] {
        var query = query
        #if os(macOS)
        query[kSecUseDataProtectionKeychain as String] = true
        #endif
        return query
    }

    private func check(_ status: OSStatus, _ operation: String) throws {
        guard status == errSecSuccess else {
            throw LANRemoteIdentityError.keychainUnavailable(operation: operation, status: status)
        }
    }
}
