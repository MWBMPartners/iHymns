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
    } else {
        out += [0x82, UInt8(content.count >> 8), UInt8(content.count & 0xFF)]
    }
    return out + content
}

private let sigAlg: [UInt8] = [0x06, 0x08, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x04, 0x03, 0x02]
private let keyAlg: [UInt8] = [0x06, 0x07, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x02, 0x01,
                              0x06, 0x08, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x03, 0x01, 0x07]

/// A certificate of our shape whose public point is filled with `seed`.
private func certificate(seed: UInt8, extensions: Bool = false) -> (der: Data, hash: Data) {
    let point: [UInt8] = [0x04] + [UInt8](repeating: seed, count: 64)
    let name = tlv(0x30, tlv(0x31, tlv(0x30, [0x06, 0x03, 0x55, 0x04, 0x03] + tlv(0x0C, Array("iHymnsTV".utf8)))))
    var fields = tlv(0x02, [seed]) + tlv(0x30, sigAlg) + name + tlv(0x30, []) + name
    fields += tlv(0x30, tlv(0x30, keyAlg) + tlv(0x03, [0x00] + point))
    if extensions { fields += tlv(0xA3, [0x05, 0x00]) }
    let der = tlv(0x30, tlv(0x30, fields) + tlv(0x30, sigAlg) + tlv(0x03, [0x00, seed]))
    return (Data(der), SHA1.hash(Data(point)))
}

private func key(_ label: String, hash: Data, ref: String) -> KeyItem {
    KeyItem(ref: Data(ref.utf8), tag: label, label: label, isP256: true, isPrivate: true, publicKeyHash: hash)
}

private func temporary() -> String { "app.ihymns.lanremote.\(UUID().uuidString)" }

@Suite("Recovery plan")
struct PlannerTests {
    @Test("a thousand leftover keys are all planned, with no certificate left to prove them")
    func manyOrphanKeys() {
        let keys = (0..<1000).map { key(temporary(), hash: Data("\($0)".utf8), ref: "k\($0)") }
        let plan = Planner.plan(Inventory(keys: keys))
        #expect(plan.deletions.count == 1000)
        #expect(plan.deletions.allSatisfy { $0.kind == .temporaryKey })
    }

    @Test("the long-lived identity is never planned, whatever state it is in")
    func persistentProtected() {
        let cert = certificate(seed: 7)
        let record = PasswordItem(
            ref: Data("r".utf8), service: Planner.recordService, account: Planner.persistentLabel, certificateDER: cert.der
        )
        let inventory = Inventory(
            keys: [key(Planner.persistentLabel, hash: cert.hash, ref: "k")],
            certificates: [CertificateItem(ref: Data("c".utf8), der: cert.der, publicKeyHash: cert.hash)],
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
            CertificateItem(ref: Data("a".utf8), der: orphan.der, publicKeyHash: orphan.hash),
            CertificateItem(ref: Data("b".utf8), der: other.der, publicKeyHash: other.hash)
        ]))
        #expect(plan.deletions.isEmpty)
        #expect(plan.unproven.count == 1)
        #expect(plan.unrelatedCount == 1)
    }

    @Test("a certificate is planned when it matches a temporary key")
    func certificateWithKey() {
        let cert = certificate(seed: 3)
        let plan = Planner.plan(Inventory(
            keys: [key(temporary(), hash: cert.hash, ref: "k")],
            certificates: [CertificateItem(ref: Data("c".utf8), der: cert.der, publicKeyHash: cert.hash)]
        ))
        #expect(plan.deletions.map(\.kind) == [.temporaryCertificate, .temporaryKey])
    }

    @Test("unrelated keys and passwords, and real pairings and sign-ins, are never planned")
    func unrelatedUntouched() {
        let plan = Planner.plan(Inventory(
            keys: [
                key("com.example.app", hash: Data(), ref: "1"),
                key("app.ihymns.lanremote.not-a-uuid", hash: Data(), ref: "2")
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
        let plan = Planner.plan(Inventory(passwords: [
            PasswordItem(ref: Data("1".utf8), service: "app.ihymns.lanremote.pairedTVs.test.\(UUID().uuidString)", account: "a", certificateDER: nil),
            PasswordItem(ref: Data("2".utf8), service: "app.ihymns.lanremote.pairedTVs.test.x", account: "a", certificateDER: nil)
        ]))
        #expect(plan.deletions.map(\.kind) == [.testPassword])
    }
}
