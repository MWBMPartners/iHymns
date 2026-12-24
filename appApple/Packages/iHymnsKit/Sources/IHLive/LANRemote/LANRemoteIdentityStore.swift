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
            // Validate before deciding that a missing private key means replacement.
            let expired = try isExpired(record)
            if keys.isEmpty {
                Thread.sleep(forTimeInterval: 0.25)
                keys = try storedKeys()
            }
            let candidates = keys.isEmpty ? try allPrivateKeys() : keys
            if let key = try matchingKey(for: record, in: candidates) {
                if expired { return try renew(key, commonName: commonName, previous: record) }
                return (try LANRemoteIdentityFactory.assemble(certificateDER: record, privateKey: key), .loaded)
            }
            guard keys.isEmpty else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
            return try replaceRecord(commonName: commonName, previous: record)
        }
        if keys.isEmpty { return try create(commonName: commonName, mayRetry: mayRetry) }
        guard keys.count == 1, let key = keys.first else { throw LANRemoteIdentityError.persistentIdentityInconsistent }

        // Multiple matching legacy certificates can have different pins. Never
        // pick one according to the order in which the Keychain returned them.
        let matches = try Set(storedCertificateItems().filter { try matchingKey(for: $0, in: keys) != nil })
        guard matches.count <= 1 else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
        if let der = matches.first, try !isExpired(der) {
            let identity = try LANRemoteIdentityFactory.assemble(certificateDER: der, privateKey: key)
            try writeRecord(der, previous: nil)
            return (identity, .restoredCertificateRecord)
        }
        return try renew(key, commonName: commonName, previous: nil)
    }

    private func isExpired(_ der: Data) throws -> Bool {
        guard let cert = SecCertificateCreateWithData(nil, der as CFData),
              SecCertificateCopyKey(cert) != nil,
              let start = SecCertificateCopyNotValidBeforeDate(cert) as Date?,
              let end = SecCertificateCopyNotValidAfterDate(cert) as Date?,
              start < end, start <= Date() else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
        return end <= Date()
    }

    private func renew(_ key: SecKey, commonName: String, previous: Data?) throws -> (LANRemoteIdentity, Outcome) {
        let credential = try LANRemoteIdentityFactory.makeCredential(commonName: commonName, reusing: key)
        let identity = try LANRemoteIdentityFactory.assemble(certificateDER: credential.certificateDER, privateKey: key)
        try writeRecord(credential.certificateDER, previous: previous)
        return (identity, .replacedUnrecoverable)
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
        record[kSecReturnPersistentRef as String] = true
        let (recordStatus, result) = client.add(record)
        if recordStatus == errSecDuplicateItem, mayRetry { return try load(commonName: commonName, mayRetry: false) }
        try check(recordStatus, "add-certificate-record")

        guard let recordRef = result as? Data, !recordRef.isEmpty else {
            throw LANRemoteIdentityError.persistentIdentityInconsistent
        }
        let added = addKey(credential.privateKey)
        guard added.status == errSecSuccess else {
            try removeOwned(recordRef, original: added.status)
            throw LANRemoteIdentityError.keychainUnavailable(operation: "add-key", status: added.status)
        }
        // If the reference is missing, preserve both items for a fresh load.
        guard let keyRef = added.ref, !keyRef.isEmpty else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
        do {
            guard try storedCertificate() == credential.certificateDER,
                  try matchingKey(for: credential.certificateDER, in: try storedKeys()) != nil else {
                throw LANRemoteIdentityError.persistentIdentityInconsistent
            }
        } catch {
            try removeOwned(keyRef, original: errSecInternalComponent)
            try removeOwned(recordRef, original: errSecInternalComponent)
            throw error
        }
        return (identity, .created)
    }

    private func replaceRecord(commonName: String, previous: Data) throws -> (identity: LANRemoteIdentity, outcome: Outcome) {
        let credential = try LANRemoteIdentityFactory.makeCredential(commonName: commonName)
        let identity = try LANRemoteIdentityFactory.assemble(
            certificateDER: credential.certificateDER, privateKey: credential.privateKey
        )
        // Keep every crash boundary readable. Before adding the key there
        // is still a record-only state. After adding it there is a matching pair.
        try writeRecord(credential.certificateDER, previous: previous)
        let added = addKey(credential.privateKey)
        if added.status != errSecSuccess {
            // Never overwrite a pair that another writer completed meanwhile.
            guard try storedKeys().isEmpty else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
            try writeRecord(previous, previous: credential.certificateDER)
            try check(added.status, "add-key")
        }
        guard let ref = added.ref, !ref.isEmpty, try storedCertificate() == credential.certificateDER,
              try matchingKey(for: credential.certificateDER, in: storedKeys()) != nil else {
            throw LANRemoteIdentityError.persistentIdentityInconsistent
        }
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

    private func writeRecord(_ der: Data, previous: Data?) throws {
        if let previous {
            guard try storedCertificate() == previous else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
            try check(client.update(recordQuery(), [kSecValueData as String: der]), "update-certificate-record")
        } else {
            var record = recordQuery()
            record[kSecValueData as String] = der
            record[kSecAttrAccessible as String] = kSecAttrAccessibleAfterFirstUnlock
            try check(client.add(record).status, "add-certificate-record")
        }
        guard try storedCertificate() == der else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
    }

    /// Never use a broad service or tag query to undo an individual insertion.
    private func removeOwned(_ ref: Data, original: OSStatus) throws {
        let query = withPlatformKeychain([kSecValuePersistentRef as String: ref])
        let status = client.delete(query)
        guard status == errSecSuccess || status == errSecItemNotFound else {
            throw LANRemoteIdentityError.rollbackFailed(original: original, rollback: status)
        }
        let after = client.copyMatching(query).status
        guard after == errSecItemNotFound else {
            throw LANRemoteIdentityError.rollbackFailed(original: original, rollback: after == errSecSuccess ? errSecDuplicateItem : after)
        }
    }

    /// Deletes the persisted identity and checks it is gone. Un-pairs every
    /// remote, so no screen calls this; tests use it with a pretend Keychain.
    func reset() throws {
        Self.lock.lock()
        defer { Self.lock.unlock() }
        guard let der = try storedCertificate(), try matchingKey(for: der, in: storedKeys()) != nil,
              try storedKeys().count == 1 else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
        for query in [keyQuery(), recordQuery()] {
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
        guard let values = result as? [AnyObject], !values.isEmpty else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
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
        guard let values = result as? [Data], !values.isEmpty else {
            throw LANRemoteIdentityError.persistentIdentityInconsistent
        }
        return values
    }

    private func matchingKey(for der: Data, in keys: [SecKey]) throws -> SecKey? {
        guard let certificate = SecCertificateCreateWithData(nil, der as CFData),
              let publicKey = SecCertificateCopyKey(certificate),
              let wanted = SecKeyCopyExternalRepresentation(publicKey, nil) as Data? else {
            throw LANRemoteIdentityError.persistentIdentityInconsistent
        }
        let matches = try keys.filter { try LANRemoteIdentityFactory.publicKeyData(of: $0) == wanted }
        guard matches.count <= 1 else { throw LANRemoteIdentityError.persistentIdentityInconsistent }
        return matches.first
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
