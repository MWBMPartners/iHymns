// TVRemoteHelpStoreTests.swift
// IHFeaturesTests
//
// ELI5: Checks that "seen" is remembered, and that Settings can ask for the help picture again.
import Foundation
import Testing
@testable import IHFeatures

@Suite("TVRemoteHelpStore (#2339)")
struct TVRemoteHelpStoreTests {
    @Test("unseen at first, seen after marking, shown again on request")
    func lifecycle() throws {
        let defaults = try #require(UserDefaults(suiteName: "TVRemoteHelpStoreTests-\(UUID().uuidString)"))
        let store = TVRemoteHelpStore(defaults: defaults)
        #expect(!store.hasSeen)
        store.markSeen()
        #expect(store.hasSeen)
        store.requestShow()
        #expect(!store.hasSeen)
    }
}
