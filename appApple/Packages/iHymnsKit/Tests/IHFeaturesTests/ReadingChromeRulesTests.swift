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
        // Measured on a real phone: content 3000, container 672 (the bars at top 116 and bottom 86 are
        // already left out of it), so the real end is 2328 whatever the bars take.
        #expect(ReadingChromeRules.maxOffset(contentHeight: 3000, containerHeight: 672) == 2328)
        // Words shorter than the room cannot scroll at all.
        #expect(ReadingChromeRules.maxOffset(contentHeight: 500, containerHeight: 800) == 0)
    }

    @Test("Bounce past the real end is ignored when the end comes from content and container sizes (fixed measured numbers)")
    func bounceAtTheRealEnd() {
        let end = 2328.0   // measured, not computed by the function under test
        #expect(ReadingChromeRules.maxOffset(contentHeight: 3000, containerHeight: 672) == end)
        var t = run([100, 200, 2000, 2328], max: end)
        #expect(t.hidden)
        // Pulled past the end (rubber band) by 60 points and springing back must not show the buttons.
        t = run([2358, 2388, 2358, 2328], max: end, tracker: t)
        #expect(t.hidden)
    }
}
