// TVIdlePolicy.swift
// IHAppSupport
//
// ELI5: The rules for the Apple TV staying awake. While a song, a blackout, a logo or a followed
// service is up, the TV must not start its screensaver. When nothing has been chosen for about five
// minutes, we show a quiet iHymns screen and let Apple's own screensaver take over later. And if a song
// has been left up for four hours with nobody touching anything (and no service running), we let the
// TV rest too, so a TV left on all week does not burn a verse into the panel.
//
// DETAILED: #2342 (I1, D-043 choice 9). `TVIdlePolicy.decide` is a pure function of three facts and
// "seconds since the last button press"; `TVIdleController` feeds it a clock that is INJECTED, so tests
// move time by hand and never wait. The controller holds the screen awake through the shared
// `KeepAwakeLedger` under its own owner name, and ALWAYS lets go on `release()` (leaving the screen),
// on the app going inactive and on a sign-out or scope change (the screen calls `release()` for those).
// The idle screen shows no song names and no personal data by construction: the policy never sees any.
import Foundation
import Observation

public enum TVIdlePolicy {
    /// About five minutes with nothing chosen, then the quiet screen.
    public static let idleScreenDelay: TimeInterval = 5 * 60
    /// A song left up with no button press and no service for this long: let the TV rest.
    public static let songHoldLimit: TimeInterval = 4 * 60 * 60

    public struct Decision: Equatable, Sendable {
        public let holdAwake: Bool
        public let showIdleScreen: Bool
    }

    /// - Parameters:
    ///   - showingSomething: a song, a blackout, a logo or an open picker is on this TV.
    ///   - isFollowing: a live service is being followed (always stays awake; never idle).
    ///   - secondsSinceInput: time since the last button press or change of what is shown.
    public static func decide(showingSomething: Bool, isFollowing: Bool, secondsSinceInput: TimeInterval) -> Decision {
        if isFollowing { return Decision(holdAwake: true, showIdleScreen: false) }
        if showingSomething { return Decision(holdAwake: secondsSinceInput < songHoldLimit, showIdleScreen: false) }
        let idle = secondsSinceInput >= idleScreenDelay
        return Decision(holdAwake: !idle, showIdleScreen: idle)
    }
}

@MainActor
@Observable
public final class TVIdleController {
    /// True while the quiet "idle" screen should be showing.
    public private(set) var showsIdleScreen = false

    @ObservationIgnored private let owner: String
    @ObservationIgnored private let ledger: KeepAwakeLedger
    @ObservationIgnored private let now: () -> Date
    @ObservationIgnored private var lastInput: Date
    @ObservationIgnored private var showingSomething = false
    @ObservationIgnored private var isFollowing = false
    @ObservationIgnored private var sceneActive = true
    /// Set by `release()`: nothing may hold the TV awake again until the screen reports in again.
    @ObservationIgnored private var hasLeft = true

    public init(owner: String, ledger: KeepAwakeLedger = .shared, now: @escaping () -> Date = Date.init) {
        self.owner = owner
        self.ledger = ledger
        self.now = now
        self.lastInput = now()
    }

    /// The screen reports what is on it. A change of what is shown counts as activity.
    public func update(showingSomething: Bool, isFollowing: Bool = false) {
        if hasLeft || showingSomething != self.showingSomething || isFollowing != self.isFollowing { lastInput = now() }
        self.showingSomething = showingSomething
        self.isFollowing = isFollowing
        hasLeft = false
        apply()
    }

    /// Any button press (the idle screen wakes on any button).
    public func noteInput() {
        guard !hasLeft else { return }
        lastInput = now()
        apply()
    }

    /// Called every few seconds by the screen's timer, and by tests after moving the clock.
    public func tick() {
        guard !hasLeft else { return }
        apply()
    }

    /// The app going to the background lets go; coming back picks up where it was.
    public func setSceneActive(_ active: Bool) {
        sceneActive = active
        if active { if !hasLeft { lastInput = now() } }
        apply()
    }

    /// Leaving the screen, signing out, or a change of what this TV may show: always lets go.
    public func release() {
        hasLeft = true
        showsIdleScreen = false
        ledger.release(owner)
    }

    private func apply() {
        guard !hasLeft, sceneActive else {
            showsIdleScreen = false
            ledger.release(owner)
            return
        }
        let decision = TVIdlePolicy.decide(
            showingSomething: showingSomething, isFollowing: isFollowing,
            secondsSinceInput: now().timeIntervalSince(lastInput))
        showsIdleScreen = decision.showIdleScreen
        if decision.holdAwake { ledger.hold(owner) } else { ledger.release(owner) }
    }
}
