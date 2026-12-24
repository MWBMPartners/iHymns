// ProjectionBackdrop.swift
// IHDesign
//
// ELI5: The choice of "what is behind the words" on the big screen. Black is the default. There are
// three more: a deep warm one, a deep blue one, and one LIGHT one (dark words on a pale page). Each
// backdrop brings its own set of word colours, so the words are always easy to read on it. The phone's
// theme menu picks from this list; the list is the only place the backdrops are named, so the menu and
// the TV can never disagree.
//
// DETAILED (#2338, plan L2, D-043 item 4): the colour numbers live here (a colour file, like
// `IHProjectionPalette.swift`) and nowhere in a screen file. Every foreground colour of every backdrop in
// every colour set must be at least 7:1 on that backdrop's background; `ProjectionBackdropTests` checks
// each backdrop LISTED FROM THE ENUM (`allCases`), and `tests/test-apple-tv-backdrops.js` fails if a
// backdrop is added without being covered. The backdrop ids ("default", "warm", "cool", "light") are the
// theme names the phone remote already sends in `setAppearance(theme:)`, kept short and never words.
//
// WORKING COLOURS: the brand redesign (#2298) has not landed, so the three tinted backdrops are
// placeholders chosen only for contrast. They are swapped for brand tokens when #2298 lands (one place:
// `ProjectionBackdrop.background` and `ProjectionBackdrop.palette(for:)` below). Nothing here should be
// read as final brand colour.
import Foundation

/// What sits behind the projected words.
public enum ProjectionBackdrop: String, Sendable, CaseIterable, Equatable {
    /// Black. The default, and what an unknown theme name falls back to.
    case `default`
    /// A very deep warm brown (working colour, pending the brand, #2298).
    case warm
    /// A very deep blue (working colour, pending the brand, #2298).
    case cool
    /// A pale page with dark words (working colour, pending the brand, #2298).
    case light

    /// The theme name the phone remote sends and the TV reports back (never words, never content).
    public var id: String { rawValue }

    /// The name people see in the phone's theme menu.
    public var title: String {
        switch self {
        case .default: "Black"
        case .warm: "Warm"
        case .cool: "Cool"
        case .light: "Light"
        }
    }

    /// True when the page is light (dark words, and a logo drawn for a dark ground must not be used).
    public var isLight: Bool { self == .light }

    /// The page colour.
    public var background: IHRGB {
        switch self {
        case .default: IHRGB(0, 0, 0)
        case .warm: IHRGB(0.11, 0.05, 0.03)
        case .cool: IHRGB(0.02, 0.05, 0.16)
        case .light: IHRGB(0.96, 0.95, 0.92)
        }
    }

    /// The backdrop for a theme name sent by a remote; anything unknown (including the older "highContrast",
    /// which is a colour set, not a backdrop) is black.
    public init(themeHint: String?) {
        self = ProjectionBackdrop(rawValue: themeHint ?? "") ?? .default
    }

    /// The colours for words on this backdrop in the given colour set.
    public func palette(for set: IHProjectionColourSet) -> IHProjectionPalette {
        switch self {
        case .default, .warm, .cool:
            // Dark pages are all near-black, so the existing light-on-dark sets read on them unchanged.
            let base = IHProjectionPalette.palette(for: set)
            return IHProjectionPalette(
                background: background, lyric: base.lyric, dimmedLyric: base.dimmedLyric,
                highlight: base.highlight, caption: base.caption)
        case .light:
            switch set {
            case .standard:
                return IHProjectionPalette(
                    background: background, lyric: IHRGB(0.04, 0.04, 0.04), dimmedLyric: IHRGB(0.30, 0.30, 0.30),
                    highlight: IHRGB(0.0, 0.2, 0.6), caption: IHRGB(0.25, 0.25, 0.25))
            case .highContrast:
                return IHProjectionPalette(
                    background: background, lyric: IHRGB(0, 0, 0), dimmedLyric: IHRGB(0.18, 0.18, 0.18),
                    highlight: IHRGB(0.0, 0.0, 0.7), caption: IHRGB(0.12, 0.12, 0.12))
            case .colourBlindSafe:
                // Blue/orange family again: a deep orange-brown, distinct for red-green colour-vision differences.
                return IHProjectionPalette(
                    background: background, lyric: IHRGB(0.04, 0.04, 0.04), dimmedLyric: IHRGB(0.28, 0.28, 0.28),
                    highlight: IHRGB(0.5, 0.2, 0.0), caption: IHRGB(0.25, 0.25, 0.25))
            }
        }
    }
}

extension IHProjectionPalette {
    /// The colours for a colour set on a backdrop (the plain `palette(for:)` is the black backdrop).
    public static func palette(for set: IHProjectionColourSet, backdrop: ProjectionBackdrop) -> IHProjectionPalette {
        backdrop.palette(for: set)
    }
}
