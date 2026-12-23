// LANRemoteIdentity.swift
// IHLive/LANRemote
//
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: Makes the TV's "TLS driver's license": a private key nobody else
// has, a matching certificate, and a short fingerprint a remote can check so
// it knows it is really talking to the right TV.
//
// DETAILED: The identity is built IN MEMORY, from a key and our own DER
// certificate, with `SecIdentityCreate`
// (https://developer.apple.com/documentation/security/secidentitycreate(_:_:_:)).
// Nothing here touches a Keychain. Persisting the one long-lived TV identity
// is `LANRemoteIdentityStore`'s job, and it keeps only the private key and
// the certificate bytes.
//
// **Never put a certificate item in a Keychain, and never list identities.**
// An earlier design did both, so the OS could pair them up. Its delete did
// not remove them on macOS, every test run left more behind, and the system
// had to check each same-named certificate against all the others.
import CryptoKit
import Foundation
import Network
import Security
/// Everything that can go wrong generating or bridging a LAN-remote TLS
/// identity.
///
/// ELI5: The list of ways "make me a TV identity" can fail.
public enum LANRemoteIdentityError: Error, Sendable, Equatable {
    case keyGenerationFailed(String)
    case publicKeyExportFailed(String)
    case signingFailed(String)
    case certificateCreationFailed
    /// A key and certificate could not be joined into a `SecIdentity`.
    case identityAssemblyFailed
    /// The Keychain answered with something other than success or "not
    /// found". Nothing was changed.
    case keychainUnavailable(operation: String, status: OSStatus)
    /// What is stored does not fit together and cannot be repaired safely.
    case persistentIdentityInconsistent
    /// Undoing a half-finished save also failed.
    case rollbackFailed(original: OSStatus, rollback: OSStatus)
}

/// A ready-to-use LAN-remote TLS identity: a P-256 key pair, a minimal
/// self-signed X.509 certificate for it, and the certificate's SHA-256
/// fingerprint.
///
/// ELI5: The TV's "who I am" bundle for every TLS connection it accepts.
///
/// DETAILED: `@unchecked Sendable` — `SecIdentity` is an opaque
/// Core-Foundation reference type Apple's `Security.framework` documents as
/// safe to use from any thread/queue (its underlying key material is
/// immutable once created), but the SDK does not itself annotate it
/// `Sendable`; this wrapper is the one place that trust is asserted, rather
/// than every call site needing its own `@unchecked` escape hatch.
public struct LANRemoteIdentity: @unchecked Sendable {
    /// SHA-256 hex digest (64 lowercase hex characters) of the DER-encoded
    /// certificate — what a remote pins against an out-of-band value
    /// (QR/manual code, PR-6) and what `IHLog.discovery`/`IHLog.remote`
    /// log at `.public` privacy (this is a public certificate identity, not
    /// a secret — the same convention as an SSH host-key fingerprint).
    public let fingerprint: String

    /// The raw DER bytes of the self-signed certificate — kept around
    /// purely so `fingerprint` is independently re-derivable/verifiable in
    /// tests without re-parsing anything out of `SecIdentity`.
    public let certificateDER: Data

    let secIdentityRef: SecIdentity

    /// Builds this identity's `NWProtocolTLS.Options` for the SERVER
    /// (`TVListenerActor`) side of a connection — sets the local identity
    /// and pins the minimum negotiated version to TLS 1.3 (strategy §2.4.2:
    /// "TLS 1.3").
    ///
    /// ELI5: "Here's how the TV proves who it is when a remote connects."
    public func makeServerTLSOptions() throws -> NWProtocolTLS.Options {
        guard let wrapped = sec_identity_create(secIdentityRef) else {
            throw LANRemoteIdentityError.certificateCreationFailed
        }
        let options = NWProtocolTLS.Options()
        sec_protocol_options_set_local_identity(options.securityProtocolOptions, wrapped)
        sec_protocol_options_set_min_tls_protocol_version(options.securityProtocolOptions, .TLSv13)
        return options
    }
}

/// A private key and the certificate for it, before they are joined.
struct LANRemoteCredential {
    let privateKey: SecKey
    let certificateDER: Data
}

/// Generates fresh `LANRemoteIdentity` values, entirely in memory.
public enum LANRemoteIdentityFactory {
    /// Generates a brand-new P-256 self-signed identity. Writes nothing.
    ///
    /// - Parameters:
    ///   - commonName: The certificate's Common Name. Cosmetic only: trust is
    ///     fingerprint pinning, not name matching.
    ///   - validityDays: How long the certificate says it is valid for.
    public static func generateSelfSigned(
        commonName: String = "iHymnsTV",
        validityDays: Int = 365 * 5
    ) throws -> LANRemoteIdentity {
        let credential = try makeCredential(commonName: commonName, validityDays: validityDays)
        return try assemble(certificateDER: credential.certificateDER, privateKey: credential.privateKey)
    }

    /// Makes a certificate, for a new key or for `reusing` one.
    static func makeCredential(commonName: String, validityDays: Int = 365 * 5, reusing key: SecKey? = nil) throws -> LANRemoteCredential {
        let privateKey = try key ?? makeInMemoryKey()
        let certificateDER = try buildAndSignCertificate(
            commonName: commonName,
            publicKeyData: try publicKeyData(of: privateKey),
            privateKey: privateKey,
            validityDays: validityDays
        )
        return LANRemoteCredential(privateKey: privateKey, certificateDER: certificateDER)
    }

    /// Joins a certificate and its key. Fails if they do not match.
    static func assemble(certificateDER: Data, privateKey: SecKey) throws -> LANRemoteIdentity {
        guard let certificate = SecCertificateCreateWithData(nil, certificateDER as CFData) else {
            throw LANRemoteIdentityError.certificateCreationFailed
        }
        guard let identity = SecIdentityCreate(nil, certificate, privateKey) else {
            throw LANRemoteIdentityError.identityAssemblyFailed
        }
        return LANRemoteIdentity(
            fingerprint: LANRemoteFingerprint.sha256Hex(certificateDER),
            certificateDER: certificateDER,
            secIdentityRef: identity
        )
    }

    /// A P-256 key that exists only in this process (never "permanent").
    private static func makeInMemoryKey() throws -> SecKey {
        let attributes: [String: Any] = [
            kSecAttrKeyType as String: kSecAttrKeyTypeECSECPrimeRandom,
            kSecAttrKeyClass as String: kSecAttrKeyClassPrivate,
            kSecAttrKeySizeInBits as String: 256
        ]
        var error: Unmanaged<CFError>?
        let bytes = P256.Signing.PrivateKey().x963Representation
        guard let key = SecKeyCreateWithData(bytes as CFData, attributes as CFDictionary, &error) else {
            throw LANRemoteIdentityError.keyGenerationFailed(describe(error))
        }
        return key
    }

    static func publicKeyData(of privateKey: SecKey) throws -> Data {
        guard let publicKey = SecKeyCopyPublicKey(privateKey) else {
            throw LANRemoteIdentityError.publicKeyExportFailed("SecKeyCopyPublicKey returned nil")
        }
        var error: Unmanaged<CFError>?
        guard let data = SecKeyCopyExternalRepresentation(publicKey, &error) as Data? else {
            throw LANRemoteIdentityError.publicKeyExportFailed(describe(error))
        }
        return data
    }

    /// Builds and self-signs the minimal X.509 DER certificate — see
    /// `LANRemoteIdentityDER.swift`'s header comment for why v1/no-
    /// extensions is the correct, safe shape here.
    private static func buildAndSignCertificate(
        commonName: String,
        publicKeyData: Data,
        privateKey: SecKey,
        validityDays: Int
    ) throws -> Data {
        let serial = LANRemoteDER.integer((0..<16).map { _ in UInt8.random(in: 0...255) })
        let signatureAlgorithm = LANRemoteDER.sequence([LANRemoteDER.objectIdentifier(LANRemoteDER.oidEcdsaWithSHA256)])
        let issuerAndSubject = LANRemoteDER.commonNameOnly(commonName)
        let notBefore = LANRemoteDER.utcTime(Date().addingTimeInterval(-300))
        let notAfter = LANRemoteDER.utcTime(Date().addingTimeInterval(TimeInterval(validityDays) * 86_400))
        let validity = LANRemoteDER.sequence([notBefore, notAfter])
        let subjectPublicKeyInfo = LANRemoteDER.sequence([
            LANRemoteDER.sequence([
                LANRemoteDER.objectIdentifier(LANRemoteDER.oidIdEcPublicKey),
                LANRemoteDER.objectIdentifier(LANRemoteDER.oidPrime256v1)
            ]),
            LANRemoteDER.bitString(Array(publicKeyData))
        ])
        let tbsCertificate = LANRemoteDER.sequence([
            serial, signatureAlgorithm, issuerAndSubject, validity, issuerAndSubject, subjectPublicKeyInfo
        ])

        var signError: Unmanaged<CFError>?
        guard let signature = SecKeyCreateSignature(
            privateKey,
            .ecdsaSignatureMessageX962SHA256,
            Data(tbsCertificate) as CFData,
            &signError
        ) as Data? else {
            throw LANRemoteIdentityError.signingFailed(describe(signError))
        }

        let certificate = LANRemoteDER.sequence([
            tbsCertificate, signatureAlgorithm, LANRemoteDER.bitString(Array(signature))
        ])
        return Data(certificate)
    }

    private static func describe(_ error: Unmanaged<CFError>?) -> String {
        guard let error else { return "unknown error" }
        return String(describing: error.takeRetainedValue())
    }
}
