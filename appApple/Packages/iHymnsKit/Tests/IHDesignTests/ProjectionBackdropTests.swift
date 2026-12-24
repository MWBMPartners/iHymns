// ProjectionBackdropTests.swift
// IHDesignTests
//
// ELI5: Every backdrop the big screen offers, listed straight from the enum, must keep EVERY word colour
// easy to read (7 to 1 or better) in every colour set. Because the list comes from `allCases`, a backdrop
// added later is checked automatically; `tests/test-apple-tv-backdrops.js` also fails if this file stops
// listing them from the enum.
import Testing
@testable import IHDesign

@Suite("ProjectionBackdrop (#2338)")
struct ProjectionBackdropTests {
    @Test("black is the default and unknown names fall back to it")
    func fallback() {
        #expect(ProjectionBackdrop(themeHint: nil) == .default)
        #expect(ProjectionBackdrop(themeHint: "") == .default)
        #expect(ProjectionBackdrop(themeHint: "highContrast") == .default)
        #expect(ProjectionBackdrop(themeHint: "no such theme") == .default)
        #expect(ProjectionBackdrop.default.background == IHRGB(0, 0, 0))
    }

    @Test("every backdrop id round-trips through the theme name the phone sends", arguments: ProjectionBackdrop.allCases)
    func idsRoundTrip(backdrop: ProjectionBackdrop) {
        #expect(ProjectionBackdrop(themeHint: backdrop.id) == backdrop)
        #expect(!backdrop.title.isEmpty)
    }

    @Test("there is at least one light backdrop and the black one")
    func haveLightAndBlack() {
        #expect(ProjectionBackdrop.allCases.contains(where: { $0.isLight }))
        #expect(ProjectionBackdrop.allCases.contains(.default))
        #expect(ProjectionBackdrop.allCases.count >= 3)
    }

    @Test("a light backdrop really is light, a dark one really is dark", arguments: ProjectionBackdrop.allCases)
    func lightnessMatchesFlag(backdrop: ProjectionBackdrop) {
        #expect((backdrop.background.luminance > 0.5) == backdrop.isLight)
    }

    @Test("every foreground of every backdrop in every colour set is at least 7:1",
          arguments: ProjectionBackdrop.allCases, IHProjectionColourSet.allCases)
    func sevenToOne(backdrop: ProjectionBackdrop, set: IHProjectionColourSet) {
        let palette = IHProjectionPalette.palette(for: set, backdrop: backdrop)
        #expect(palette.background == backdrop.background)
        for colour in palette.foregrounds {
            #expect(IHRGB.contrast(colour, palette.background) >= 7.0, "\(backdrop.id) / \(set)")
        }
    }

    // A light page cannot leave a 0.1 luminance gap between two 7:1 text colours (there is not that much room),
    // so brightness difference is measured as a contrast RATIO between the sung and dimmed words instead.
    @Test("the sung line differs from the dimmed lines in brightness, not only hue",
          arguments: ProjectionBackdrop.allCases, IHProjectionColourSet.allCases)
    func highlightNotColourOnly(backdrop: ProjectionBackdrop, set: IHProjectionColourSet) {
        let palette = IHProjectionPalette.palette(for: set, backdrop: backdrop)
        #expect(IHRGB.contrast(palette.lyric, palette.dimmedLyric) >= 1.5, "\(backdrop.id) / \(set)")
    }
}
