// ProfileSyncOwnerRuleTests.swift
// IHFeaturesTests
//
// ELI5: Checks the one rule for who the display settings on a shared device belong to: they are held by the person
// signed in and left by the person who goes, however they go; a new person never sends what is already on the device.
//
// DETAILED: #2300, plan `docs/plans/signout-review-fixes-2300.md` section 2 (the 19 sequences) and tests T1, T2, T6.
// Everything runs through the real coordinator and engine over a pretend server and a throwaway `UserDefaults`, never the
// Keychain (rule #60). Each test names the change that must turn it red.
import Foundation
import Testing
import IHAPI
import IHModels
@testable import IHFeatures

/// A scenario over one device: people come and go, the site's settings sync is on or off, and every send is attributed
/// to the person the run was for.
@MainActor
final class OwnerScenario {
    let harness: ProfileHarness
    var syncOn = true
    var signedIn: Int?
    private(set) var sent: [(person: Int, change: ProfileSyncChange)] = []

    init() throws { harness = try ProfileHarness() }

    var defaults: UserDefaults { harness.defaults }
    var holder: DisplaySettingsHolder { harness.store.holder() }
    var cvd: String? { defaults.string(forKey: "ihCvdMode") }

    func sentFor(_ person: Int) -> [ProfileSyncChange] { sent.filter { $0.person == person }.map(\.change) }

    /// The person signs in; where the site syncs settings the settings go to them and one run is made.
    func signIn(_ person: Int) async {
        signedIn = person
        if syncOn { await run(person) }
    }

    func run(_ person: Int) async {
        let before = harness.server.sends.count
        await harness.sync(userId: person)
        for request in harness.server.sends.dropFirst(before) { for change in request.changes { sent.append((person, change)) } }
    }

    /// A normal sign-out that clears everything of the person who left.
    func signOut(agreed: [ProfileAgreedChange]? = nil) {
        guard let person = signedIn else { return }
        harness.coordinator.forget(userId: person, discarding: agreed)
        signedIn = nil
    }

    /// The account says the sign-in is no good: the person leaves, the notebook stays.
    func rejected() {
        harness.coordinator.leave(userId: signedIn)
        signedIn = nil
    }

    func setCvd(_ value: String) { defaults.set(value, forKey: "ihCvdMode") }
    func setScale(_ value: Double) { defaults.set(value, forKey: "ihLyricsTextScale") }
}

@MainActor
@Suite("Who the display settings belong to (#2300)", .serialized)
struct ProfileSyncOwnerRuleTests {
    @Test("T1: every one of the 19 sequences ends with the record, the device value and the sends the plan names (red if any one rule is dropped)")
    func nineteenSequences() async throws {
        // 1. Nobody ever; x set; A in.
        do {
            let s = try OwnerScenario(); s.setCvd("deuteranopia"); await s.signIn(1)
            #expect(s.holder == .held(1) && s.cvd == "deuteranopia" && s.sent.isEmpty, "row 1")
            // 2. then A changes to y.
            s.setCvd("tritanopia"); await s.run(1)
            #expect(s.holder == .held(1) && s.cvd == "tritanopia" && s.sentFor(1).map(\.key) == ["cvd"], "row 2")
        }
        // 3. A held, out; B in.
        do {
            let s = try OwnerScenario(); await s.signIn(1); s.setCvd("deuteranopia"); await s.run(1); s.signOut()
            let aSends = s.sent.count
            await s.signIn(2)
            #expect(s.holder == .held(2) && s.cvd == nil && s.sent.count == aSends, "row 3")
        }
        // 4. A held, out; x set by nobody signed in; A in.   5. the same, but B signs in.
        do {
            let s = try OwnerScenario(); await s.signIn(1); s.signOut(); s.setCvd("protanopia"); await s.signIn(1)
            #expect(s.holder == .held(1) && s.cvd == "protanopia" && s.sent.isEmpty, "row 4")
            let t = try OwnerScenario(); await t.signIn(1); t.signOut(); t.setCvd("protanopia"); await t.signIn(2)
            #expect(t.holder == .held(2) && t.cvd == nil && t.sent.isEmpty, "row 5")
        }
        // 6. Off: A sets x, out; B in, out; on: B in.
        do {
            let s = try OwnerScenario(); s.syncOn = false
            await s.signIn(1); s.setCvd("deuteranopia"); s.signOut()
            await s.signIn(2); s.signOut()
            s.syncOn = true; await s.signIn(2)
            #expect(s.holder == .held(2) && s.cvd == "deuteranopia" && s.sent.isEmpty, "row 6")
        }
        // 7. Off: A sets x, out; on: B in.   8. Off: A sets x, 401; on: B in.
        do {
            let s = try OwnerScenario(); s.syncOn = false
            await s.signIn(1); s.setCvd("deuteranopia"); s.signOut(); s.syncOn = true; await s.signIn(2)
            #expect(s.holder == .held(2) && s.cvd == nil && s.sent.isEmpty, "row 7")
            let t = try OwnerScenario(); t.syncOn = false
            await t.signIn(1); t.setCvd("deuteranopia"); t.rejected(); t.syncOn = true; await t.signIn(2)
            #expect(t.holder == .held(2) && t.cvd == nil && t.sent.isEmpty, "row 8")
        }
        // 9. A held, sets x, 401 before sending; A in.
        do {
            let s = try OwnerScenario(); await s.signIn(1); s.setCvd("deuteranopia"); s.rejected(); await s.signIn(1)
            #expect(s.holder == .held(1) && s.cvd == "deuteranopia" && s.sentFor(1).map(\.key) == ["cvd"], "row 9")
        }
        // 10. A held, 401; somebody sets y; A in.
        do {
            let s = try OwnerScenario(); s.setCvd("protanopia"); await s.signIn(1); s.rejected(); s.setCvd("tritanopia"); await s.signIn(1)
            #expect(s.holder == .held(1) && s.cvd == "protanopia" && s.sent.isEmpty, "row 10")
        }
        // 11. A held, unsent x, 401; B in, changes y, out; A in.
        do {
            let s = try OwnerScenario(); await s.signIn(1); s.setCvd("deuteranopia"); s.rejected()
            await s.signIn(2); s.setScale(1.5); await s.run(2); s.signOut()
            await s.signIn(1)
            #expect(s.holder == .held(1) && s.cvd == "deuteranopia", "row 11")
            #expect(s.sentFor(1).map(\.key) == ["cvd"] && s.sentFor(2).map(\.key) == ["textScale"], "row 11 sends")
        }
        // 12. Off: A out; B sets x, out; on: A in.
        do {
            let s = try OwnerScenario(); s.syncOn = false
            await s.signIn(1); s.signOut(); await s.signIn(2); s.setCvd("deuteranopia"); s.signOut()
            s.syncOn = true; await s.signIn(1)
            #expect(s.holder == .held(1) && s.cvd == nil && s.sent.isEmpty, "row 12")
        }
        // 13. A held; sync goes off; A sets x; sync on again.
        do {
            let s = try OwnerScenario(); await s.signIn(1)
            s.syncOn = false; s.setCvd("deuteranopia"); s.syncOn = true; await s.run(1)
            #expect(s.holder == .held(1) && s.cvd == "deuteranopia" && s.sentFor(1).map(\.key) == ["cvd"], "row 13")
        }
        // 14. A held, app closed and opened, still signed in.
        do {
            let s = try OwnerScenario(); await s.signIn(1); s.setCvd("deuteranopia")
            let reopened = ProfileSyncCoordinator(schema: try ProfileSchema.bundled(), defaults: s.defaults)
            #expect(s.holder == .held(1), "row 14 holder")
            #expect(reopened.unsentChanges(userId: nil).map(\.id) == ["appearance.cvd"], "row 14 unsent")
        }
        // 15. A held, signed out by an unseen route; x set; A or B in.
        do {
            let s = try OwnerScenario(); await s.signIn(1); s.rejected(); s.setCvd("deuteranopia"); await s.signIn(2)
            #expect(s.cvd == nil && s.sent.isEmpty, "row 15 B")
            let t = try OwnerScenario(); await t.signIn(1); t.rejected(); t.setCvd("deuteranopia"); await t.signIn(1)
            #expect(t.cvd == nil && t.sent.isEmpty, "row 15 A")
        }
        // 16. B signed in but not yet known; sets x; then known.
        do {
            let s = try OwnerScenario(); await s.signIn(1); s.signOut(); s.setCvd("deuteranopia"); await s.run(2)
            #expect(s.holder == .held(2) && s.cvd == nil && s.sent.isEmpty, "row 16 A had left")
            let t = try OwnerScenario(); t.setCvd("deuteranopia"); await t.run(2)
            #expect(t.holder == .held(2) && t.cvd == "deuteranopia" && t.sent.isEmpty, "row 16 nobody left")
        }
        // 17. A chooses "Sign out anyway" with unsent x; A in again.
        do {
            let s = try OwnerScenario(); await s.signIn(1); s.setCvd("deuteranopia")
            let agreed = s.harness.coordinator.unsentChanges(userId: 1)
            #expect(agreed.map(\.id) == ["appearance.cvd"], "row 17 counted before the sign-out")
            s.signOut(agreed: agreed); await s.signIn(1)
            #expect(s.holder == .held(1) && s.cvd == "deuteranopia" && s.sent.isEmpty, "row 17")
        }
        // 18. A's run is still going; A out; B in: A's late answer is refused.
        do {
            let s = try OwnerScenario(); await s.signIn(1); s.signOut(); await s.signIn(2)
            #expect(s.harness.coordinator.land([], ProfileSyncState(), userId: 1, stillCurrent: { true }) == false, "row 18")
        }
        // 19. A's account is deleted (everything of A cleared); B in.
        do {
            let s = try OwnerScenario(); await s.signIn(1); s.setCvd("deuteranopia"); s.signOut(); await s.signIn(2)
            #expect(s.holder == .held(2) && s.cvd == nil && s.sentFor(2).isEmpty, "row 19")
        }
    }

    private enum Step: CaseIterable { case inA, inB, out, rejected, change, switchSync }

    @Test("T2: every order of up to four steps (A in, B in, out, 401, change a value, switch sync): nothing is ever sent for anyone but the person who made the change (red if leaving records 'held', claiming returns, or the 401 route skips leaving)")
    func everyOrder() async throws {
        var checked = 0
        var orders: [[Step]] = [[]]
        for _ in 0..<4 { orders += orders.filter { $0.count == (orders.map(\.count).max() ?? 0) }.flatMap { order in Step.allCases.map { order + [$0] } } }
        for order in orders where !order.isEmpty {
            let s = try OwnerScenario()
            var setters: [String: Int?] = [:]
            var changes = 0
            for step in order {
                switch step {
                case .inA, .inB:
                    guard s.signedIn == nil else { continue }
                    await s.signIn(step == .inA ? 1 : 2)
                case .out: s.signOut()
                case .rejected: s.rejected()
                case .change:
                    changes += 1
                    if changes % 2 == 1 { let value = 1.0 + Double(changes) / 10; s.setScale(value); setters["textScale:\(value)"] = .some(s.signedIn) }
                    else { let word = ["protanopia", "deuteranopia", "tritanopia"][changes % 3]; s.setCvd(word); setters["cvd:\(word)"] = .some(s.signedIn) }
                    if s.syncOn, let person = s.signedIn { await s.run(person) }
                case .switchSync:
                    s.syncOn.toggle()
                    if s.syncOn, let person = s.signedIn { await s.run(person) }
                }
            }
            for (person, change) in s.sent {
                #expect(change.operation == .set, "a delete was sent in \(order)")
                let key = change.key + ":" + String(describing: change.value.map { value -> String in
                    if case .double(let number) = value { return String(number) }
                    if case .string(let text) = value { return text }
                    return "?"
                } ?? "")
                #expect(setters[key] == .some(person), "\(key) was sent for person \(person) in \(order)")
            }
            s.defaults.removePersistentDomain(forName: s.harness.suiteName)
            checked += 1
        }
        #expect(checked > 1000)
    }

    @Test("T6: after 'Sign out anyway' a later change is kept and the agreed one goes, even when a late landing renumbers the queue (red if matching by number returns)")
    func agreedChangesMatchByValue() {
        // swiftlint:disable:next force_unwrapping
        let defaults = UserDefaults(suiteName: "ih-agreed-\(UUID().uuidString)")!
        let store = ProfileSyncStateStore(defaults: defaults)
        let coordinator = ProfileSyncCoordinator(schema: try? ProfileSchema.bundled(), defaults: defaults)
        var state = ProfileSyncState()
        state.outbox["appearance.theme"] = ProfileOutboxItem(operation: "set", value: .string("dark"), seq: 1)
        let agreed = state.agreedChanges
        // A late landing re-queued the same agreed change under a higher number, and a later change followed.
        state.outbox["appearance.theme"] = ProfileOutboxItem(operation: "set", value: .string("dark"), seq: 5)
        state.outbox["appearance.cvd"] = ProfileOutboxItem(operation: "set", value: .string("tritanopia"), seq: 6)
        store.save(state, userId: 7)
        coordinator.forget(userId: 7, discarding: agreed)
        #expect(Set(store.load(userId: 7).outbox.keys) == ["appearance.cvd"])
        // A different value for the same setting is not the agreed change and stays.
        state.outbox["appearance.theme"] = ProfileOutboxItem(operation: "set", value: .string("light"), seq: 7)
        store.save(state, userId: 7)
        coordinator.forget(userId: 7, discarding: agreed)
        #expect(Set(store.load(userId: 7).outbox.keys) == ["appearance.cvd", "appearance.theme"])
    }
}
