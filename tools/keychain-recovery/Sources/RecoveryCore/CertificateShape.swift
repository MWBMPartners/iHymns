// CertificateShape.swift
// RecoveryCore
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: "Is this certificate built exactly the way iHymns builds them?"
//
// DETAILED: iHymns writes a very plain certificate: no version field, no
// extensions, one common name used as both issuer and subject, a P-256 key and
// an ECDSA-SHA256 signature (see `LANRemoteIdentityDER.swift`). The shape
// alone does NOT prove ownership; the plan needs a matching key as well.
import Foundation

/// A minimal reader for the DER encoding certificates use.
struct DERReader {
    private let bytes: [UInt8]
    private var offset = 0

    init(_ bytes: [UInt8]) { self.bytes = bytes }

    var isAtEnd: Bool { offset == bytes.count }

    mutating func next() -> (tag: UInt8, content: [UInt8])? {
        guard offset + 2 <= bytes.count else { return nil }
        let tag = bytes[offset]
        var length = Int(bytes[offset + 1])
        var start = offset + 2
        if length >= 0x80 {
            let count = length - 0x80
            guard count >= 1, count <= 3, start + count <= bytes.count else { return nil }
            length = bytes[start..<start + count].reduce(0) { $0 << 8 | Int($1) }
            start += count
        }
        guard start + length <= bytes.count else { return nil }
        offset = start + length
        return (tag, Array(bytes[start..<offset]))
    }
}

public enum CertificateShape {
    private static let sequence: UInt8 = 0x30
    private static let integer: UInt8 = 0x02
    private static let ecdsaSHA256: [UInt8] = [0x06, 0x08, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x04, 0x03, 0x02]
    private static let p256Algorithm: [UInt8] = [
        0x06, 0x07, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x02, 0x01,
        0x06, 0x08, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x03, 0x01, 0x07
    ]

    /// The public key point of a certificate of our exact shape, or `nil`.
    public static func publicKeyPoint(of der: Data) -> Data? {
        var top = DERReader([UInt8](der))
        guard let certificate = top.next(), certificate.tag == sequence, top.isAtEnd else { return nil }
        var parts = DERReader(certificate.content)
        guard let tbs = parts.next(), tbs.tag == sequence,
              let outerAlgorithm = parts.next(), outerAlgorithm.content == ecdsaSHA256,
              let signature = parts.next(), signature.tag == 0x03, parts.isAtEnd else { return nil }
        var fields = DERReader(tbs.content)
        guard let serial = fields.next(), serial.tag == integer,
              let algorithm = fields.next(), algorithm.content == ecdsaSHA256,
              let issuer = fields.next(), issuer.tag == sequence,
              let validity = fields.next(), validity.tag == sequence,
              let subject = fields.next(), subject.content == issuer.content,
              let keyInfo = fields.next(), keyInfo.tag == sequence, fields.isAtEnd else { return nil }
        var info = DERReader(keyInfo.content)
        guard let type = info.next(), type.content == p256Algorithm,
              let point = info.next(), point.tag == 0x03, info.isAtEnd,
              point.content.count == 66, point.content[0] == 0, point.content[1] == 0x04 else { return nil }
        return Data(point.content.dropFirst())
    }
}
