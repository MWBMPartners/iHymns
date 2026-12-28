import Testing
@testable import IHFeatures

@Suite("ReadingChromeRules")
struct ReadingChromeRulesTests {
    @Test("Scrolling down past the top hides the buttons; scrolling up brings them back")
    func hideAndShow() {
        #expect(ReadingChromeRules.nextHidden(current: false, previousOffset: 100, newOffset: 160, enabled: true, voiceOverRunning: false))
        #expect(!ReadingChromeRules.nextHidden(current: true, previousOffset: 300, newOffset: 250, enabled: true, voiceOverRunning: false))
    }

    @Test("Near the top the buttons always stay")
    func nearTop() {
        #expect(!ReadingChromeRules.nextHidden(current: true, previousOffset: 10, newOffset: 70, enabled: true, voiceOverRunning: false))
    }

    @Test("A tiny movement changes nothing")
    func tinyMove() {
        #expect(ReadingChromeRules.nextHidden(current: true, previousOffset: 300, newOffset: 305, enabled: true, voiceOverRunning: false))
        #expect(!ReadingChromeRules.nextHidden(current: false, previousOffset: 300, newOffset: 305, enabled: true, voiceOverRunning: false))
    }

    @Test("Never while VoiceOver is running, and never when the switch is off")
    func neverHides() {
        #expect(!ReadingChromeRules.nextHidden(current: false, previousOffset: 100, newOffset: 400, enabled: true, voiceOverRunning: true))
        #expect(!ReadingChromeRules.nextHidden(current: false, previousOffset: 100, newOffset: 400, enabled: false, voiceOverRunning: false))
        #expect(ReadingChromeRules.visibleNow(enabled: true, voiceOverRunning: true, hidden: true))
        #expect(ReadingChromeRules.visibleNow(enabled: false, voiceOverRunning: false, hidden: true))
        #expect(!ReadingChromeRules.visibleNow(enabled: true, voiceOverRunning: false, hidden: true))
    }
}
