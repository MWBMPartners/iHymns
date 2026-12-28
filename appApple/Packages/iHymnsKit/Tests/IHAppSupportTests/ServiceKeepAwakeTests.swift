// ServiceKeepAwakeTests.swift
// IHAppSupportTests
//
// ELI5: Checks the "screen stays on during a service" rule with a pretend
// screen: on at start, off at the end, and always off when the app goes to the
// background.
import Testing
@testable import IHAppSupport

private final class FakeKeepAwake: KeepAwakeControlling {
    var calls: [Bool] = []
    func setKeepAwake(_ enabled: Bool) { calls.append(enabled) }
}

@Suite("ServiceKeepAwake")
struct ServiceKeepAwakeTests {
    @Test("begin turns it on once, end turns it off once")
    func beginEnd() {
        let fake = FakeKeepAwake()
        let awake = ServiceKeepAwake(controller: fake)
        awake.begin(); awake.begin()
        #expect(awake.isActive)
        awake.end(); awake.end()
        #expect(!awake.isActive)
        #expect(fake.calls == [true, false])
    }

    @Test("going to the background releases it")
    func backgroundReleases() {
        let fake = FakeKeepAwake()
        let awake = ServiceKeepAwake(controller: fake)
        awake.begin()
        awake.appDidEnterBackground()
        #expect(!awake.isActive)
        #expect(fake.calls == [true, false])
    }

    @Test("coming back restarts only if the service is still running")
    func foregroundRestart() {
        let fake = FakeKeepAwake()
        let awake = ServiceKeepAwake(controller: fake)
        awake.begin(); awake.appDidEnterBackground()
        awake.appWillEnterForeground(serviceStillRunning: false)
        #expect(!awake.isActive)
        awake.appWillEnterForeground(serviceStillRunning: true)
        #expect(awake.isActive)
        #expect(fake.calls == [true, false, true])
    }

    @Test("end without begin does nothing")
    func endWithoutBegin() {
        let fake = FakeKeepAwake()
        ServiceKeepAwake(controller: fake).end()
        #expect(fake.calls.isEmpty)
    }

    @MainActor
    @Test("S6: two owners share one switch; it stays on until the LAST one lets go")
    func twoOwnersOneSwitch() {
        let fake = FakeKeepAwake()
        let ledger = KeepAwakeLedger(awake: ServiceKeepAwake(controller: fake))
        ledger.hold("song"); ledger.hold("pager")
        ledger.release("pager")
        #expect(ledger.isHeld)
        #expect(fake.calls == [true])
        ledger.release("song")
        #expect(!ledger.isHeld)
        #expect(fake.calls == [true, false])
    }
}
