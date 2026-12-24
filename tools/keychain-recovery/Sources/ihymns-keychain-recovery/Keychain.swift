// Keychain.swift
// ihymns-keychain-recovery
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// Reads one macOS file Keychain. The only deletion path rechecks the file
// and the exact item and then proves the persistent reference is absent.
// No trust evaluation, identity enumeration or private key export takes place.
import Darwin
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

/// Holds the original file open, so its inode cannot be recycled during this run.
final class Keychain {
    private let file: SecKeychain
    private let descriptor: Int32
    let identity: KeychainIdentity

    init(path: String) throws {
        let path = URL(fileURLWithPath: path).resolvingSymlinksInPath().path
        let fd = Darwin.open(path, O_RDONLY | O_CLOEXEC | O_NOFOLLOW | O_NONBLOCK)
        guard fd >= 0 else { throw KeychainFailure(operation: "open file", status: errSecNoSuchKeychain) }
        do {
            let identity = try Self.fileIdentity(path: path, descriptor: fd)
            var opened: SecKeychain?
            let status = SecKeychainOpen(path, &opened)
            guard status == errSecSuccess else { throw KeychainFailure(operation: "open Keychain", status: status) }
            guard let opened else { throw KeychainFailure(operation: "open Keychain", status: errSecDecode) }
            try Self.checkFile(opened, descriptor: fd, identity: identity)
            self.file = opened
            self.descriptor = fd
            self.identity = identity
        } catch {
            _ = Darwin.close(fd)
            throw error
        }
    }

    deinit { _ = Darwin.close(descriptor) }

    /// Compare the named file with the open descriptor and include the volume and birth time.
    private static func fileIdentity(path: String, descriptor: Int32) throws -> KeychainIdentity {
        var held = stat()
        var named = stat()
        guard fstat(descriptor, &held) == 0, lstat(path, &named) == 0,
              (held.st_mode & mode_t(S_IFMT)) == mode_t(S_IFREG),
              (named.st_mode & mode_t(S_IFMT)) == mode_t(S_IFREG),
              named.st_dev == held.st_dev, named.st_ino == held.st_ino,
              named.st_birthtimespec.tv_sec == held.st_birthtimespec.tv_sec,
              named.st_birthtimespec.tv_nsec == held.st_birthtimespec.tv_nsec,
              let volume = try URL(fileURLWithPath: path).resourceValues(forKeys: [.volumeUUIDStringKey]).volumeUUIDString
        else { throw ExecutionError.changedKeychain }
        return KeychainIdentity(
            path: path, volume: volume, device: Int32(held.st_dev), inode: UInt64(held.st_ino),
            birthSeconds: Int64(held.st_birthtimespec.tv_sec), birthNanoseconds: Int64(held.st_birthtimespec.tv_nsec)
        )
    }

    /// Security must report the same file and the Keychain must already be unlocked.
    private static func checkFile(_ file: SecKeychain, descriptor: Int32, identity: KeychainIdentity) throws {
        var buffer = [CChar](repeating: 0, count: Int(PATH_MAX) + 1)
        var length = UInt32(buffer.count)
        let pathStatus: OSStatus = buffer.withUnsafeMutableBufferPointer {
            guard let start = $0.baseAddress else { return errSecParam }
            return SecKeychainGetPath(file, &length, start)
        }
        guard pathStatus == errSecSuccess, let end = buffer.firstIndex(of: 0),
              let reported = String(bytes: buffer.prefix(end).map { UInt8(bitPattern: $0) }, encoding: .utf8),
              URL(fileURLWithPath: reported).resolvingSymlinksInPath().path == identity.path,
              try fileIdentity(path: identity.path, descriptor: descriptor) == identity else {
            throw ExecutionError.changedKeychain
        }
        var flags: SecKeychainStatus = 0
        let status = SecKeychainGetStatus(file, &flags)
        guard status == errSecSuccess else { throw KeychainFailure(operation: "read Keychain status", status: status) }
        guard flags & SecKeychainStatus(kSecUnlockStateStatus) != 0 else {
            throw KeychainFailure(operation: "Keychain is locked", status: errSecInteractionNotAllowed)
        }
    }

    /// All operations name both the item class and the single file search list.
    private func query(_ itemClass: CFString, ref: Data? = nil) -> [String: Any] {
        var query: [String: Any] = [kSecClass as String: itemClass, kSecMatchSearchList as String: [file]]
        if let ref { query[kSecValuePersistentRef as String] = ref }
        return query
    }

    /// Rejects unexpected successful responses rather than reading them as an empty list.
    private func list(_ itemClass: CFString, object: Bool) throws -> [[String: Any]] {
        var query = query(itemClass)
        query[kSecMatchLimit as String] = kSecMatchLimitAll
        query[kSecReturnAttributes as String] = true
        query[kSecReturnPersistentRef as String] = true
        if object { query[kSecReturnRef as String] = true }
        var result: CFTypeRef?
        let status = SecItemCopyMatching(query as CFDictionary, &result)
        if status == errSecItemNotFound { return [] }
        guard status == errSecSuccess else { throw KeychainFailure(operation: "list \(itemClass)", status: status) }
        guard let items = result as? [[String: Any]], !items.isEmpty else {
            throw KeychainFailure(operation: "decode \(itemClass) inventory", status: errSecDecode)
        }
        return items
    }

    /// Only called for certificate records, whose values contain public certificate bytes.
    private func recordData(ref: Data) -> Data? {
        var query = query(kSecClassGenericPassword, ref: ref)
        query[kSecReturnData as String] = true
        var result: CFTypeRef?
        return SecItemCopyMatching(query as CFDictionary, &result) == errSecSuccess ? result as? Data : nil
    }

    /// Read an uncompressed P-256 public point without exporting private key bytes.
    private func isP256(_ key: SecKey) -> Bool {
        guard let attributes = SecKeyCopyAttributes(key) as? [String: Any],
              let type = attributes[kSecAttrKeyType as String] else { return false }
        return attributes[kSecAttrKeySizeInBits as String] as? Int == 256
            && ("\(type)" == "73" || "\(type)" == kSecAttrKeyTypeECSECPrimeRandom as String)
    }

    private func publicPoint(_ key: SecKey) -> Data? {
        guard let point = SecKeyCopyExternalRepresentation(key, nil) as Data?,
              point.count == 65, point.first == 4 else { return nil }
        return point
    }

    /// Read tag, label, key class and the full point for P-256 keys.
    private func keyItem(_ item: [String: Any]) -> KeyItem? {
        guard let ref = item[kSecValuePersistentRef as String] as? Data,
              let object = item[kSecValueRef as String] as AnyObject?, CFGetTypeID(object) == SecKeyGetTypeID(),
              let keyClass = item[kSecAttrKeyClass as String], let keyType = item[kSecAttrKeyType as String],
              let size = item[kSecAttrKeySizeInBits as String] as? Int, size > 0 else { return nil }
        let key = unsafeDowncast(object, to: SecKey.self)
        let p256 = size == 256 && ("\(keyType)" == "73" || "\(keyType)" == kSecAttrKeyTypeECSECPrimeRandom as String)
        let privateKey = "\(keyClass)" == "1" || "\(keyClass)" == kSecAttrKeyClassPrivate as String
        let publicKey = "\(keyClass)" == "0" || "\(keyClass)" == kSecAttrKeyClassPublic as String
        var point: Data?
        if p256 || isP256(key) {
            guard p256, privateKey || publicKey, let publicPart = privateKey ? SecKeyCopyPublicKey(key) : key,
                  let extracted = publicPoint(publicPart) else { return nil }
            point = extracted
        }
        let tag = item[kSecAttrApplicationTag as String] as? Data
        return KeyItem(
            ref: ref, tag: tag.flatMap { String(data: $0, encoding: .utf8) }, label: item[kSecAttrLabel as String] as? String,
            isP256: p256, isPrivate: privateKey, publicKeyHash: item[kSecAttrApplicationLabel as String] as? Data,
            publicKeyPoint: point, rawTag: tag, modified: item[kSecAttrModificationDate as String] as? Date
        )
    }

    /// Read certificate bytes and public keys from references, without asking Security for trust.
    private func certificateItem(_ item: [String: Any]) -> CertificateItem? {
        guard let ref = item[kSecValuePersistentRef as String] as? Data,
              let object = item[kSecValueRef as String] as AnyObject?, CFGetTypeID(object) == SecCertificateGetTypeID()
        else { return nil }
        let certificate = unsafeDowncast(object, to: SecCertificate.self)
        guard let publicKey = SecCertificateCopyKey(certificate) else { return nil }
        let der = SecCertificateCopyData(certificate) as Data
        let p256 = isP256(publicKey)
        let point = p256 ? publicPoint(publicKey) : nil
        guard !p256 || point != nil else { return nil }
        return CertificateItem(ref: ref, der: der, publicKeyHash: item[kSecAttrPublicKeyHash as String] as? Data,
                               publicKeyPoint: point, modified: item[kSecAttrModificationDate as String] as? Date)
    }

    /// Read attributes for passwords and the public certificate for the one known record service.
    private func passwordItem(_ item: [String: Any]) -> PasswordItem? {
        guard let ref = item[kSecValuePersistentRef as String] as? Data,
              let service = item[kSecAttrService as String] as? String,
              let account = item[kSecAttrAccount as String] as? String else { return nil }
        let der = service == Planner.recordService ? recordData(ref: ref) : nil
        let point = der.flatMap { SecCertificateCreateWithData(nil, $0 as CFData) }
            .flatMap { SecCertificateCopyKey($0) }
            .flatMap { isP256($0) ? publicPoint($0) : nil }
        return PasswordItem(ref: ref, service: service, account: account, certificateDER: der,
                            publicKeyPoint: point, modified: item[kSecAttrModificationDate as String] as? Date)
    }

    /// A single unexamined row prevents execution. The dry run can still report the reason.
    func snapshot() throws -> (identity: KeychainIdentity, inventory: Inventory) {
        try Self.checkFile(file, descriptor: descriptor, identity: identity)
        let keyRows = try list(kSecClassKey, object: true)
        let certificateRows = try list(kSecClassCertificate, object: true)
        let passwordRows = try list(kSecClassGenericPassword, object: false)
        let keys = keyRows.compactMap(keyItem)
        let certificates = certificateRows.compactMap(certificateItem)
        let passwords = passwordRows.compactMap(passwordItem)
        let unreadable = keyRows.count + certificateRows.count + passwordRows.count
            - keys.count - certificates.count - passwords.count
        try Self.checkFile(file, descriptor: descriptor, identity: identity)
        return (identity, Inventory(keys: keys, certificates: certificates, passwords: passwords, unreadable: unreadable))
    }

    /// Re-read the exact reference and compare the same ownership fields used in the inventory.
    func delete(_ target: Deletion, expected: Inventory) throws {
        let type: (itemClass: CFString, objectType: CFTypeID)
        switch target.kind {
        case .temporaryKey: type = (kSecClassKey, SecKeyGetTypeID())
        case .temporaryCertificate: type = (kSecClassCertificate, SecCertificateGetTypeID())
        case .temporaryCertificateRecord, .testPassword:
            type = (kSecClassGenericPassword, SecKeychainItemGetTypeID())
        }
        try Self.checkFile(file, descriptor: descriptor, identity: identity)
        var lookup = query(type.itemClass, ref: target.ref)
        lookup[kSecMatchLimit as String] = kSecMatchLimitOne
        lookup[kSecReturnAttributes as String] = true
        lookup[kSecReturnPersistentRef as String] = true
        lookup[kSecReturnRef as String] = true
        var response: CFTypeRef?
        let found = SecItemCopyMatching(lookup as CFDictionary, &response)
        guard found == errSecSuccess else { throw KeychainFailure(operation: "re-find target", status: found) }
        guard let row = response as? [String: Any], row[kSecValuePersistentRef as String] as? Data == target.ref,
              let object = row[kSecValueRef as String] as AnyObject?, CFGetTypeID(object) == type.objectType else {
            throw KeychainFailure(operation: "decode deletion target", status: errSecDecode)
        }

        let matches: Bool
        switch target.kind {
        case .temporaryKey:
            matches = keyItem(row).map { expected.keys.contains($0) } ?? false
        case .temporaryCertificate:
            matches = certificateItem(row).map { expected.certificates.contains($0) } ?? false
        case .temporaryCertificateRecord, .testPassword:
            matches = passwordItem(row).map { expected.passwords.contains($0) } ?? false
        }
        guard matches else { throw ExecutionError.changedInventory }

        try Self.checkFile(file, descriptor: descriptor, identity: identity)
        // Keep both exact selectors on the file-scoped delete. Never delete by label or service.
        var removal = query(type.itemClass, ref: target.ref)
        removal[kSecMatchItemList as String] = [object]
        switch target.kind {
        case .temporaryKey:
            removal[kSecAttrApplicationTag as String] = row[kSecAttrApplicationTag as String]
            removal[kSecAttrLabel as String] = row[kSecAttrLabel as String]
        case .temporaryCertificateRecord, .testPassword:
            removal[kSecAttrService as String] = row[kSecAttrService as String]
            removal[kSecAttrAccount as String] = row[kSecAttrAccount as String]
        case .temporaryCertificate:
            break
        }
        let status = SecItemDelete(removal as CFDictionary)
        guard status == errSecSuccess else { throw KeychainFailure(operation: "delete target", status: status) }

        try Self.checkFile(file, descriptor: descriptor, identity: identity)
        var remaining: CFTypeRef?
        let absence = SecItemCopyMatching(lookup as CFDictionary, &remaining)
        guard absence == errSecItemNotFound else {
            let status = absence == errSecSuccess ? errSecDuplicateItem : absence
            throw KeychainFailure(operation: "verify target absence", status: status)
        }
    }
}
