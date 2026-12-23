// Plan.swift
// RecoveryCore
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: Looks at a list of what is in a Keychain and says which things are
// provably leftover iHymns test items, which must never be touched, and which
// it cannot be sure about.
//
// DETAILED: Pure. It imports no Security framework and cannot delete anything.
// A name such as "iHymnsTV" on its own is never proof of ownership.
import Foundation

public struct KeyItem: Sendable, Equatable {
    public var ref: Data
    public var tag: String?
    public var label: String?
    public var isP256: Bool
    public var isPrivate: Bool
    /// SHA-1 of the public key: the Keychain's own "application label".
    public var publicKeyHash: Data?

    public init(ref: Data, tag: String?, label: String?, isP256: Bool, isPrivate: Bool, publicKeyHash: Data?) {
        self.ref = ref
        self.tag = tag
        self.label = label
        self.isP256 = isP256
        self.isPrivate = isPrivate
        self.publicKeyHash = publicKeyHash
    }
}

public struct CertificateItem: Sendable, Equatable {
    public var ref: Data
    public var der: Data
    public var publicKeyHash: Data?

    public init(ref: Data, der: Data, publicKeyHash: Data?) {
        self.ref = ref
        self.der = der
        self.publicKeyHash = publicKeyHash
    }
}

public struct PasswordItem: Sendable, Equatable {
    public var ref: Data
    public var service: String
    public var account: String
    /// Only read for the certificate-record service; public certificate bytes.
    public var certificateDER: Data?

    public init(ref: Data, service: String, account: String, certificateDER: Data?) {
        self.ref = ref
        self.service = service
        self.account = account
        self.certificateDER = certificateDER
    }
}

public struct Inventory: Sendable {
    public var keys: [KeyItem]
    public var certificates: [CertificateItem]
    public var passwords: [PasswordItem]
    /// Items the Keychain listed but would not let us read.
    public var unreadable: Int

    public init(keys: [KeyItem] = [], certificates: [CertificateItem] = [], passwords: [PasswordItem] = [], unreadable: Int = 0) {
        self.unreadable = unreadable
        self.keys = keys
        self.certificates = certificates
        self.passwords = passwords
    }
}

/// Declared in DELETION order: certificates go first and keys last, so a run
/// that stops half way never strands a certificate without its proof.
public enum ItemKind: String, Sendable, Codable, CaseIterable {
    case temporaryCertificate, temporaryCertificateRecord, testPassword, temporaryKey
}

/// One thing the plan would delete.
public struct Deletion: Sendable, Codable, Equatable {
    public var kind: ItemKind
    public var ref: Data
    public var name: String
}

public enum PersistentState: String, Sendable, Codable {
    case absent, complete, certificateRecordOnly, keyOnly, restorableFromCertificate, mismatched
}

public struct Plan: Sendable, Codable, Equatable {
    public var deletions: [Deletion]
    /// The app's long-lived identity: what was found. Never deleted.
    public var persistentIdentity: PersistentState
    public var protectedCount: Int
    /// Looks related but ownership is not proven. Never deleted.
    public var unproven: [String]
    public var unrelatedCount: Int
    public var unreadableCount: Int
}

public enum Planner {
    public static let persistentLabel = "app.ihymns.lanremote.identity.v1"
    public static let recordService = "app.ihymns.lanremote.identitycert"
    static let temporaryPrefix = "app.ihymns.lanremote."

    /// `app.ihymns.lanremote.<UUID>`, the label every throwaway identity used.
    public static func isTemporaryLabel(_ text: String) -> Bool {
        guard text.hasPrefix(temporaryPrefix) else { return false }
        return UUID(uuidString: String(text.dropFirst(temporaryPrefix.count))) != nil
    }

    public static func isTestService(_ service: String) -> Bool {
        for prefix in ["app.ihymns.lanremote.pairedRemotes.test.", "app.ihymns.lanremote.pairedTVs.test."]
        where service.hasPrefix(prefix) {
            return UUID(uuidString: String(service.dropFirst(prefix.count))) != nil
        }
        return false
    }

    public static func plan(_ inventory: Inventory) -> Plan {
        var deletions: [Deletion] = []
        var unproven: [String] = []
        var protected = 0
        var unrelated = 0

        // The long-lived identity first, so nothing below can claim its parts.
        let persistentKeys = inventory.keys.filter { $0.tag == persistentLabel || $0.label == persistentLabel }
        let persistentRecords = inventory.passwords.filter { $0.service == recordService && $0.account == persistentLabel }
        let persistentDER = Set(persistentRecords.compactMap(\.certificateDER))
        let persistentHashes = Set(persistentKeys.compactMap(\.publicKeyHash))
        let persistentCertificates = inventory.certificates.filter {
            persistentDER.contains($0.der) || ($0.publicKeyHash.map(persistentHashes.contains) ?? false)
        }
        protected = persistentKeys.count + persistentRecords.count + persistentCertificates.count
        let protectedRefs = Set(persistentKeys.map(\.ref) + persistentRecords.map(\.ref) + persistentCertificates.map(\.ref))

        var temporaryHashes = Set<Data>()
        for key in inventory.keys where !protectedRefs.contains(key.ref) {
            if let tag = key.tag, isTemporaryLabel(tag), key.label == tag, key.isP256 {
                deletions.append(Deletion(kind: .temporaryKey, ref: key.ref, name: tag))
                if let hash = key.publicKeyHash { temporaryHashes.insert(hash) }
            } else if (key.tag ?? "").hasPrefix("app.ihymns.") || (key.label ?? "").hasPrefix("app.ihymns.") || key.label == "iHymnsTV" {
                unproven.append("key labelled \(key.label ?? "(none)")")
            } else {
                unrelated += 1
            }
        }

        var temporaryDER = Set<Data>()
        for item in inventory.passwords where !protectedRefs.contains(item.ref) {
            if item.service == recordService, isTemporaryLabel(item.account),
               let der = item.certificateDER, CertificateShape.publicKeyPoint(of: der) != nil {
                deletions.append(Deletion(kind: .temporaryCertificateRecord, ref: item.ref, name: item.account))
                temporaryDER.insert(der)
            } else if isTestService(item.service) {
                deletions.append(Deletion(kind: .testPassword, ref: item.ref, name: item.service))
            } else if item.service == recordService, item.certificateDER == nil {
                unproven.append("certificate record that could not be read")
            } else if item.service.hasPrefix("app.ihymns.") {
                // Real pairings and sign-ins live here: left alone, not listed one by one.
                protected += 1
            } else {
                unrelated += 1
            }
        }

        for certificate in inventory.certificates where !protectedRefs.contains(certificate.ref) {
            let shaped = CertificateShape.publicKeyPoint(of: certificate.der) != nil
            if temporaryDER.contains(certificate.der)
                || (shaped && (certificate.publicKeyHash.map(temporaryHashes.contains) ?? false)) {
                deletions.append(Deletion(kind: .temporaryCertificate, ref: certificate.ref, name: SHA1.hex(certificate.der)))
            } else if shaped {
                unproven.append("certificate of the iHymns shape with no matching key")
            } else {
                unrelated += 1
            }
        }

        let order = ItemKind.allCases
        deletions = order.flatMap { kind in deletions.filter { $0.kind == kind } }

        return Plan(
            deletions: deletions,
            persistentIdentity: persistentState(
                keys: persistentKeys, records: persistentRecords, certificates: inventory.certificates
            ),
            protectedCount: protected, unproven: unproven, unrelatedCount: unrelated,
            unreadableCount: inventory.unreadable
        )
    }

    private static func persistentState(
        keys: [KeyItem], records: [PasswordItem], certificates: [CertificateItem]
    ) -> PersistentState {
        let privateKeys = keys.filter(\.isPrivate)
        if privateKeys.isEmpty { return records.isEmpty ? .absent : .certificateRecordOnly }
        let hashes = Set(privateKeys.compactMap(\.publicKeyHash))
        let fromCertificate = certificates.contains { $0.publicKeyHash.map(hashes.contains) ?? false }
        guard let der = records.first?.certificateDER else {
            return fromCertificate ? .restorableFromCertificate : .keyOnly
        }
        // The key hash of a certificate is the SHA-1 of its public key point.
        let recordHash = CertificateShape.publicKeyPoint(of: der).map(SHA1.hash)
        return recordHash.map(hashes.contains) ?? false ? .complete : .mismatched
    }
}
