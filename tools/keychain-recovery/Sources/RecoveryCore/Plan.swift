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

public struct KeyItem: Sendable, Codable, Equatable {
    public var ref: Data
    public var tag: String?
    public var label: String?
    public var isP256: Bool
    public var isPrivate: Bool
    /// SHA-1 of the public key: the Keychain's own "application label".
    public var publicKeyHash: Data?
    /// The uncompressed P-256 public point read from the key reference.
    public var publicKeyPoint: Data?
    /// Keep the bytes even if the application tag is not UTF-8.
    public var rawTag: Data?
    public var modified: Date?

    public init(ref: Data, tag: String?, label: String?, isP256: Bool, isPrivate: Bool, publicKeyHash: Data?,
                publicKeyPoint: Data? = nil, rawTag: Data? = nil, modified: Date? = nil) {
        self.ref = ref
        self.tag = tag
        self.label = label
        self.isP256 = isP256
        self.isPrivate = isPrivate
        self.publicKeyHash = publicKeyHash
        self.publicKeyPoint = publicKeyPoint
        self.rawTag = rawTag
        self.modified = modified
    }
}

public struct CertificateItem: Sendable, Codable, Equatable {
    public var ref: Data
    public var der: Data
    public var publicKeyHash: Data?
    public var publicKeyPoint: Data?
    public var modified: Date?

    public init(ref: Data, der: Data, publicKeyHash: Data?, publicKeyPoint: Data? = nil, modified: Date? = nil) {
        self.ref = ref
        self.der = der
        self.publicKeyHash = publicKeyHash
        self.publicKeyPoint = publicKeyPoint
        self.modified = modified
    }
}

public struct PasswordItem: Sendable, Codable, Equatable {
    public var ref: Data
    public var service: String
    public var account: String
    /// Only read for the certificate-record service; public certificate bytes.
    public var certificateDER: Data?
    /// Extracted independently of the test certificate format.
    public var publicKeyPoint: Data?
    /// Tracks changes to password items without reading their secrets.
    public var modified: Date?

    public init(ref: Data, service: String, account: String, certificateDER: Data?,
                publicKeyPoint: Data? = nil, modified: Date? = nil) {
        self.ref = ref
        self.service = service
        self.account = account
        self.certificateDER = certificateDER
        self.publicKeyPoint = publicKeyPoint
        self.modified = modified
    }
}

public struct Inventory: Sendable, Codable, Equatable {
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

    /// Persistent references must be nonempty and unique across the whole snapshot.
    var hasUniqueReferences: Bool {
        let refs = keys.map(\.ref) + certificates.map(\.ref) + passwords.map(\.ref)
        return refs.allSatisfy { !$0.isEmpty } && Set(refs).count == refs.count
    }

    /// The server can return rows in any order.
    public var ordered: Inventory {
        Inventory(
            keys: keys.sorted { $0.ref.lexicographicallyPrecedes($1.ref) },
            certificates: certificates.sorted { $0.ref.lexicographicallyPrecedes($1.ref) },
            passwords: passwords.sorted { $0.ref.lexicographicallyPrecedes($1.ref) },
            unreadable: unreadable
        )
    }

    /// The only change an approved deletion may make to the observed inventory.
    func removing(_ deletion: Deletion) -> Inventory {
        var next = self
        switch deletion.kind {
        case .temporaryKey: next.keys.removeAll { $0.ref == deletion.ref }
        case .temporaryCertificate: next.certificates.removeAll { $0.ref == deletion.ref }
        case .temporaryCertificateRecord, .testPassword: next.passwords.removeAll { $0.ref == deletion.ref }
        }
        return next
    }
}

/// Keep test records until last so an interruption leaves proof for surviving keys.
public enum ItemKind: String, Sendable, Codable, CaseIterable {
    case temporaryCertificate, temporaryKey, temporaryCertificateRecord, testPassword
}

/// One thing the plan would delete.
public struct Deletion: Sendable, Codable, Equatable {
    public var kind: ItemKind
    public var ref: Data
    public var name: String
}

public enum PersistentState: String, Sendable, Codable {
    case absent, complete, certificateRecordOnly, keyOnly, restorableFromCertificate, mismatched, uncertain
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
    public var blocked: Bool
}

public enum Planner {
    public static let persistentLabel = "app.ihymns.lanremote.identity.v1"
    public static let recordService = "app.ihymns.lanremote.identitycert"
    static let temporaryPrefix = "app.ihymns.lanremote."

    /// `app.ihymns.lanremote.<UUID>`, the label every throwaway identity used.
    public static func isTemporaryLabel(_ text: String) -> Bool {
        guard text.hasPrefix(temporaryPrefix) else { return false }
        return isUUIDSuffix(text.dropFirst(temporaryPrefix.count))
    }

    public static func isTestService(_ service: String) -> Bool {
        for prefix in ["app.ihymns.lanremote.pairedRemotes.test.", "app.ihymns.lanremote.pairedTVs.test."]
        where service.hasPrefix(prefix) {
            return isUUIDSuffix(service.dropFirst(prefix.count))
        }
        return false
    }

    private static func isUUIDSuffix(_ suffix: Substring) -> Bool {
        guard suffix.utf8.count == 36, suffix.utf8.allSatisfy({ $0 < 128 }),
              let uuid = UUID(uuidString: String(suffix)) else { return false }
        return suffix.uppercased() == uuid.uuidString
    }

    public static func plan(_ inventory: Inventory) -> Plan {
        let inventory = inventory.ordered
        var result = Plan(deletions: [], persistentIdentity: .absent, protectedCount: 0,
                          unproven: [], unrelatedCount: 0, unreadableCount: inventory.unreadable, blocked: false)
        let records = inventory.passwords.filter { $0.service == recordService }
        let productionRecords = records.filter { !isTemporaryLabel($0.account) }
        let productionRecord = productionRecords.first { $0.account == persistentLabel }
        let namedKeys = inventory.keys.filter { $0.tag == persistentLabel || $0.label == persistentLabel }

        // A missing point leaves a possible production association unresolved.
        let badRecords = records.contains { $0.certificateDER?.isEmpty != false || !validPoint($0.publicKeyPoint) }
        let badKeys = inventory.keys.contains {
            ($0.isP256 || $0.tag == persistentLabel || $0.label == persistentLabel)
                && (!validPoint($0.publicKeyPoint) || !matchesHash($0.publicKeyPoint, $0.publicKeyHash))
        }
        let badCertificates = inventory.certificates.contains { certificate in
            let shapedPoint = CertificateShape.publicKeyPoint(of: certificate.der)
            return certificate.der.isEmpty || (shapedPoint != nil && shapedPoint != certificate.publicKeyPoint)
                || (certificate.publicKeyPoint != nil
                    && (!validPoint(certificate.publicKeyPoint)
                        || !matchesHash(certificate.publicKeyPoint, certificate.publicKeyHash)))
        }
        let namedPoints = Set(namedKeys.compactMap(\.publicKeyPoint))
        let productionPoint = productionRecord?.publicKeyPoint
        let conflictingIdentity = productionPoint.map {
            !namedPoints.isEmpty && namedPoints != Set([$0])
        } ?? false
        if inventory.unreadable != 0 || !inventory.hasUniqueReferences || badRecords || badKeys
            || badCertificates || conflictingIdentity || namedPoints.count > 1
            || productionRecords.filter({ $0.account == persistentLabel }).count > 1 {
            result.blocked = true
            result.persistentIdentity = .uncertain
            result.unproven = ["An incomplete or inconsistent inventory prevents safe deletion."]
            return result
        }

        // Protect both private and public keys and all certificates for a production point.
        let protectedPoints = namedPoints.union(productionRecords.compactMap(\.publicKeyPoint))
        let protectedKeys = inventory.keys.filter {
            protectedPoints.contains($0.publicKeyPoint ?? Data())
        }
        let protectedCertificates = inventory.certificates.filter {
            protectedPoints.contains($0.publicKeyPoint ?? Data())
        }
        let persistentPoints = namedPoints.union([productionPoint].compactMap { $0 })
        let persistentPrivateKeys = protectedKeys.filter {
            $0.isPrivate && persistentPoints.contains($0.publicKeyPoint ?? Data())
        }
        if productionRecord != nil {
            result.persistentIdentity = persistentPrivateKeys.isEmpty ? .certificateRecordOnly : .complete
        } else if !persistentPrivateKeys.isEmpty {
            let hasCertificate = protectedCertificates.contains {
                persistentPoints.contains($0.publicKeyPoint ?? Data())
            }
            result.persistentIdentity = hasCertificate ? .restorableFromCertificate : .keyOnly
        } else if !namedKeys.isEmpty {
            result.persistentIdentity = .mismatched
        }
        let protectedRefs = Set(protectedKeys.map(\.ref) + protectedCertificates.map(\.ref) + productionRecords.map(\.ref))
        result.protectedCount = protectedRefs.count

        let keysByPoint = Dictionary(grouping: inventory.keys, by: \.publicKeyPoint)
        let keysByTag = Dictionary(grouping: inventory.keys, by: \.tag)
        let certificatesByPoint = Dictionary(grouping: inventory.certificates, by: \.publicKeyPoint)
        let recordsByPoint = Dictionary(grouping: records, by: \.publicKeyPoint)
        let recordsByAccount = Dictionary(grouping: records, by: \.account)
        let testPasswordsByService = Dictionary(grouping: inventory.passwords.filter { isTestService($0.service) }, by: \.service)

        // Require a temporary record and an independently matching key. An orphan
        // name, a certificate shape, and a Keychain SHA-1 label cannot authorize deletion.
        for record in records where !protectedRefs.contains(record.ref) {
            guard let der = record.certificateDER, let point = record.publicKeyPoint,
                  CertificateShape.publicKeyPoint(of: der) == point,
                  recordsByPoint[point]?.count == 1, recordsByAccount[record.account]?.count == 1,
                  let keys = keysByPoint[point], keys.contains(where: \.isPrivate),
                  keys.filter(\.isPrivate).count == 1, keys.filter({ !$0.isPrivate }).count <= 1,
                  keysByTag[record.account]?.count == keys.count,
                  keys.allSatisfy({ $0.isP256 && $0.tag == record.account && $0.label == record.account }),
                  isTemporaryLabel(record.account) else { continue }
            let certificates = certificatesByPoint[point] ?? []
            // Another certificate using that key may belong to another identity.
            guard certificates.allSatisfy({ $0.der == der }) else { continue }
            result.deletions += certificates.map {
                Deletion(kind: .temporaryCertificate, ref: $0.ref, name: record.account)
            }
            result.deletions += keys.map {
                Deletion(kind: .temporaryKey, ref: $0.ref, name: record.account)
            }
            result.deletions.append(Deletion(kind: .temporaryCertificateRecord, ref: record.ref, name: record.account))
        }
        for passwords in testPasswordsByService.values {
            let accounts = Dictionary(grouping: passwords, by: \.account)
            for item in passwords where isFingerprint(item.account) && item.modified != nil && accounts[item.account]?.count == 1 {
                result.deletions.append(Deletion(kind: .testPassword, ref: item.ref, name: item.service))
            }
        }

        let deletionRefs = Set(result.deletions.map(\.ref))
        for key in inventory.keys where !protectedRefs.contains(key.ref) && !deletionRefs.contains(key.ref) {
            if (key.tag ?? "").hasPrefix("app.ihymns.") || (key.label ?? "").hasPrefix("app.ihymns.")
                || key.label == "iHymnsTV" {
                result.unproven.append("Key without independent test ownership evidence.")
            } else {
                result.unrelatedCount += 1
            }
        }
        for item in inventory.passwords where !protectedRefs.contains(item.ref) && !deletionRefs.contains(item.ref) {
            if item.service == recordService || isTestService(item.service) {
                result.unproven.append("Certificate or pairing record without independent test ownership evidence.")
            } else if item.service.hasPrefix("app.ihymns.") {
                result.protectedCount += 1
            } else {
                result.unrelatedCount += 1
            }
        }
        for certificate in inventory.certificates where !protectedRefs.contains(certificate.ref)
            && !deletionRefs.contains(certificate.ref) {
            if CertificateShape.publicKeyPoint(of: certificate.der) != nil {
                result.unproven.append("Certificate without independent test ownership evidence.")
            } else {
                result.unrelatedCount += 1
            }
        }

        result.deletions = ItemKind.allCases.flatMap { kind in
            result.deletions.filter { $0.kind == kind }.sorted { $0.ref.lexicographicallyPrecedes($1.ref) }
        }
        return result
    }

    /// A complete uncompressed P-256 point as returned by Security.
    static func validPoint(_ point: Data?) -> Bool { point?.count == 65 && point?.first == 4 }

    /// Treat a contradictory Keychain label as uncertainty. The label never authorizes deletion.
    private static func matchesHash(_ point: Data?, _ hash: Data?) -> Bool {
        guard let hash else { return true }
        return point.map(SHA1.hash) == hash
    }

    /// Both historical pairing stores used a lowercase SHA-256 hash for the account.
    private static func isFingerprint(_ account: String) -> Bool {
        account.utf8.count == 64 && account.utf8.allSatisfy { (48...57).contains($0) || (97...102).contains($0) }
    }
}
