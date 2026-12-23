// WatchServiceDisplay.swift
// IHLive/WatchRelay
//
// ELI5: The plain words and rules behind the watch's service screen: what the big line says ("Song 3 of 7"),
// what VoiceOver reads out, whether Previous and Next can be pressed, and how far the Digital Crown has to turn
// before it counts as one page. No view, no watch: so the real code can be tested on any Mac.
//
// DETAILED (#2305 phase A4; decisions D-037 and D-038; public-domain titles D-017..D-020). The watch never sees
// a raw song title: `WatchServiceRun.nextLine` arrives already worded by the phone from a title that passed
// `ServicePaging.visibleTitle`, so "Next: song 4 of 7" is what a limited build shows. The words here only
// arrange those two facts.
import Foundation

/// Which way a service step goes (the watch's Previous / Next, or one Digital Crown notch).
public enum WatchServiceStep: Sendable, Equatable {
    case previous
    case next
}

/// The words and enabled states for one service screen.
public struct WatchServiceDisplay: Sendable, Equatable {
    public let run: WatchServiceRun

    public init(_ run: WatchServiceRun) { self.run = run }

    /// "Song 3 of 7".
    public var positionText: String { "Song \(run.position) of \(run.total)" }
    /// "Next: Amazing Grace", "Next: song 4 of 7" (no title), or "Last song".
    public var nextText: String { run.nextLine }
    public var canPrevious: Bool { run.position > 1 }
    public var canNext: Bool { run.position < run.total }
    /// One sentence for VoiceOver, read as a single element.
    public var accessibilityLabel: String { "\(positionText). \(nextText)" }
    public let previousLabel = "Previous song"
    public let nextLabel = "Next song"
    /// What VoiceOver announces after a step, so a person who is not looking sees nothing yet still knows.
    public var announcement: String { accessibilityLabel }

    /// The notice for a refused step. `nil` for reasons the screen already covers.
    public static func notice(for reason: WatchRelayReply.Reason?) -> String? {
        switch reason {
        case .atStart: return "This is the first song."
        case .atEnd: return "This is the last song."
        case .noService: return "No service is open on your iPhone."
        default: return nil
        }
    }
}

/// Turns Digital Crown readings into whole steps. One full notch (1.0 of crown value) is one song, never
/// several, so a quick flick cannot skip a hymn the congregation is about to sing.
public struct CrownPager: Sendable, Equatable {
    private var anchor: Double

    public init(anchor: Double = 0) { self.anchor = anchor }

    /// Feed each new crown reading; returns the step to take now, if any. At most ONE step per reading: a flick
    /// that moves the crown by five notches pages once, then re-anchors.
    public mutating func consume(_ value: Double) -> WatchServiceStep? {
        guard value.isFinite else { return nil }
        if value - anchor >= 1 {
            anchor = value
            return .next
        }
        if anchor - value >= 1 {
            anchor = value
            return .previous
        }
        return nil
    }
}
