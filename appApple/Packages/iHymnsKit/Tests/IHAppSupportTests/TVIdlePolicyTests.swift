// TVIdlePolicyTests.swift
// IHAppSupportTests
//
// ELI5: Checks the Apple TV "stay awake, then go quiet" rules by moving a pretend clock by hand.
import Foundation
import Testing
@testable import IHAppSupport

private final class FakeAwake: KeepAwakeControlling {
    var calls: [Bool] = []
    func setKeepAwake(_ enabled: Bool) { calls.append(enabled) }
}

private final class Clock { var date = Date(timeIntervalSince1970: 1_000_000); func advance(_ s: TimeInterval) { date.addTimeInterval(s) } }

@MainActor
private func make() -> (TVIdleController, KeepAwakeLedger, FakeAwake, Clock) {
    let fake = FakeAwake(), clock = Clock()
    let ledger = KeepAwakeLedger(awake: ServiceKeepAwake(controller: fake))
    return (TVIdleController(owner: "project", ledger: ledger, now: { clock.date }), ledger, fake, clock)
}

@Suite("TVIdlePolicy")
@MainActor
struct TVIdlePolicyTests {
    @Test("pure rules")
    func pure() {
        #expect(TVIdlePolicy.decide(showingSomething: true, isFollowing: false, secondsSinceInput: 60) == .init(holdAwake: true, showIdleScreen: false))
        #expect(TVIdlePolicy.decide(showingSomething: false, isFollowing: false, secondsSinceInput: 299) == .init(holdAwake: true, showIdleScreen: false))
        #expect(TVIdlePolicy.decide(showingSomething: false, isFollowing: false, secondsSinceInput: 300) == .init(holdAwake: false, showIdleScreen: true))
        #expect(TVIdlePolicy.decide(showingSomething: true, isFollowing: false, secondsSinceInput: 4 * 3600) == .init(holdAwake: false, showIdleScreen: false))
        #expect(TVIdlePolicy.decide(showingSomething: false, isFollowing: true, secondsSinceInput: 99 * 3600) == .init(holdAwake: true, showIdleScreen: false))
    }

    @Test("a song holds the TV awake and idle never starts")
    func songHolds() {
        let (c, ledger, _, clock) = make()
        c.update(showingSomething: true)
        clock.advance(3600); c.tick()
        #expect(ledger.isHeld); #expect(!c.showsIdleScreen)
    }

    @Test("nothing chosen: quiet screen after five minutes, any button wakes it")
    func idleThenWake() {
        let (c, ledger, _, clock) = make()
        c.update(showingSomething: false)
        #expect(ledger.isHeld)
        clock.advance(301); c.tick()
        #expect(c.showsIdleScreen); #expect(!ledger.isHeld)
        c.noteInput()
        #expect(!c.showsIdleScreen); #expect(ledger.isHeld)
    }

    @Test("a song left for four hours with no input lets the TV rest; a press brings it back")
    func fourHours() {
        let (c, ledger, _, clock) = make()
        c.update(showingSomething: true)
        clock.advance(4 * 3600 + 1); c.tick()
        #expect(!ledger.isHeld); #expect(!c.showsIdleScreen)
        c.noteInput()
        #expect(ledger.isHeld)
    }

    @Test("following a service never idles, even after a week")
    func following() {
        let (c, ledger, _, clock) = make()
        c.update(showingSomething: false, isFollowing: true)
        clock.advance(7 * 24 * 3600); c.tick()
        #expect(ledger.isHeld); #expect(!c.showsIdleScreen)
    }

    @Test("leaving, going to the background and signing out all let go; nothing re-holds until told")
    func releases() {
        let (c, ledger, fake, clock) = make()
        c.update(showingSomething: true)
        c.setSceneActive(false)
        #expect(!ledger.isHeld)
        c.setSceneActive(true)
        #expect(ledger.isHeld)
        c.release()
        #expect(!ledger.isHeld)
        clock.advance(10); c.tick(); c.noteInput()
        #expect(!ledger.isHeld)
        c.update(showingSomething: true)
        #expect(ledger.isHeld)
        #expect(fake.calls.last == true)
    }

    @Test("two screens share one switch: one letting go does not switch the other off")
    func shared() {
        let fake = FakeAwake()
        let ledger = KeepAwakeLedger(awake: ServiceKeepAwake(controller: fake))
        ledger.hold("project"); ledger.hold("follow")
        ledger.release("project")
        #expect(ledger.isHeld)
        ledger.release("follow")
        #expect(!ledger.isHeld)
        #expect(fake.calls == [true, false])
    }
}
