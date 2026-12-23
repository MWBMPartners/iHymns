// WatchServiceDisplayTests.swift
// IHLiveTests
//
// ELI5: The words on the watch's service screen, which buttons work, and how far the Digital Crown must turn.
// (#2305 phase A4; public-domain titles D-017..D-020)
import Testing
@testable import IHLive

@Suite("WatchServiceDisplay and CrownPager (#2305 A4)")
struct WatchServiceDisplayTests {
    private func display(_ position: Int, _ total: Int, _ next: String) throws -> WatchServiceDisplay {
        WatchServiceDisplay(try #require(WatchServiceRun(position: position, total: total, nextLine: next)))
    }

    @Test("The words: position, next line, one VoiceOver sentence")
    func words() throws {
        let d = try display(3, 7, "Next: Amazing Grace")
        #expect(d.positionText == "Song 3 of 7")
        #expect(d.nextText == "Next: Amazing Grace")
        #expect(d.accessibilityLabel == "Song 3 of 7. Next: Amazing Grace")
    }

    @Test("A limited build's next line carries no title and the screen shows it as sent")
    func noTitleShownAsSent() throws {
        let d = try display(3, 7, "Next: song 4 of 7")
        #expect(d.nextText == "Next: song 4 of 7")
        #expect(d.accessibilityLabel == "Song 3 of 7. Next: song 4 of 7")
    }

    @Test("Previous is off on the first song and Next on the last")
    func enabledStates() throws {
        #expect(try display(1, 3, "x").canPrevious == false)
        #expect(try display(1, 3, "x").canNext)
        #expect(try display(3, 3, "Last song").canNext == false)
        #expect(try display(3, 3, "Last song").canPrevious)
        #expect(try display(1, 1, "Last song").canNext == false)
    }

    @Test("Notices for refused steps; none for reasons the screen already covers")
    func notices() {
        #expect(WatchServiceDisplay.notice(for: .atStart) == "This is the first song.")
        #expect(WatchServiceDisplay.notice(for: .atEnd) == "This is the last song.")
        #expect(WatchServiceDisplay.notice(for: .noService) == "No service is open on your iPhone.")
        #expect(WatchServiceDisplay.notice(for: .noSavedTV) == nil)
        #expect(WatchServiceDisplay.notice(for: nil) == nil)
    }

    @Test("The crown pages once per full notch, in the direction turned, and ignores small wobble")
    func crown() {
        var pager = CrownPager()
        #expect(pager.consume(0.4) == nil)
        #expect(pager.consume(1.0) == .next)
        #expect(pager.consume(1.5) == nil)
        #expect(pager.consume(0.0) == .previous)
        #expect(pager.consume(.nan) == nil)
    }

    @Test("A hard flick pages only once, then re-anchors")
    func flick() {
        var pager = CrownPager()
        #expect(pager.consume(5) == .next)
        #expect(pager.consume(5) == nil)
        #expect(pager.consume(6) == .next)
    }
}
