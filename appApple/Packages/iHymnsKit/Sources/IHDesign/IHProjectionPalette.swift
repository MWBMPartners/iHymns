// IHProjectionPalette.swift
// IHDesign
//
// ELI5: The colours the big screen uses for words, labels and the corner caption. There are three
// sets: the normal one, a high-contrast one, and one chosen so people who confuse red and green can
// still tell the sung line from the rest. The numbers sit here (the colour file) and nowhere else, so
// a test can check that every pair is easy enough to read (7 to 1 or better, the strictest level).
//
// DETAILED (#2337, plan L1, D-043): colours are stored as plain red/green/blue numbers so the contrast
// maths in `IHContrast` can be tested without drawing anything. The sung line is never marked by
// colour alone: the canvas also makes it bold and dims the others (see `ProjectionCanvasView`). Final
// brand colours arrive with #2298 (L2); until then these are working values, all on black.
import SwiftUI

/// A colour as three 0...1 numbers, with the WCAG contrast maths.
public struct IHRGB: Sendable, Equatable {
    public let red: Double
    public let green: Double
    public let blue: Double

    public init(_ red: Double, _ green: Double, _ blue: Double) {
        self.red = red
        self.green = green
        self.blue = blue
    }

    public var color: Color { Color(red: red, green: green, blue: blue) }

    /// WCAG 2.x relative luminance.
    public var luminance: Double {
        func lin(_ c: Double) -> Double { c <= 0.03928 ? c / 12.92 : pow((c + 0.055) / 1.055, 2.4) }
        return 0.2126 * lin(red) + 0.7152 * lin(green) + 0.0722 * lin(blue)
    }

    /// WCAG contrast ratio (1...21) between two colours, order-independent.
    public static func contrast(_ a: IHRGB, _ b: IHRGB) -> Double {
        let (hi, lo) = (max(a.luminance, b.luminance), min(a.luminance, b.luminance))
        return (hi + 0.05) / (lo + 0.05)
    }
}

/// Which colour set the projection uses.
public enum IHProjectionColourSet: String, Sendable, CaseIterable, Equatable {
    case standard
    case highContrast
    case colourBlindSafe
}

/// The colours for one set. Every text colour is checked against `background` by tests.
public struct IHProjectionPalette: Sendable, Equatable {
    public let background: IHRGB
    /// The words.
    public let lyric: IHRGB
    /// Lines other than the sung one (still readable: 7:1).
    public let dimmedLyric: IHRGB
    /// The sung line and the small verse/chorus label.
    public let highlight: IHRGB
    /// The corner caption.
    public let caption: IHRGB

    /// Every foreground colour, for the contrast tests.
    public var foregrounds: [IHRGB] { [lyric, dimmedLyric, highlight, caption] }

    public static func palette(for set: IHProjectionColourSet) -> IHProjectionPalette {
        let black = IHRGB(0, 0, 0)
        switch set {
        case .standard:
            return IHProjectionPalette(
                background: black, lyric: IHRGB(1, 1, 1), dimmedLyric: IHRGB(0.62, 0.62, 0.62),
                highlight: IHRGB(0.59, 0.73, 1.0), caption: IHRGB(0.75, 0.75, 0.75))
        case .highContrast:
            return IHProjectionPalette(
                background: black, lyric: IHRGB(1, 1, 1), dimmedLyric: IHRGB(0.78, 0.78, 0.78),
                highlight: IHRGB(1, 1, 0), caption: IHRGB(0.88, 0.88, 0.88))
        case .colourBlindSafe:
            // Blue/orange family: stays distinct for the common red-green colour-vision differences.
            return IHProjectionPalette(
                background: black, lyric: IHRGB(1, 1, 1), dimmedLyric: IHRGB(0.66, 0.66, 0.66),
                highlight: IHRGB(1.0, 0.78, 0.24), caption: IHRGB(0.75, 0.75, 0.75))
        }
    }
}
