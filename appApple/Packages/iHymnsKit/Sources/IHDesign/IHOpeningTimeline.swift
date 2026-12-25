// IHOpeningTimeline.swift
// iHymns — IHDesign
//
// Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: the stopwatch of the opening: "at 1.2 seconds the board is here, the cards are there".
//
// DETAILED: decisions D-050, D-051, D-056, D-057 (issues #2298, #2275). The numbers are copied from
// the brand kit's `svg/reveal-animated.svg` (2.5 s; `keyTimes` as a share of the whole, `keySplines`
// as the easing between two key times, exactly as SVG animation defines them). This file is pure
// maths with no drawing, so the tests can check it and the guard can read it.
// https://www.w3.org/TR/SVG11/animate.html#KeySplinesAttribute
import Foundation

/// How the opening plays.
public enum IHOpeningMode: Sendable, Equatable {
    /// The full 2.5 second movement.
    case full
    /// A still picture that holds and then fades (Reduce Motion, and the Apple Watch).
    case still(hold: Double, fade: Double)

    /// Reduce Motion on every platform but the Watch: still for 0.8 s, fade for 0.4 s.
    public static let reducedMotion = IHOpeningMode.still(hold: 0.8, fade: 0.4)
    /// Apple Watch: a very short still with a fade (0.5 s + 0.3 s), whatever the Reduce Motion setting.
    public static let watch = IHOpeningMode.still(hold: 0.5, fade: 0.3)

    /// Which mode to use. The Watch always gets the still; everyone else gets it only on Reduce Motion.
    public static func choose(reduceMotion: Bool, isWatch: Bool) -> IHOpeningMode {
        if isWatch { return .watch }
        return reduceMotion ? .reducedMotion : .full
    }

    /// Total length in seconds. Never more than 2.5 (D-051).
    public var duration: Double {
        switch self {
        case .full: IHOpeningTimeline.duration
        case let .still(hold, fade): hold + fade
        }
    }
}

/// Everything the drawing needs at one moment. Distances are in the kit's units (the opening is 400 tall).
public struct IHOpeningFrame: Equatable, Sendable {
    /// Opacity of the whole opening (cover and all). 1 until the very end, then 0.
    public var wholeOpacity: Double
    /// Up/down shift of the cover and everything on it: a small dip, then the lift away.
    public var liftY: Double
    /// Opacity of the board and name group as it first appears.
    public var contentOpacity: Double
    public var boardOpacity: Double
    public var iOffsetX: Double
    public var iOpacity: Double
    public var hOffsetX: Double
    public var hOpacity: Double
    public var nameOpacity: Double
}

public enum IHOpeningTimeline {
    /// Seconds for the full movement.
    public static let duration: Double = 2.5

    /// How far the dip goes down before the lift, in units (the kit's `0 7`).
    public static let dipUnits: Double = 7

    private struct Spline { let x1, y1, x2, y2: Double }
    private static let linear = Spline(x1: 0, y1: 0, x2: 1, y2: 1)
    private static let slide = Spline(x1: 0.2, y1: 0.7, x2: 0.3, y2: 1)

    private struct Track {
        let times: [Double]
        let values: [Double]
        let splines: [Spline]

        func value(at p: Double) -> Double {
            if p <= times[0] { return values[0] }
            for i in 1..<times.count where p <= times[i] {
                let span = times[i] - times[i - 1]
                guard span > 0 else { return values[i] }
                let u = (p - times[i - 1]) / span
                let eased = IHOpeningTimeline.ease(u, splines[i - 1])
                return values[i - 1] + (values[i] - values[i - 1]) * eased
            }
            return values[values.count - 1]
        }
    }

    /// The cubic Bézier easing of SVG `keySplines`: given the share of time `u`, find the share of the way.
    private static func ease(_ u: Double, _ s: Spline) -> Double {
        if s.x1 == s.y1 && s.x2 == s.y2 { return u }
        func bez(_ t: Double, _ a: Double, _ b: Double) -> Double {
            let m = 1 - t
            return 3 * m * m * t * a + 3 * m * t * t * b + t * t * t
        }
        var lo = 0.0, hi = 1.0
        for _ in 0..<32 {
            let mid = (lo + hi) / 2
            if bez(mid, s.x1, s.x2) < u { lo = mid } else { hi = mid }
        }
        return bez((lo + hi) / 2, s.y1, s.y2)
    }

    /// The frame `progress` of the way (0...1) through the full movement. `liftUnits` is how far up the
    /// cover must travel to leave the screen completely (the kit's 560 fits a square; a tall phone needs more).
    public static func frame(progress rawProgress: Double, liftUnits: Double) -> IHOpeningFrame {
        let p = min(max(rawProgress, 0), 1)
        let whole = Track(times: [0, 0.996, 1], values: [1, 1, 0], splines: [linear, linear])
        let lift = Track(
            times: [0, 0.62, 0.688, 0.968, 1],
            values: [0, 0, dipUnits, -liftUnits, -liftUnits],
            splines: [
                Spline(x1: 0.3, y1: 0, x2: 0.5, y2: 1), Spline(x1: 0.55, y1: 0, x2: 0.9, y2: 0.45), linear, linear,
            ]
        )
        let content = Track(times: [0, 0.032, 0.152, 1], values: [0, 0, 1, 1], splines: [linear, linear, linear])
        let board = Track(times: [0, 0.04, 0.14, 1], values: [0, 0, 1, 1], splines: [linear, linear, linear])
        let iX = Track(times: [0, 0.14, 0.3, 1], values: [-30, -30, 0, 0], splines: [slide, slide, slide])
        let iOp = Track(times: [0, 0.14, 0.212, 1], values: [0, 0, 1, 1], splines: [linear, linear, linear])
        let hX = Track(times: [0, 0.24, 0.4, 1], values: [30, 30, 0, 0], splines: [slide, slide, slide])
        let hOp = Track(times: [0, 0.24, 0.312, 1], values: [0, 0, 1, 1], splines: [linear, linear, linear])
        let name = Track(times: [0, 0.4, 0.54, 1], values: [0, 0, 1, 1], splines: [linear, linear, linear])
        return IHOpeningFrame(
            wholeOpacity: whole.value(at: p), liftY: lift.value(at: p), contentOpacity: content.value(at: p),
            boardOpacity: board.value(at: p), iOffsetX: iX.value(at: p), iOpacity: iOp.value(at: p),
            hOffsetX: hX.value(at: p), hOpacity: hOp.value(at: p), nameOpacity: name.value(at: p)
        )
    }

    /// The still picture (everything in place) with the whole thing `fade` of the way to clear (0...1).
    public static func stillFrame(fade: Double) -> IHOpeningFrame {
        IHOpeningFrame(
            wholeOpacity: 1 - min(max(fade, 0), 1), liftY: 0, contentOpacity: 1, boardOpacity: 1,
            iOffsetX: 0, iOpacity: 1, hOffsetX: 0, hOpacity: 1, nameOpacity: 1
        )
    }

    /// The frame for `elapsed` seconds into `mode`.
    public static func frame(elapsed: Double, mode: IHOpeningMode, liftUnits: Double) -> IHOpeningFrame {
        switch mode {
        case .full:
            return frame(progress: elapsed / duration, liftUnits: liftUnits)
        case let .still(hold, fade):
            return stillFrame(fade: fade > 0 ? (elapsed - hold) / fade : 1)
        }
    }
}
