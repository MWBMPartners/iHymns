// IHSongbookTileStyle.swift
// IHDesign
//
// ELI5: The colours of a songbook's tile on the TV Home. The songbook's own colour is the tile
// background; the words on it are black or white, whichever is easier to read on that colour.
//
// DETAILED: H1 (#2343). The "colour tokens" for tiles live here, in IHDesign, so no feature screen
// builds a colour from raw numbers (native-feel rule A5). A songbook with no colour, or one the server
// sent in a shape we do not understand, gets a fixed deep blue instead of failing. The black/white choice
// uses WCAG relative luminance, so the label always has at least about 4.5:1 contrast on the tile
// (https://www.w3.org/TR/WCAG22/#dfn-relative-luminance).
import SwiftUI

public struct IHSongbookTileStyle: Sendable {
    public let background: Color
    public let foreground: Color
    /// 0...1 relative luminance of the background; kept so tests can check the label choice.
    public let backgroundLuminance: Double

    /// The deep blue used when a songbook has no usable colour.
    public static let fallbackHex = "#2f4f8f"

    /// `hex` is "#rrggbb" (the shape the server sends); anything else falls back.
    public static func make(hex: String?) -> IHSongbookTileStyle {
        let rgb = parse(hex) ?? parse(fallbackHex) ?? (0.18, 0.31, 0.56)
        let luminance = relativeLuminance(rgb)
        // White text when the background is dark enough for it to win, black otherwise.
        let whiteWins = (1.05 / (luminance + 0.05)) >= ((luminance + 0.05) / 0.05)
        return IHSongbookTileStyle(
            background: Color(red: rgb.0, green: rgb.1, blue: rgb.2),
            foreground: whiteWins ? Color(white: 1.0) : Color(white: 0.0),
            backgroundLuminance: luminance
        )
    }

    /// Parses "#rrggbb" into 0...1 components, or nil.
    static func parse(_ hex: String?) -> (Double, Double, Double)? {
        guard var text = hex?.trimmingCharacters(in: .whitespaces), !text.isEmpty else { return nil }
        if text.hasPrefix("#") { text.removeFirst() }
        guard text.count == 6, let value = UInt32(text, radix: 16) else { return nil }
        return (
            Double((value >> 16) & 0xFF) / 255,
            Double((value >> 8) & 0xFF) / 255,
            Double(value & 0xFF) / 255
        )
    }

    static func relativeLuminance(_ rgb: (Double, Double, Double)) -> Double {
        func linear(_ c: Double) -> Double { c <= 0.03928 ? c / 12.92 : pow((c + 0.055) / 1.055, 2.4) }
        return 0.2126 * linear(rgb.0) + 0.7152 * linear(rgb.1) + 0.0722 * linear(rgb.2)
    }
}
