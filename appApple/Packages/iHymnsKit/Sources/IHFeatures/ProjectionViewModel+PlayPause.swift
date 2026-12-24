// ProjectionViewModel+PlayPause.swift
// IHFeatures
//
// ELI5: What the Play/Pause button on the Siri Remote does. A quick press goes to the next
// section. Holding it blanks the screen. While the screen is blank, a quick press brings the
// words back and does NOT move on. Nothing blanks the screen on a quick press any more, so a
// thumb resting on the button mid-hymn cannot black out the room (#2339, D-043 choice 5).
//
// DETAILED: the press timing lives in `PlayPausePressTracker` (pure, so it can be tested without
// a TV) and the one UIKit view that watches the real button is `TVPlayPausePressView`. This file
// only decides what each kind of press MEANS, so the TV view, a test and any later driver share
// one answer.
import Foundation
import IHLive

/// A press of the Siri Remote's Play/Pause button, already sorted into short or long.
public enum PlayPausePress: Sendable, Equatable {
    case short
    case long
}

/// What a Play/Pause press did.
public enum PlayPauseOutcome: Sendable, Equatable {
    /// Moved to the next section.
    case advanced
    /// The screen was blank; the words are back and nothing moved on.
    case restoredWords
    /// The screen is now blank.
    case blanked
    /// Nothing to do (a long press while already blank).
    case ignored
}

extension ProjectionViewModel {
    /// Applies one Play/Pause press.
    ///
    /// - Parameter advance: how to go to the next section. The TV passes a closure that walks the
    ///   pages of a long verse first; when `nil` the model simply moves to the next section.
    @discardableResult
    public func handlePlayPause(_ press: PlayPausePress, advance: (() -> Void)? = nil) -> PlayPauseOutcome {
        switch press {
        case .short:
            if displayState == .blackout {
                setDisplayState(.lyrics)
                return .restoredWords
            }
            if let advance { advance() } else { nextComponent() }
            return .advanced
        case .long:
            if displayState == .blackout { return .ignored }
            setDisplayState(.blackout)
            return .blanked
        }
    }
}

/// Tells a short press from a long one, so one physical press can never be both.
///
/// The view calls `down()` when the button goes down, `holdElapsed()` when the hold time passes,
/// and `up()` when it is released. A press that already counted as long gives nothing on release.
struct PlayPausePressTracker: Equatable {
    /// How long the button must be held to count as a long press.
    static let holdDuration: Duration = .milliseconds(600)

    private(set) var isDown = false
    private(set) var longFired = false

    mutating func down() {
        guard !isDown else { return }
        isDown = true
        longFired = false
    }

    /// The hold time passed while the button was still down: the long press, once.
    mutating func holdElapsed() -> PlayPausePress? {
        guard isDown, !longFired else { return nil }
        longFired = true
        return .long
    }

    /// The button was released: a short press unless the long one already happened.
    mutating func up() -> PlayPausePress? {
        guard isDown else { return nil }
        defer { isDown = false; longFired = false }
        return longFired ? nil : .short
    }

    /// The system took the press away: nothing happens.
    mutating func cancel() {
        isDown = false
        longFired = false
    }
}
