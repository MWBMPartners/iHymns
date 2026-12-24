// KeychainHostGuardTests.swift
// IHKeychainTests
//
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// Proves a test process can never reach the real Keychain.
import Foundation
import Security
import Testing
@testable import IHKeychain

@Suite("Keychain host guard")
struct KeychainHostGuardTests {
    @Test("this test process is refused")
    func refusedHere() {
        #expect(KeychainHostGuard.isRefused)
    }

    @Test("every real-Keychain operation answers 'not available' in a test host")
    func realClientDoesNothing() throws {
        try #require(KeychainHostGuard.isRefused)
        let client = SystemSecItemClient()
        let query: [String: Any] = [kSecClass as String: kSecClassGenericPassword, kSecAttrService as String: "app.ihymns.guard-probe"]
        #expect(client.add(query).status == errSecNotAvailable)
        #expect(client.copyMatching(query).status == errSecNotAvailable)
        #expect(client.update(query, [:]) == errSecNotAvailable)
        #expect(client.delete(query) == errSecNotAvailable)
    }

    @Test("each sign of a test host is enough; an ordinary app is allowed")
    func truthTable() {
        let app = KeychainHostGuard.HostFacts(
            hasXCTestClass: false, processName: "iHymns", environment: [:],
            loadedImagePaths: ["/System/Library/Frameworks/Security.framework/Security"]
        )
        #expect(!KeychainHostGuard.isTestHost(app))
        var facts = app
        facts.hasXCTestClass = true
        #expect(KeychainHostGuard.isTestHost(facts))
        facts = app
        facts.processName = "swiftpm-testing-helper"
        #expect(KeychainHostGuard.isTestHost(facts))
        facts = app
        facts.environment = ["XCODE_RUNNING_FOR_PREVIEWS": "1"]
        #expect(KeychainHostGuard.isTestHost(facts))
        for marker in ["IHYMNS_DENY_KEYCHAIN", "XCTestBundlePath", "XCTestSessionIdentifier", "XCTestConfigurationFilePath"] {
            facts = app
            facts.environment = [marker: "0"]
            #expect(KeychainHostGuard.isTestHost(facts))
        }
        for image in ["/a/PkgTests.xctest/Contents/MacOS/PkgTests", "/a/Testing.framework/Testing", "/a/libTesting.dylib"] {
            facts = app
            facts.loadedImagePaths = [image]
            #expect(KeychainHostGuard.isTestHost(facts), "\(image)")
        }
    }
}
