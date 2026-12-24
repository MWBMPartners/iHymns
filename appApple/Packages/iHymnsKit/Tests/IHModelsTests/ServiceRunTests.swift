// ServiceRunTests.swift
// IHModelsTests
//
// ELI5: Checks the words a follower sees for a running service ("Song 3 of 7 · Next: ..."), that a next
// song this follower may not see never shows a title, and that an odd or missing `run` block never breaks
// a poll. The saved replies are written the way the server's `serviceMode_followerRunShape()` writes them.
//
// DETAILED (#2341, plan F1, D-038, rule #57).
import Foundation
import Testing
@testable import IHModels

@Suite("ServiceRun: decoding and the follower's words (#2341)")
struct ServiceRunTests {

    private func state(_ json: String) throws -> LiveBroadcastState {
        try JSONDecoder().decode(LiveBroadcastState.self, from: Data(json.utf8))
    }

    private func run(_ json: String) throws -> ServiceRun {
        let decoded = try state(#"{"run":\#(json)}"#).run
        return try #require(decoded)
    }

    // The server's follower shape: next song with a title (allowed) ...
    private static let titled = #"{"position":3,"total":7,"showOrder":true,"current":{"kind":"song"},"next":{"kind":"song","available":true,"title":"Abide with Me"}}"#
    // ... next song hidden from this follower (no title key at all) ...
    private static let hidden = #"{"position":3,"total":7,"showOrder":true,"current":{"kind":"song"},"next":{"kind":"song","available":false}}"#
    // ... and a cue card as the current step.
    private static let cue = #"{"position":4,"total":7,"showOrder":true,"current":{"kind":"cue","label":"Prayer"},"next":{"kind":"song","available":false}}"#

    @Test("position line: Song 3 of 7 · Next: <title>")
    func positionLine() throws {
        let view = try #require(ServiceRunPresentation(run: try run(Self.titled), sawCue: false))
        #expect(view.countText == "Song 3 of 7")
        #expect(view.stripText == "Song 3 of 7 · Next: Abide with Me")
    }

    @Test("a hidden next song has no title: Next: song 4 of 7 (D-038, rule #57)")
    func hiddenNextHasNoTitle() throws {
        let view = try #require(ServiceRunPresentation(run: try run(Self.hidden), sawCue: false))
        #expect(view.nextText == "Next: song 4 of 7")
        // Even a title the server should not have sent is never shown unless it says available:true.
        let sneaky = try run(#"{"position":3,"total":7,"next":{"kind":"song","available":false,"title":"Secret Hymn"}}"#)
        let sneakyView = try #require(ServiceRunPresentation(run: sneaky, sawCue: false))
        #expect(!sneakyView.stripText.contains("Secret"))
        #expect(!sneakyView.announcement.contains("Secret"))
        let noFlag = try run(#"{"position":3,"total":7,"next":{"kind":"song","title":"Secret Hymn"}}"#)
        #expect(!(ServiceRunPresentation(run: noFlag, sawCue: false)?.stripText.contains("Secret") ?? false))
    }

    @Test("a cue card is the big step name, and the noun becomes Step")
    func cueCard() throws {
        let view = try #require(ServiceRunPresentation(run: try run(Self.cue), sawCue: false))
        #expect(view.isCue)
        #expect(view.cueTitle == "Prayer")
        #expect(view.countText == "Step 4 of 7")
        #expect(view.nextText == "Next: step 5 of 7")
        #expect(view.announcement == "Step 4 of 7: Prayer. Next: step 5 of 7.")
    }

    @Test("a cue as the next step is named; a blank cue label falls back")
    func nextCue() throws {
        let named = try run(#"{"position":2,"total":5,"next":{"kind":"cue","label":"Sermon"}}"#)
        #expect(ServiceRunPresentation(run: named, sawCue: false)?.stripText == "Step 2 of 5 · Next: Sermon")
        let blank = try run(#"{"position":2,"total":5,"current":{"kind":"cue","label":"  "},"next":{"kind":"cue","label":""}}"#)
        let view = try #require(ServiceRunPresentation(run: blank, sawCue: false))
        #expect(view.cueTitle == "Next step")
        #expect(view.nextText == "Next: next step")
    }

    @Test("the last step says Last song, and Step stays once a cue was seen")
    func lastAndSawCue() throws {
        let last = try run(#"{"position":7,"total":7,"current":{"kind":"song"}}"#)
        #expect(ServiceRunPresentation(run: last, sawCue: false)?.nextText == "Last song")
        #expect(ServiceRunPresentation(run: last, sawCue: true)?.nextText == "Last step")
        #expect(ServiceRunPresentation(run: last, sawCue: true)?.isLast == true)
    }

    @Test("an older server with no run block: state decodes, run is nil")
    func olderServerHasNoRun() throws {
        let decoded = try state(#"{"displayState":"live","blank":false}"#)
        #expect(decoded.run == nil)
        #expect(decoded.resolvedDisplayState == .live)
    }

    @Test("an odd run block never fails the state: bad position, wrong type, unknown kind")
    func oddRunBlocksAreDropped() throws {
        #expect(try state(#"{"displayState":"blackout","run":{"position":0,"total":3}}"#).run == nil)
        #expect(try state(#"{"displayState":"blackout","run":{"position":5,"total":3}}"#).run == nil)
        #expect(try state(#"{"displayState":"blackout","run":"soon"}"#).run == nil)
        #expect(try state(#"{"displayState":"blackout","run":{"position":"x","total":3}}"#).run == nil)
        let odd = try state(#"{"displayState":"blackout","run":{"position":1,"total":3,"next":{"kind":"video"}}}"#)
        #expect(odd.resolvedDisplayState == .blackout)
        #expect(odd.run?.next == nil)
        #expect(odd.run?.position == 1)
    }

    @Test("showOrder defaults to true, and false is kept")
    func showOrder() throws {
        #expect(try run(#"{"position":1,"total":2}"#).showOrder)
        #expect(try run(#"{"position":1,"total":2,"showOrder":false}"#).showOrder == false)
    }

    @Test("a state with a run round-trips through encode and decode")
    func roundTrip() throws {
        let original = try state(#"{"displayState":"live","run":\#(Self.cue)}"#)
        let again = try JSONDecoder().decode(LiveBroadcastState.self, from: JSONEncoder().encode(original))
        #expect(again == original)
    }

    // MARK: Order changed (D-038 item 1)

    @Test("the next song changes with the place unchanged: Order changed: Next is now <title>")
    func orderChangedNext() throws {
        let before = try run(Self.titled)
        let after = try run(#"{"position":3,"total":7,"next":{"kind":"song","available":true,"title":"Great Is Thy Faithfulness"}}"#)
        #expect(ServiceRunOrderChange.notice(previous: before, current: after, sawCue: false) == "Order changed: Next is now Great Is Thy Faithfulness")
    }

    @Test("the plan loses its tail: Order changed: this is now the last song")
    func orderChangedLast() throws {
        let before = try run(Self.titled)
        let after = try run(#"{"position":3,"total":3}"#)
        #expect(ServiceRunOrderChange.notice(previous: before, current: after, sawCue: false) == "Order changed: this is now the last song")
    }

    @Test("a hidden next song: only the fact of a change is said, never a title")
    func orderChangedHidden() throws {
        let before = try run(Self.hidden)
        let longer = try run(#"{"position":3,"total":8,"next":{"kind":"song","available":false}}"#)
        #expect(ServiceRunOrderChange.notice(previous: before, current: longer, sawCue: false) == "Order changed")
        #expect(ServiceRunOrderChange.notice(previous: before, current: before, sawCue: false) == nil)
    }

    @Test("moving to the next step is not an order change, and neither is the first run or a hidden order")
    func noNoticeForNormalAdvance() throws {
        let before = try run(Self.titled)
        let advanced = try run(#"{"position":4,"total":7,"next":{"kind":"song","available":true,"title":"Other"}}"#)
        #expect(ServiceRunOrderChange.notice(previous: before, current: advanced, sawCue: false) == nil)
        #expect(ServiceRunOrderChange.notice(previous: nil, current: before, sawCue: false) == nil)
        let hiddenOrder = try run(#"{"position":3,"total":9,"showOrder":false}"#)
        #expect(ServiceRunOrderChange.notice(previous: before, current: hiddenOrder, sawCue: false) == nil)
    }
}
