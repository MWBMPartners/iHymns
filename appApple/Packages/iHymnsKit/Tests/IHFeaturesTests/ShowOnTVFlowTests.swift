// ShowOnTVFlowTests.swift
// IHFeaturesTests
//
// ELI5: Checks the "Show on TV" rules with a pretend TV link: the TV is read before anything is
// sent, the song is sent once and never twice, and the phone asks before replacing a song somebody
// else put on the screen.
//
// DETAILED: R1 (#2345). No network, no Keychain, no real session. The fake link records every call
// in order so "read before send" and "never a second send" are asserted on the call list itself.
import Foundation
import IHLive
import IHModels
import Testing
@testable import IHFeatures

@MainActor
private final class FakeLink: ShowOnTVLinking {
    var calls: [String] = []
    var refusalCount = 0
    /// What the TV reports when the flow reads it.
    var stateOnRead: IHRPState?
    /// What the TV reports after a send (nil = the reply is lost).
    var stateAfterSend: IHRPState?
    /// What a later re-read (after the link settles) reports.
    var stateOnReread: IHRPState?
    /// A refusal arrives with the send.
    var refuseOnSend = false
    private var reads = 0

    func waitForControlling(timeout: TimeInterval) async -> IHRPState? {
        reads += 1
        calls.append("read")
        return reads == 1 ? stateOnRead : (stateOnReread ?? stateOnRead)
    }

    func waitForState(timeout: TimeInterval, matches: @escaping @Sendable (IHRPState) -> Bool) async -> IHRPState? {
        calls.append("await")
        if refuseOnSend { return nil }
        guard let state = stateAfterSend, matches(state) else { return nil }
        return state
    }

    func send(_ message: IHRPMessage) async {
        calls.append("send:\(message.caseName)")
        if refuseOnSend { refusalCount += 1 }
    }

    var sendCount: Int { calls.filter { $0.hasPrefix("send") }.count }
}

private func state(_ id: String?, _ display: IHRPDisplayState = .lyrics) -> IHRPState {
    IHRPState(songId: id.flatMap(SongID.init(rawValue:)), componentIndex: nil, lineIndex: nil, displayState: display, revision: 1)
}

private let fast = ShowOnTVFlow.Timing(connect: 0.01, confirm: 0.01, reread: 0.01)
private let target = SongID(rawValue: "MP-1008")!

@MainActor
@Suite("ShowOnTVFlow (R1)")
struct ShowOnTVFlowTests {
    @Test("the TV is read BEFORE anything is sent")
    func readsBeforeSending() async {
        let link = FakeLink()
        link.stateOnRead = state(nil)
        link.stateAfterSend = state("MP-1008")
        let outcome = await ShowOnTVFlow.run(songId: target, link: link, lastSentByThisPhone: nil, confirmedReplace: false, timing: fast)
        #expect(outcome == .shown)
        #expect(link.calls.first == "read")
        #expect(link.calls.firstIndex(of: "send:selectSong")! > link.calls.firstIndex(of: "read")!)
        #expect(link.sendCount == 1)
    }

    @Test("a link that never comes up sends nothing")
    func unreachableSendsNothing() async {
        let link = FakeLink()
        let outcome = await ShowOnTVFlow.run(songId: target, link: link, lastSentByThisPhone: nil, confirmedReplace: false, timing: fast)
        #expect(outcome == .unreachable)
        #expect(link.sendCount == 0)
    }

    @Test("the song already on the TV is not sent again")
    func alreadyShowing() async {
        let link = FakeLink()
        link.stateOnRead = state("MP-1008")
        let outcome = await ShowOnTVFlow.run(songId: target, link: link, lastSentByThisPhone: nil, confirmedReplace: false, timing: fast)
        #expect(outcome == .alreadyShowing)
        #expect(link.sendCount == 0)
    }

    @Test("a song another phone chose is not replaced without asking")
    func asksBeforeReplacing() async {
        let link = FakeLink()
        link.stateOnRead = state("MP-0001")
        let outcome = await ShowOnTVFlow.run(songId: target, link: link, lastSentByThisPhone: nil, confirmedReplace: false, timing: fast)
        #expect(outcome == .needsReplaceConfirmation(currentSongId: SongID(rawValue: "MP-0001")!))
        #expect(link.sendCount == 0)
    }

    @Test("a song this phone sent is replaced without asking, and a confirmed replace goes ahead")
    func ownAndConfirmedReplace() async {
        let own = FakeLink()
        own.stateOnRead = state("MP-0001")
        own.stateAfterSend = state("MP-1008")
        let a = await ShowOnTVFlow.run(songId: target, link: own, lastSentByThisPhone: SongID(rawValue: "MP-0001"), confirmedReplace: false, timing: fast)
        #expect(a == .shown)
        let other = FakeLink()
        other.stateOnRead = state("MP-0002")
        other.stateAfterSend = state("MP-1008")
        let b = await ShowOnTVFlow.run(songId: target, link: other, lastSentByThisPhone: nil, confirmedReplace: true, timing: fast)
        #expect(b == .shown)
        #expect(other.sendCount == 1)
    }

    @Test("a lost reply is NEVER answered by sending again: the TV is read instead")
    func lostReplyDoesNotResend() async {
        let link = FakeLink()
        link.stateOnRead = state(nil)
        link.stateAfterSend = nil
        link.stateOnReread = state("MP-1008") // the TV did take it; only the reply was lost
        let outcome = await ShowOnTVFlow.run(songId: target, link: link, lastSentByThisPhone: nil, confirmedReplace: false, timing: fast)
        #expect(outcome == .shown)
        #expect(link.sendCount == 1)
        #expect(link.calls.filter { $0 == "read" }.count == 2)

        let stuck = FakeLink()
        stuck.stateOnRead = state(nil)
        stuck.stateOnReread = state(nil)
        let again = await ShowOnTVFlow.run(songId: target, link: stuck, lastSentByThisPhone: nil, confirmedReplace: false, timing: fast)
        #expect(again == .notConfirmed)
        #expect(stuck.sendCount == 1)
    }

    @Test("the TV saying it may not show the song is reported, with one send only")
    func refusal() async {
        let link = FakeLink()
        link.stateOnRead = state(nil)
        link.refuseOnSend = true
        let outcome = await ShowOnTVFlow.run(songId: target, link: link, lastSentByThisPhone: nil, confirmedReplace: false, timing: fast)
        #expect(outcome == .notAvailable)
        #expect(link.sendCount == 1)
    }
}
