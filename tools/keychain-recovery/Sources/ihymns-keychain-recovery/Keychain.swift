// Keychain.swift
// ihymns-keychain-recovery
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: Reads one keychain file, and (only when told to) deletes one exact
// item at a time.
//
// DETAILED: Never lists identities and never evaluates trust: with a thousand
// leftover items that is what overloads `trustd`. Never asks for key data or
// password data, apart from the certificate records, which hold public
// certificate bytes. The `SecKeychain*` calls are deprecated but public, and
// are the only way to limit this to one keychain file.
import Foundation
import RecoveryCore
import Security

struct KeychainFailure: Error, CustomStringConvertible {
    let operation: String
    let status: OSStatus
    var description: String {
        "\(operation) failed (\(status)): \(SecCopyErrorMessageString(status, nil) as String? ?? "unknown error")"
    }
}

struct Keychain {
    let file: SecKeychain

    init(path: String) throws {
        guard FileManager.default.fileExists(atPath: path) else { throw KeychainFailure(operation: "find \(path)", status: errSecNoSuchKeychain) }
        var keychain: SecKeychain?
        let status = SecKeychainOpen(path, &keychain)
        guard status == errSecSuccess, let keychain else { throw KeychainFailure(operation: "open", status: status) }
        file = keychain
    }

    private func list(_ itemClass: CFString, data: Bool) throws -> [[String: Any]] {
        var query: [String: Any] = [
            kSecClass as String: itemClass,
            kSecMatchSearchList as String: [file],
            kSecMatchLimit as String: kSecMatchLimitAll,
            kSecReturnAttributes as String: true,
            kSecReturnPersistentRef as String: true
        ]
        if data { query[kSecReturnData as String] = true }
        var result: CFTypeRef?
        let status = SecItemCopyMatching(query as CFDictionary, &result)
        if status == errSecItemNotFound { return [] }
        guard status == errSecSuccess, let items = result as? [[String: Any]] else {
            throw KeychainFailure(operation: "list \(itemClass)", status: status)
        }
        return items
    }

    /// Public certificate bytes held in one of our certificate records.
    private func recordData(ref: Data) -> Data? {
        let query: [String: Any] = [kSecValuePersistentRef as String: ref, kSecReturnData as String: true]
        var result: CFTypeRef?
        return SecItemCopyMatching(query as CFDictionary, &result) == errSecSuccess ? result as? Data : nil
    }

    func inventory() throws -> Inventory {
        var unreadable = 0
        let keys: [KeyItem] = try list(kSecClassKey, data: false).compactMap { item in
            guard let ref = item[kSecValuePersistentRef as String] as? Data else {
                unreadable += 1
                return nil
            }
            let tag = (item[kSecAttrApplicationTag as String] as? Data).flatMap { String(data: $0, encoding: .utf8) }
            let type = item[kSecAttrKeyType as String].map { "\($0)" }
            let keyClass = item[kSecAttrKeyClass as String].map { "\($0)" }
            return KeyItem(
                ref: ref, tag: tag, label: item[kSecAttrLabel as String] as? String,
                // The file keychain reports EC as 73 (CSSM) or the SecItem constant.
                isP256: (item[kSecAttrKeySizeInBits as String] as? Int) == 256
                    && (type == "73" || type == kSecAttrKeyTypeECSECPrimeRandom as String),
                isPrivate: keyClass == "1" || keyClass == kSecAttrKeyClassPrivate as String,
                publicKeyHash: item[kSecAttrApplicationLabel as String] as? Data
            )
        }
        let certificates: [CertificateItem] = try list(kSecClassCertificate, data: false).compactMap { item in
            guard let ref = item[kSecValuePersistentRef as String] as? Data, let der = recordData(ref: ref) else {
                unreadable += 1
                return nil
            }
            return CertificateItem(ref: ref, der: der, publicKeyHash: item[kSecAttrPublicKeyHash as String] as? Data)
        }
        let passwords: [PasswordItem] = try list(kSecClassGenericPassword, data: false).compactMap { item in
            guard let ref = item[kSecValuePersistentRef as String] as? Data else {
                unreadable += 1
                return nil
            }
            let service = item[kSecAttrService as String] as? String ?? ""
            return PasswordItem(
                ref: ref, service: service, account: item[kSecAttrAccount as String] as? String ?? "",
                certificateDER: service == Planner.recordService ? recordData(ref: ref) : nil
            )
        }
        return Inventory(keys: keys, certificates: certificates, passwords: passwords, unreadable: unreadable)
    }

    /// Is the item behind this reference still the one that was reviewed?
    private func stillMatches(_ deletion: Deletion) -> Bool {
        let query: [String: Any] = [
            kSecValuePersistentRef as String: deletion.ref,
            kSecReturnAttributes as String: true
        ]
        var result: CFTypeRef?
        guard SecItemCopyMatching(query as CFDictionary, &result) == errSecSuccess,
              let item = result as? [String: Any] else { return false }
        switch deletion.kind {
        case .temporaryKey:
            let tag = (item[kSecAttrApplicationTag as String] as? Data).flatMap { String(data: $0, encoding: .utf8) }
            return tag == deletion.name
        case .temporaryCertificateRecord:
            return item[kSecAttrService as String] as? String == Planner.recordService
                && item[kSecAttrAccount as String] as? String == deletion.name
        case .testPassword:
            return item[kSecAttrService as String] as? String == deletion.name
        case .temporaryCertificate:
            return recordData(ref: deletion.ref).map(SHA1.hex) == deletion.name
        }
    }

    /// Deletes exactly one item and proves it is gone.
    func delete(_ deletion: Deletion) throws {
        let itemClass: CFString
        switch deletion.kind {
        case .temporaryKey: itemClass = kSecClassKey
        case .temporaryCertificate: itemClass = kSecClassCertificate
        case .temporaryCertificateRecord, .testPassword: itemClass = kSecClassGenericPassword
        }
        guard stillMatches(deletion) else { throw KeychainFailure(operation: "re-check item", status: errSecInvalidItemRef) }
        let lookup: [String: Any] = [kSecValuePersistentRef as String: deletion.ref, kSecReturnRef as String: true]
        var item: CFTypeRef?
        let found = SecItemCopyMatching(lookup as CFDictionary, &item)
        guard found == errSecSuccess, let item else { throw KeychainFailure(operation: "re-find item", status: found) }
        let status = SecItemDelete([kSecClass as String: itemClass, kSecMatchItemList as String: [item]] as CFDictionary)
        guard status == errSecSuccess else { throw KeychainFailure(operation: "delete", status: status) }
        var again: CFTypeRef?
        let remaining = SecItemCopyMatching(lookup as CFDictionary, &again)
        guard remaining == errSecItemNotFound else { throw KeychainFailure(operation: "confirm deletion", status: remaining) }
    }
}
