// LANRemoteIdentityTests.swift
// IHLiveTests
//
// ELI5: Checks that "make me a TV identity" actually produces something
// real — a proper 64-character fingerprint, a different one every time, and
// something Network.framework will accept as a TLS server identity.
//
// DETAILED: #1420. Identities are built in memory, so there is nothing to
// clean up and no Keychain is touched.

import Foundation
import Testing
@testable import IHLive

@Suite("LANRemoteIdentity generation")
struct LANRemoteIdentityTests {

    @Test("Generates a well-formed 64-character lowercase-hex fingerprint")
    func fingerprintShape() async throws {
        let identity = try LANRemoteIdentityFactory.generateSelfSigned()

        #expect(identity.fingerprint.count == 64)
        #expect(identity.fingerprint.allSatisfy { $0.isHexDigit && !$0.isUppercase })
        #expect(!identity.certificateDER.isEmpty)
    }

    @Test("The fingerprint is the SHA-256 of the certificate DER")
    func fingerprintMatchesDER() async throws {
        let identity = try LANRemoteIdentityFactory.generateSelfSigned()

        #expect(identity.fingerprint == LANRemoteFingerprint.sha256Hex(identity.certificateDER))
    }

    @Test("Two generated identities never collide")
    func distinctEachCall() async throws {
        let first = try LANRemoteIdentityFactory.generateSelfSigned()
        let second = try LANRemoteIdentityFactory.generateSelfSigned()

        #expect(first.fingerprint != second.fingerprint)
        #expect(first.certificateDER != second.certificateDER)
    }

    @Test("makeServerTLSOptions() succeeds for a freshly generated identity")
    func serverTLSOptionsBuildable() async throws {
        let identity = try LANRemoteIdentityFactory.generateSelfSigned()

        // Smoke test only — the identity is actually EXERCISED end-to-
        // end by `LANRemoteLoopbackTests`; this just confirms the TLS
        // options object itself can be constructed without throwing.
        _ = try identity.makeServerTLSOptions()
    }
}
