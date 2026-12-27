// ProfileSyncTakeOverTests.swift
// IHFeaturesTests
//
// ELI5: Checks that display settings belong to one person at a time on a shared device. When a different person signs
// in, the device's settings are handed to them (their own waiting changes, or what they last agreed with their
// account, or "not set") before anything is requested, and a run that belongs to the earlier person can no longer
// write anything.
//
// DETAILED: #2300, D-065 rule B (plan `docs/plans/signout-edges-simplify-2300.md`, tests B1 to B9). The engine takes its
// network calls and its landing as closures, so these run it against `FakeProfileServer` (shared with
// `ProfileSyncEngineTests`) and a throwaway `UserDefaults`, never the Keychain (rule #60). Each test names the change
// that must turn it red.
import Foundation
import Testing
import IHAPI
import IHAPITestSupport
import IHDesign
import IHModels
@testable import IHFeatures
@testable import IHAuth
@testable import IHLive
@testable import IHPersistence

@MainActor
@Suite("Display settings follow the person (#2300, D-065 rule B)", .serialized)
struct ProfileSyncTakeOverTests {
    private func reply(_ id: String, _ value: ProfileValue?, version: Int = 1) -> ProfileServerChange {
        let parts = id.split(separator: ".", maxSplits: 1).map(String.init)
        return ProfileServerChange(section: parts[0], key: parts[1], value: value, deleted: value == nil, version: version)
    }

    @Test("B1: a read held for person 1 is answered after person 2 took over: nothing is written and neither notebook changes (red if landing skips the owner check)")
    func lateAnswerLandsNowhere() async throws {
        let harness = try ProfileHarness()
        harness.coordinator.takeOver(userId: 1)                               // person 1 is recorded, nothing changes
        let gate = AsyncGate()
        var held = ProfileSyncTransport(
            read: { _ in await gate.wait(); return ProfileSyncReply(cursor: 3, changes: [ProfileServerChange(section: "appearance", key: "theme", value: .string("dark"), deleted: false, version: 3)]) },
            send: { ProfileSyncReply(cursor: $0.cursor) }
        )
        let coordinator = harness.coordinator
        held.land = { writes, state in await coordinator.land(writes, state, userId: 1, stillCurrent: { true }) }
        let engine = harness.engine
        async let late = engine.sync(userId: 1, transport: held)
        while !(await gate.hasWaiter) { await Task.yield() }
        harness.coordinator.takeOver(userId: 2)                               // person 2 signs in on this device
        let before = (harness.store.load(userId: 1), harness.store.load(userId: 2))
        await gate.open()
        #expect(await late == .failed)
        #expect(harness.defaults.object(forKey: "ihAppearanceTheme") == nil)
        #expect(harness.store.load(userId: 1) == before.0)
        #expect(harness.store.load(userId: 2) == before.1)
    }

    @Test("B2: a run stopped between its scan and its send, when another person takes over, sends nothing and adds nothing to its notebook (red if the scan is not landed before sending)")
    func stoppedBetweenScanAndSend() async throws {
        let harness = try ProfileHarness()
        harness.coordinator.takeOver(userId: 1)
        harness.defaults.set("deuteranopia", forKey: "ihCvdMode")             // claimable: the scan will queue it
        let gate = AsyncGate()
        let calls = CallCounter()
        let store = harness.store
        var transport = harness.server.transport(landingThrough: harness.coordinator, userId: 1)
        transport.isCurrent = {
            // The fourth question is the one right before the send: hold the run there.
            if calls.next() == 4 { await gate.wait() }
            return store.holder() == .held(1)
        }
        let engine = harness.engine
        let finalTransport = transport
        async let run = engine.sync(userId: 1, transport: finalTransport)
        while !(await gate.hasWaiter) { await Task.yield() }
        // The scan was landed before the send step: the notebook already holds the queued change.
        #expect(harness.store.load(userId: 1).outbox["appearance.cvd"] != nil)
        harness.coordinator.takeOver(userId: 2)
        let notebook = harness.store.load(userId: 1)
        await gate.open()
        #expect(await run == .failed)
        #expect(harness.server.sends.isEmpty)
        #expect(harness.store.load(userId: 1) == notebook)
    }

    @Test("B3: when person 2 takes over and the account has no changes, the open settings screen shows person 2's theme and reading mode (red if the reload is not posted)")
    func openScreenShowsNewPerson() async throws {
        let harness = try ProfileHarness()
        let settings = SettingsViewModel(store: IHSettingsStore(defaults: harness.defaults))
        harness.defaults.set("dark", forKey: "ihAppearanceTheme")             // person 1's, left on the device
        harness.coordinator.takeOver(userId: 1)
        var second = ProfileSyncState()
        second.claimed = true
        second.baseline["appearance.theme"] = ProfileBaselineEntry(value: .string("light"))
        second.baseline["reading.dyslexia"] = ProfileBaselineEntry(value: .bool(true))
        harness.store.save(second, userId: 2)

        await harness.sync(userId: 2)                                          // takes over, reads nothing new
        try await Task.sleep(for: .milliseconds(200))                          // the screen's listener runs on the main queue

        #expect(settings.theme == .light)
        #expect(settings.dyslexiaReadingModeEnabled == true)
    }

    @Test("B4: person 1's waiting changes (a value, and a removal) survive person 2's visit and are what is sent when person 1 returns (red if take-over ignores waiting changes)")
    func waitingChangesSurviveAVisit() async throws {
        let harness = try ProfileHarness()
        var first = ProfileSyncState()
        first.claimed = true
        first.seq = 2
        first.baseline["appearance.theme"] = ProfileBaselineEntry(value: .string("dark"))
        first.baseline["appearance.cvd"] = ProfileBaselineEntry(value: .string("deuteranopia"))
        first.outbox["appearance.theme"] = ProfileOutboxItem(operation: "set", value: .string("light"), seq: 1)
        first.outbox["appearance.cvd"] = ProfileOutboxItem(operation: "delete", value: nil, seq: 2)
        harness.store.save(first, userId: 1)
        harness.store.setHolder(.held(1))
        harness.defaults.set("light", forKey: "ihAppearanceTheme")

        await harness.sync(userId: 2)                                          // person 2 visits
        #expect(harness.defaults.object(forKey: "ihAppearanceTheme") == nil)
        #expect(harness.store.load(userId: 1).outbox == first.outbox)          // person 1's waiting changes were not touched
        #expect(harness.store.load(userId: 1).baseline["appearance.theme"] == first.baseline["appearance.theme"])

        await harness.sync(userId: 1)                                          // person 1 returns
        let sent = harness.server.sends.flatMap(\.changes)
        #expect(sent.contains { $0.key == "theme" && $0.operation == .set && $0.value == .string("light") })
        #expect(sent.contains { $0.key == "cvd" && $0.operation == .delete })
    }

    @Test("B5: person 2 is new: person 1's colour-vision mode is not kept or sent, and a full read is made (red if the device value is kept or sent for the new person)")
    func newPersonClaimsNothing() async throws {
        let harness = try ProfileHarness()
        harness.store.setHolder(.held(1))
        harness.defaults.set("deuteranopia", forKey: "ihCvdMode")
        harness.coordinator.takeOver(userId: 2)
        #expect(harness.store.holder() == .held(2))
        #expect(harness.defaults.object(forKey: "ihCvdMode") == nil)
        await harness.sync(userId: 2)
        #expect(harness.server.reads == [0])
        #expect(harness.server.sends.flatMap(\.changes).isEmpty)
        #expect(harness.defaults.object(forKey: "ihCvdMode") == nil)
    }

    @Test("B8: nobody recorded, person 1 signs out, person 2 signs in: person 1's values are not claimed (red if signing out does not record the person)")
    func signOutRecordsTheOwner() async throws {
        let harness = try ProfileHarness()
        harness.defaults.set("deuteranopia", forKey: "ihCvdMode")             // used while settings sync was off
        #expect(harness.store.holder() == .unknown)
        harness.coordinator.forget(userId: 1)
        await harness.sync(userId: 2)
        #expect(harness.server.sends.flatMap(\.changes).isEmpty)
        #expect(harness.defaults.object(forKey: "ihCvdMode") == nil)
    }

    @Test("B9: person 1 signs out, person 2 changes settings and signs out, sync is switched on, person 1 signs in: person 2's values are not claimed for person 1 (red if only the first person to sign out is recorded)")
    func everySignOutRecordsTheLeaver() async throws {
        let harness = try ProfileHarness()
        harness.coordinator.forget(userId: 1)                                  // 1: person 1 signs out
        harness.defaults.set("deuteranopia", forKey: "ihCvdMode")             // 2: person 2 changes a setting...
        harness.coordinator.forget(userId: 2)                                  // ...and signs out
        await harness.sync(userId: 1)                                          // 3: sync on, person 1 signs in
        #expect(harness.server.sends.flatMap(\.changes).isEmpty)
        #expect(harness.defaults.object(forKey: "ihCvdMode") == nil)
    }

    @Test("row 1: nobody ever recorded and a value set: the first person keeps it on the device and nothing is sent (red if the first sign-in claims)")
    func firstPersonUnchanged() async throws {
        let harness = try ProfileHarness()
        harness.defaults.set("deuteranopia", forKey: "ihCvdMode")             // nobody recorded
        await harness.sync(userId: 1)
        #expect(harness.server.sends.flatMap(\.changes).isEmpty)
        #expect(harness.store.holder() == .held(1))
        harness.coordinator.takeOver(userId: 1)                                // again: nothing happens
        #expect(harness.defaults.string(forKey: "ihCvdMode") == "deuteranopia")
    }
}

/// Counts calls, safe to use from the engine.
final class CallCounter: @unchecked Sendable {
    private let lock = NSLock()
    private var count = 0
    func next() -> Int { lock.withLock { count += 1; return count } }
}
