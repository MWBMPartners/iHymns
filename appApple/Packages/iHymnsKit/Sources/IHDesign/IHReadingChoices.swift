// IHReadingChoices.swift
// IHDesign
//
// ELI5: The choices a person makes about how a song's words look: how big, which letter style, how
// much space between lines. They live here, as plain values with no screen in them, so every screen
// that shows words (and the "Aa" panel and Settings that change them) agrees on the same numbers.
//
// DETAILED: D-077 (letter style: Plain by default, Book, Dyslexia-friendly, all fonts that come with
// the device, D-031), D-078 (one "Aa" panel and pinching change size), D-027 (the words follow the
// phone's own text size, then the person's own scale on top) and #2380 (starting size about 20 points
// on a phone, 22 on larger screens). Which preferences travel with the account:
//   - `ihLyricsTextScale`, `ihDyslexiaReadingModeEnabled`, `ihLyricsShowChords` are registry settings
//     (`reading.textScale`, `reading.dyslexia`, `reading.showChords`) and follow the person;
//   - `ihLyricsBookStyle` and `ihLyricsLineSpacing` are DEVICE-ONLY (not in the shared registry), and the
//     screens that show them say "This device only".
import Foundation

/// The letter style of a song's words (D-077).
///
/// ELI5: "Plain, Book or Dyslexia-friendly?"
public enum IHReadingStyleChoice: String, Sendable, CaseIterable, Identifiable {
    case plain, book, dyslexiaFriendly
    public var id: String { rawValue }

    /// The name the screens show.
    public var title: String {
        switch self {
        case .plain: "Plain"
        case .book: "Book"
        case .dyslexiaFriendly: "Dyslexia-Friendly"
        }
    }

    /// Reads the two stored flags. Dyslexia-friendly wins over Book, because it is the older, shared setting.
    public init(dyslexia: Bool, book: Bool) {
        self = dyslexia ? .dyslexiaFriendly : (book ? .book : .plain)
    }

    /// The two flags to store for this choice.
    public var flags: (dyslexia: Bool, book: Bool) {
        (self == .dyslexiaFriendly, self == .book)
    }

    /// The reading mode the lyric views draw with.
    public var readingMode: IHReadingMode {
        switch self {
        case .plain: .plain
        case .book: .book
        case .dyslexiaFriendly: .dyslexiaFriendly
        }
    }
}

/// How much extra space sits between wrapped lines (device-only, D-078).
public enum IHLineSpacing: String, Sendable, CaseIterable, Identifiable {
    case standard, roomy, wide
    public var id: String { rawValue }

    public var title: String {
        switch self {
        case .standard: "Standard"
        case .roomy: "Roomy"
        case .wide: "Wide"
        }
    }

    /// Points added on top of the reading style's own line spacing.
    public var extraPoints: CGFloat {
        switch self {
        case .standard: 0
        case .roomy: 4
        case .wide: 8
        }
    }

    /// An unknown or missing stored word means Standard.
    public init(stored: String?) {
        self = stored.flatMap(IHLineSpacing.init(rawValue:)) ?? .standard
    }
}

/// The `UserDefaults` keys of the reading choices, kept in one place.
public enum IHReadingKeys {
    /// Registry setting `reading.textScale`.
    public static let textScale = "ihLyricsTextScale"
    /// Registry setting `reading.showChords`.
    public static let showChords = "ihLyricsShowChords"
    /// Registry setting `reading.dyslexia`.
    public static let dyslexia = "ihDyslexiaReadingModeEnabled"
    /// Device-only: the Book letter style.
    public static let bookStyle = "ihLyricsBookStyle"
    /// Device-only: the extra line spacing.
    public static let lineSpacing = "ihLyricsLineSpacing"
    /// Device-only: whether the song buttons hide while scrolling down (D-094). On unless turned off.
    public static let fadeButtons = "ihFadeSongButtons"
    /// Device-only: whether the screen stays awake while a song is open (D-102). On unless turned off.
    public static let keepAwake = "ihKeepScreenAwakeOnSong"
}

/// Sizes of a song's words.
public enum IHReadingSize {
    /// The starting size (points) before Dynamic Type and the person's own scale: about 20 on a phone.
    public static let phoneBase: CGFloat = 20
    /// The starting size on larger screens (iPad, Mac, Vision).
    public static let largeScreenBase: CGFloat = 22
    public static let minScale = 0.75
    public static let maxScale = 2.0
    /// One step of the bigger/smaller commands (the Mac View menu).
    public static let step = 0.1
    /// One step of the size slider: 0.05 from 0.75 lands exactly on 100% and 200% (0.1 never reached 100%).
    public static let sliderStep = 0.05

    public static func base(isCompactWidth: Bool) -> CGFloat { isCompactWidth ? phoneBase : largeScreenBase }

    /// Keeps a scale inside the allowed range (and rounds off tiny drift from repeated steps).
    public static func clamped(_ scale: Double) -> Double {
        (min(max(scale, minScale), maxScale) * 100).rounded() / 100
    }

    /// A step that would jump over 100% stops on it, so normal size can always be reached with the buttons.
    public static func bigger(_ scale: Double) -> Double {
        let next = clamped(scale + step)
        return scale < 1 && next > 1 ? 1 : next
    }
    public static func smaller(_ scale: Double) -> Double {
        let next = clamped(scale - step)
        return scale > 1 && next < 1 ? 1 : next
    }

    /// The scale after a pinch: the scale the pinch started from times how far the fingers moved.
    public static func pinched(from start: Double, magnification: Double) -> Double {
        clamped(start * magnification)
    }
}
