// ShakeRulesTests.swift
// IHFeaturesTests
//
// ELI5: One check for each reason a shake must do nothing. (#2580, D-082)
import Foundation
import Testing
@testable import IHFeatures

@Suite("ShakeRules (#2580)")
struct ShakeRulesTests {
    private static let good = ShakeFacts(
        switchOn: true, systemShakeToUndoOn: true, appActive: true, editingText: false, somethingToUndo: false,
        sheetOrAlertOpen: false, inSetlistService: false, inLiveSession: false, onOutsideScreen: false,
        controllingTV: false, secondsSinceLast: nil
    )

    private func allows(_ change: (inout ShakeFacts) -> Void) -> Bool {
        var facts = Self.good
        change(&facts)
        return ShakeRules.allows(facts)
    }

    @Test("allowed when every condition holds")
    func allowed() {
        #expect(ShakeRules.allows(Self.good))
    }

    @Test("needs our switch, the system setting and an active app")
    func required() {
        #expect(!allows { $0.switchOn = false })
        #expect(!allows { $0.systemShakeToUndoOn = false })
        #expect(!allows { $0.appActive = false })
    }

    @Test("leaves typing and Undo alone")
    func undo() {
        #expect(!allows { $0.editingText = true })
        #expect(!allows { $0.somethingToUndo = true })
        #expect(!allows { $0.sheetOrAlertOpen = true })
    }

    @Test("does nothing during a service, live session, outside screen or TV remote")
    func presenting() {
        #expect(!allows { $0.inSetlistService = true })
        #expect(!allows { $0.inLiveSession = true })
        #expect(!allows { $0.onOutsideScreen = true })
        #expect(!allows { $0.controllingTV = true })
    }

    @Test("two seconds between shakes")
    func gap() {
        #expect(!allows { $0.secondsSinceLast = 1.9 })
        #expect(allows { $0.secondsSinceLast = 2 })
    }

    @Test("off on a fresh install")
    func offByDefault() {
        let defaults = UserDefaults(suiteName: "shake-\(UUID().uuidString)")!
        #expect(!IHSettingsStore(defaults: defaults).shakeToShuffle)
    }
}
