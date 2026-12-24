// ProjectionStyle.swift
// IHFeatures
//
// ELI5: The "look" of projected words in one small value: centred, how wide the side margins are, which
// colour set, and whether long verses may be split over pages. The TV and a phone's outside screen both
// pass one, so they share one look but can differ in the small things.
//
// DETAILED (#2337, plan L1, D-043): pure value, no views. The 80-point side margin is fixed by the
// plan (about 80 points, Apple's guidance for TV-safe edges); `tests/test-apple-tv-projection.js`
// pins it. `allowsPaging` is off for the phone's outside screen because the phone presenter has no
// "next page" key yet: there a long verse shrinks further instead of being split.
import IHDesign
import Foundation
import SwiftUI

public struct ProjectionStyle: Sendable, Equatable {
    /// Side margin in points (TV-safe edge).
    public var sideMargin: CGFloat
    /// Top and bottom margin in points.
    public var verticalMargin: CGFloat
    /// Colour set used when the system's Increase Contrast is off.
    public var colourSet: IHProjectionColourSet
    /// What is behind the words (black by default; the phone's theme menu chooses, #2338).
    public var backdrop: ProjectionBackdrop
    /// How long the corner caption stays before it fades.
    public var captionHold: Duration
    /// Smallest the words may shrink to (fraction of the full size) before a verse is split into pages.
    public var minimumScale: CGFloat
    /// Whether a verse that still does not fit is split into pages.
    public var allowsPaging: Bool

    public init(
        sideMargin: CGFloat = 80, verticalMargin: CGFloat = 60,
        colourSet: IHProjectionColourSet = .standard, captionHold: Duration = .seconds(5),
        minimumScale: CGFloat = 0.6, allowsPaging: Bool = true, backdrop: ProjectionBackdrop = .default
    ) {
        self.sideMargin = sideMargin
        self.verticalMargin = verticalMargin
        self.colourSet = colourSet
        self.backdrop = backdrop
        self.captionHold = captionHold
        self.minimumScale = minimumScale
        self.allowsPaging = allowsPaging
    }

    /// The Apple TV look.
    public static let tv = ProjectionStyle()

    /// A phone's outside screen: same look, no paging (shrinks instead).
    public static let phone = ProjectionStyle(minimumScale: 0.3, allowsPaging: false)

    /// The set to draw with: the system's Increase Contrast always wins.
    public func effectiveColourSet(increaseContrast: Bool) -> IHProjectionColourSet {
        increaseContrast ? .highContrast : colourSet
    }

    /// The colours to draw with: the backdrop's own set, in the effective colour set (Increase Contrast wins).
    public func palette(increaseContrast: Bool) -> IHProjectionPalette {
        .palette(for: effectiveColourSet(increaseContrast: increaseContrast), backdrop: backdrop)
    }

    /// True for a language written right to left (Arabic, Hebrew, Persian, Urdu...).
    public static func isRightToLeft(language: String) -> Bool {
        let code = language.trimmingCharacters(in: .whitespaces)
        guard !code.isEmpty else { return false }
        return Locale.Language(identifier: code).characterDirection == .rightToLeft
    }

    /// The corner caption: public number and book label, never the raw song id.
    public static func captionText(number: Int?, songbook: String, title: String) -> String {
        let book = songbook.trimmingCharacters(in: .whitespaces)
        let head: String
        switch (book.isEmpty, number) {
        case (false, .some(let n)) where n > 0: head = "\(book) \(n)"
        case (true, .some(let n)) where n > 0: head = "\(n)"
        case (false, _): head = book
        default: head = ""
        }
        return head.isEmpty ? title : "\(head) · \(title)"
    }
}
