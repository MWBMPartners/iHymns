// IHProjectionPaletteTests.swift
// IHDesignTests
//
// ELI5: Every colour the big screen uses for words must be easy to read on black: 7 to 1 or better.
// The list of sets comes from the enum, so a new set cannot skip the check.
import Testing
@testable import IHDesign

@Suite("IHProjectionPalette (#2337)")
struct IHProjectionPaletteTests {
    @Test("black on white is 21:1 and the maths is symmetric")
    func knownRatio() {
        let ratio = IHRGB.contrast(IHRGB(0, 0, 0), IHRGB(1, 1, 1))
        #expect(abs(ratio - 21) < 0.001)
        #expect(IHRGB.contrast(IHRGB(1, 1, 1), IHRGB(0, 0, 0)) == ratio)
    }

    @Test("every foreground in every set is at least 7:1 on its background", arguments: IHProjectionColourSet.allCases)
    func sevenToOne(set: IHProjectionColourSet) {
        let palette = IHProjectionPalette.palette(for: set)
        for colour in palette.foregrounds {
            #expect(IHRGB.contrast(colour, palette.background) >= 7.0, "\(set)")
        }
    }

    @Test("the sung line differs from the dimmed lines in brightness, not only hue", arguments: IHProjectionColourSet.allCases)
    func highlightNotColourOnly(set: IHProjectionColourSet) {
        let palette = IHProjectionPalette.palette(for: set)
        #expect(abs(palette.lyric.luminance - palette.dimmedLyric.luminance) > 0.1)
    }
}
