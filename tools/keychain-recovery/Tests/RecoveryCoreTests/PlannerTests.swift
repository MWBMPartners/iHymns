// PlannerTests.swift
// RecoveryCoreTests
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// Made-up inventories only; no Keychain is involved.
import Foundation
import Testing
@testable import RecoveryCore

private func tlv(_ tag: UInt8, _ content: [UInt8]) -> [UInt8] {
    var out: [UInt8] = [tag]
    if content.count < 0x80 {
        out.append(UInt8(content.count))
    } else if content.count < 0x100 {
        out += [0x81, UInt8(content.count)]
    } else {
        out += [0x82, UInt8(content.count >> 8), UInt8(content.count & 0xFF)]
    }
    return out + content
}

private let sigAlg: [UInt8] = [0x06, 0x08, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x04, 0x03, 0x02]
private let keyAlg: [UInt8] = [0x06, 0x07, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x02, 0x01,
                              0x06, 0x08, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x03, 0x01, 0x07]

/// A certificate of our shape whose public point is filled with `seed`.
private func certificate(seed: UInt8, extensions: Bool = false) -> (der: Data, hash: Data, point: Data) {
    let point: [UInt8] = [0x04] + [UInt8](repeating: seed, count: 64)
    let name = tlv(0x30, tlv(0x31, tlv(0x30, [0x06, 0x03, 0x55, 0x04, 0x03] + tlv(0x0C, Array("iHymnsTV".utf8)))))
    let dates = tlv(0x17, Array("261223000000Z".utf8)) + tlv(0x17, Array("271223000000Z".utf8))
    var fields = tlv(0x02, [seed]) + tlv(0x30, sigAlg) + name + tlv(0x30, dates) + name
    fields += tlv(0x30, tlv(0x30, keyAlg) + tlv(0x03, [0x00] + point))
    if extensions { fields += tlv(0xA3, [0x05, 0x00]) }
    let signature = tlv(0x30, tlv(0x02, [seed]) + tlv(0x02, [seed]))
    let der = tlv(0x30, tlv(0x30, fields) + tlv(0x30, sigAlg) + tlv(0x03, [0x00] + signature))
    return (Data(der), SHA1.hash(Data(point)), Data(point))
}

private func key(_ label: String, point: Data, ref: String) -> KeyItem {
    KeyItem(ref: Data(ref.utf8), tag: label, label: label, isP256: true, isPrivate: true,
            publicKeyHash: SHA1.hash(point), publicKeyPoint: point)
}

private func temporary() -> String { "app.ihymns.lanremote.\(UUID().uuidString)" }

/// A temporary identity with matching independent evidence on both sides.
private func temporaryIdentity() -> Inventory {
    let cert = certificate(seed: 3)
    let name = temporary()
    return Inventory(
        keys: [key(name, point: cert.point, ref: "k")],
        certificates: [CertificateItem(ref: Data("c".utf8), der: cert.der, publicKeyHash: cert.hash, publicKeyPoint: cert.point)],
        passwords: [PasswordItem(ref: Data("r".utf8), service: Planner.recordService, account: name,
                                 certificateDER: cert.der, publicKeyPoint: cert.point)]
    )
}

@Suite("Recovery plan")
struct PlannerTests {
    @Test("a thousand keys with only suggestive names stay untouched")
    func manyOrphanKeys() {
        let point = certificate(seed: 1).point
        let keys = (0..<1000).map { key(temporary(), point: point, ref: "k\($0)") }
        let plan = Planner.plan(Inventory(keys: keys))
        #expect(plan.deletions.isEmpty)
        #expect(!plan.blocked)
        #expect(plan.unproven.count == 1000)
    }

    @Test("the long-lived identity is never planned, whatever state it is in")
    func persistentProtected() {
        let cert = certificate(seed: 7)
        let record = PasswordItem(
            ref: Data("r".utf8), service: Planner.recordService, account: Planner.persistentLabel,
            certificateDER: cert.der, publicKeyPoint: cert.point
        )
        let inventory = Inventory(
            keys: [key(Planner.persistentLabel, point: cert.point, ref: "k")],
            certificates: [CertificateItem(ref: Data("c".utf8), der: cert.der, publicKeyHash: cert.hash, publicKeyPoint: cert.point)],
            passwords: [record]
        )
        let plan = Planner.plan(inventory)
        #expect(plan.deletions.isEmpty)
        #expect(plan.persistentIdentity == .complete)
        #expect(plan.protectedCount == 3)
        #expect(Planner.plan(Inventory(keys: inventory.keys)).persistentIdentity == .keyOnly)
        #expect(Planner.plan(Inventory(passwords: [record])).persistentIdentity == .certificateRecordOnly)
    }

    @Test("a name is never proof: a certificate with no matching key, or another shape, is left alone")
    func nameIsNotProof() {
        let orphan = certificate(seed: 1)
        let other = certificate(seed: 2, extensions: true)
        let plan = Planner.plan(Inventory(certificates: [
            CertificateItem(ref: Data("a".utf8), der: orphan.der, publicKeyHash: orphan.hash, publicKeyPoint: orphan.point),
            CertificateItem(ref: Data("b".utf8), der: other.der, publicKeyHash: other.hash, publicKeyPoint: other.point)
        ]))
        #expect(plan.deletions.isEmpty)
        #expect(plan.unproven.count == 1)
        #expect(plan.unrelatedCount == 1)
    }

    @Test("a matched temporary record and key authorize only their exact certificate")
    func certificateWithKey() {
        var inventory = temporaryIdentity()
        #expect(Planner.plan(inventory).deletions.map(\.kind) == [.temporaryCertificate, .temporaryKey, .temporaryCertificateRecord])
        #expect(Planner.plan(Inventory(keys: inventory.keys, certificates: inventory.certificates)).deletions.isEmpty)
        inventory.certificates.removeAll()
        #expect(Planner.plan(inventory).deletions.map(\.kind) == [.temporaryKey, .temporaryCertificateRecord])
        inventory.keys.removeAll()
        #expect(Planner.plan(inventory).deletions.isEmpty)
    }

    @Test("a legacy production record protects its full public point, even outside the test DER format")
    func legacyProductionKey() {
        var inventory = temporaryIdentity()
        let legacy = certificate(seed: 3, extensions: true)
        var publicKey = inventory.keys[0]
        publicKey.ref = Data("public".utf8)
        publicKey.tag = nil
        publicKey.label = "Legacy public key"
        publicKey.isPrivate = false
        inventory.keys.append(publicKey)
        inventory.passwords.append(PasswordItem(ref: Data("production".utf8), service: Planner.recordService,
                                                account: Planner.persistentLabel, certificateDER: legacy.der,
                                                publicKeyPoint: legacy.point))
        let plan = Planner.plan(inventory)
        #expect(plan.deletions.isEmpty)
        #expect(plan.persistentIdentity == .complete)
        #expect(plan.protectedCount == 4)
        #expect(!plan.blocked)
    }

    @Test("an unreadable or malformed production record blocks every deletion")
    func unreadableProductionRecord() {
        for der in [nil, Data([0x30, 0xff])] {
            var inventory = temporaryIdentity()
            inventory.passwords.append(PasswordItem(ref: Data("production".utf8), service: Planner.recordService,
                                                    account: Planner.persistentLabel, certificateDER: der))
            let plan = Planner.plan(inventory)
            #expect(plan.deletions.isEmpty)
            #expect(plan.blocked)
            #expect(plan.persistentIdentity == .uncertain)
        }
    }

    @Test("duplicate references and unreadable rows block execution")
    func incompleteInventory() {
        var inventory = temporaryIdentity()
        inventory.unreadable = 1
        #expect(Planner.plan(inventory).blocked)
        inventory.unreadable = 0
        inventory.certificates[0].ref = inventory.keys[0].ref
        #expect(Planner.plan(inventory).blocked)
    }

    @Test("another certificate or key using the same point makes ownership ambiguous")
    func ambiguousAssociation() {
        var inventory = temporaryIdentity()
        let legacy = certificate(seed: 3, extensions: true)
        inventory.certificates.append(CertificateItem(ref: Data("another".utf8), der: legacy.der,
                                                      publicKeyHash: legacy.hash, publicKeyPoint: legacy.point))
        #expect(Planner.plan(inventory).deletions.isEmpty)
        inventory.certificates.removeLast()
        inventory.keys.append(key("com.example.other", point: legacy.point, ref: "another"))
        #expect(Planner.plan(inventory).deletions.isEmpty)
    }

    @Test("unrelated keys and passwords, and real pairings and sign-ins, are never planned")
    func unrelatedUntouched() {
        let plan = Planner.plan(Inventory(
            keys: [
                key("com.example.app", point: certificate(seed: 1).point, ref: "1"),
                key("app.ihymns.lanremote.not-a-uuid", point: certificate(seed: 2).point, ref: "2")
            ],
            passwords: [
                PasswordItem(ref: Data("3".utf8), service: "app.ihymns.lanremote.pairedTVs", account: "x", certificateDER: nil),
                PasswordItem(ref: Data("4".utf8), service: "app.ihymns.device-token", account: "x", certificateDER: nil),
                PasswordItem(ref: Data("5".utf8), service: "com.example.other", account: "x", certificateDER: nil)
            ]
        ))
        #expect(plan.deletions.isEmpty)
        #expect(plan.unproven.count == 1)
        #expect(plan.unrelatedCount == 2)
    }

    @Test("leftover test passwords need the exact test service and a UUID")
    func testPasswords() {
        let service = "app.ihymns.lanremote.pairedTVs.test.\(UUID().uuidString)"
        let fingerprint = String(repeating: "a", count: 64)
        let plan = Planner.plan(Inventory(passwords: [
            PasswordItem(ref: Data("1".utf8), service: service, account: fingerprint,
                         certificateDER: nil, modified: .distantPast),
            PasswordItem(ref: Data("2".utf8), service: "app.ihymns.lanremote.pairedTVs.test.x",
                         account: fingerprint, certificateDER: nil, modified: .distantPast),
            PasswordItem(ref: Data("3".utf8), service: service, account: "someone", certificateDER: nil, modified: .distantPast),
            PasswordItem(ref: Data("4".utf8), service: service, account: String(repeating: "b", count: 64), certificateDER: nil),
            PasswordItem(ref: Data("5".utf8), service: service, account: String(repeating: "c", count: 64),
                         certificateDER: nil, modified: .distantPast),
            PasswordItem(ref: Data("6".utf8), service: service, account: String(repeating: "c", count: 64),
                         certificateDER: nil, modified: .distantPast)
        ]))
        #expect(plan.deletions.map(\.kind) == [.testPassword])
        #expect(plan.deletions.map(\.ref) == [Data("1".utf8)])
    }
}
