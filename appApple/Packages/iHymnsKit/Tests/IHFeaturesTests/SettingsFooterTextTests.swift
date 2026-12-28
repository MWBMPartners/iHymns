// SettingsFooterTextTests.swift
// IHFeaturesTests
//
// ELI5: The small print under the Accessibility settings must only talk about switches that are on
// this device's screen, and only promise the Aa panel holds what it really holds.
//
// DETAILED: Review round 2 (#2380, findings 6 to 8). The Mac and Vision have no "Hide Buttons" switch,
// Vision has no "Keep Screen Awake" switch, and the Aa panel holds the size, chords, Letter Style and
// Line Spacing only.
import Testing
@testable import IHFeatures

@Suite("SettingsFooterText")
struct SettingsFooterTextTests {
    @Test("names Hide Buttons only where the switch exists")
    func hideButtons() {
        #expect(SettingsFooterText.accessibility(hasHideButtons: true, hasKeepAwake: true).contains("Hide Buttons While Reading"))
        #expect(!SettingsFooterText.accessibility(hasHideButtons: false, hasKeepAwake: true).contains("Hide Buttons"))
    }

    @Test("names Keep Screen Awake only where the switch exists")
    func keepAwake() {
        #expect(SettingsFooterText.accessibility(hasHideButtons: false, hasKeepAwake: true).contains("Keep Screen Awake"))
        #expect(!SettingsFooterText.accessibility(hasHideButtons: false, hasKeepAwake: false).contains("Keep Screen Awake"))
    }

    @Test("only promises the Aa panel for what it holds: Letter Style and Line Spacing, not the switches")
    func aaPanel() {
        let text = SettingsFooterText.accessibility(hasHideButtons: true, hasKeepAwake: true)
        #expect(text.contains("Letter Style and Line Spacing can also be changed from the Aa button"))
        #expect(!text.contains("Hide Buttons While Reading and the TV button switch are saved on this device only. You can also change them from the Aa"))
    }

    @Test("review round 3: the small print says a set-list service keeps the screen awake, only where the switch exists")
    func serviceSentenceFollowsTheSwitch() {
        #expect(SettingsFooterText.accessibility(hasHideButtons: false, hasKeepAwake: true).contains("A set-list service keeps the screen awake whatever Keep Screen Awake on a Song says."))
        #expect(!SettingsFooterText.accessibility(hasHideButtons: false, hasKeepAwake: false).contains("set-list service"))
    }
}
