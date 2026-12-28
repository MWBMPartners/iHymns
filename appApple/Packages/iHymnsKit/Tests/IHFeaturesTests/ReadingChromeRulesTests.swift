import Testing
@testable import IHFeatures

@Suite("ReadingChromeRules")
struct ReadingChromeRulesTests {
    private func run(_ offsets: [Double], max: Double = 5000, tracker start: ReadingChromeRules.Tracker = .init()) -> ReadingChromeRules.Tracker {
        var t = start
        for o in offsets { t.scrolled(to: o, maxOffset: max, enabled: true, voiceOverRunning: false) }
        return t
    }

    @Test("Scrolling down past the top hides the buttons; scrolling up brings them back")
    func hideAndShow() {
        var t = run([100, 160])
        #expect(t.hidden)
        t = run([300, 250], tracker: t)
        #expect(!t.hidden)
    }

    @Test("Near the top the buttons always stay")
    func nearTop() {
        #expect(!run([10, 70]).hidden)
    }

    @Test("A slow steady scroll of many 2 to 5 point steps still hides, and the way back shows")
    func slowScroll() {
        let down = stride(from: 100.0, through: 200.0, by: 3.0).map { $0 }
        var t = run(down)
        #expect(t.hidden)
        let up = stride(from: 200.0, through: 150.0, by: -2.0).map { $0 }
        t = run(up, tracker: t)
        #expect(!t.hidden)
    }

    @Test("Tiny wobbles that stay under the minimum change nothing")
    func tinyMove() {
        #expect(!run([300, 304, 301, 305, 302, 306]).hidden)
        let hidden = run([100, 200])
        #expect(run([200, 196, 199, 195, 199], tracker: hidden).hidden)
    }

    @Test("Bounce past the end is ignored")
    func bounce() {
        let t = run([100, 200, 400, 410, 440], max: 410)
        #expect(t.hidden)
        // Springing back from beyond the end must not read as scrolling up.
        #expect(run([410, 440, 480, 450, 420, 410], max: 410, tracker: t).hidden)
    }

    @Test("Never while VoiceOver is running, and never when the switch is off")
    func neverHides() {
        var t = ReadingChromeRules.Tracker()
        t.scrolled(to: 100, maxOffset: 5000, enabled: true, voiceOverRunning: true)
        let withVO = t.scrolled(to: 400, maxOffset: 5000, enabled: true, voiceOverRunning: true)
        #expect(!withVO)
        t.scrolled(to: 100, maxOffset: 5000, enabled: false, voiceOverRunning: false)
        let switchedOff = t.scrolled(to: 400, maxOffset: 5000, enabled: false, voiceOverRunning: false)
        #expect(!switchedOff)
        #expect(ReadingChromeRules.visibleNow(enabled: true, voiceOverRunning: true, hidden: true))
        #expect(ReadingChromeRules.visibleNow(enabled: false, voiceOverRunning: false, hidden: true))
        #expect(!ReadingChromeRules.visibleNow(enabled: true, voiceOverRunning: false, hidden: true))
    }

    @Test("The furthest the words can scroll is content height minus the visible height (review round 2)")
    func maxOffsetIsIndependentOfInsets() {
        // Bars at the top and bottom (insets) must not move the end: 3000 of words in 800 of room can
        // be scrolled 2200 points, whatever the bars take.
        #expect(ReadingChromeRules.maxOffset(contentHeight: 3000, containerHeight: 800) == 2200)
        // Words shorter than the room cannot scroll at all.
        #expect(ReadingChromeRules.maxOffset(contentHeight: 500, containerHeight: 800) == 0)
    }

    @Test("Bounce past the real end is ignored when the end comes from content and container sizes")
    func bounceAtTheRealEnd() {
        let end = ReadingChromeRules.maxOffset(contentHeight: 3000, containerHeight: 800)
        var t = run([100, 200, 2000, end], max: end)
        #expect(t.hidden)
        // Pulled past the end (rubber band) by 60 points and springing back must not show the buttons.
        t = run([end + 30, end + 60, end + 30, end], max: end, tracker: t)
        #expect(t.hidden)
    }
}
