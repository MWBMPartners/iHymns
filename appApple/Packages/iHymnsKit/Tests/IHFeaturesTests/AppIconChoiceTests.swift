// AppIconChoiceTests.swift
// IHFeaturesTests
//
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: Checks the two app-icon choices map to the right system names (D-221, #2274).
import Testing
@testable import IHFeatures

@Suite("App icon choice")
struct AppIconChoiceTests {
    @Test("The standard icon has no alternate name; high contrast names its own icon")
    func names() {
        #expect(IHAppIconChoice.standard.alternateName == nil)
        #expect(IHAppIconChoice.highContrast.alternateName == "AppIcon-HighContrast")
    }

    @Test("Each choice reads back from the name the system reports")
    func roundTrip() {
        for choice in IHAppIconChoice.allCases {
            #expect(IHAppIconChoice(alternateName: choice.alternateName) == choice)
        }
    }

    @Test("A name this version does not know counts as the standard icon")
    func unknownName() {
        #expect(IHAppIconChoice(alternateName: "Something-Else") == .standard)
    }
}
