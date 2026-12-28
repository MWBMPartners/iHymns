// IHAdaptivePairTests.swift
// IHDesignTests
//
// ELI5: Checks the small "which layout?" decisions used for iPhone Duo (#2283):
// side by side or stacked on older systems, an even number of grid columns when a
// fold exists, and a gap wide enough for the fold.
import SwiftUI
import Testing
@testable import IHDesign

@Suite("IHAdaptivePairRules")
struct IHAdaptivePairTests {

    @Test("Wide screens go side by side, a compact phone stacks")
    func fallbackBySizeClass() {
        #expect(IHAdaptivePairRules.fallbackLayout(horizontalSizeClass: .regular) == .sideBySide)
        #expect(IHAdaptivePairRules.fallbackLayout(horizontalSizeClass: nil) == .sideBySide) // Mac, Vision
        #expect(IHAdaptivePairRules.fallbackLayout(horizontalSizeClass: .compact) == .stacked)
    }

    @Test("A sideways-only pair shows just the main view when it is not wide")
    func sidewaysOnlyCompact() {
        #expect(IHAdaptivePairRules.fallbackLayout(
            horizontalSizeClass: .compact, allowsHorizontal: true, allowsVertical: false) == .primaryOnly)
        #expect(IHAdaptivePairRules.fallbackLayout(
            horizontalSizeClass: .regular, allowsHorizontal: true, allowsVertical: false) == .sideBySide)
        #expect(IHAdaptivePairRules.fallbackLayout(
            horizontalSizeClass: .regular, allowsHorizontal: false, allowsVertical: true) == .stacked)
        #expect(IHAdaptivePairRules.fallbackLayout(
            horizontalSizeClass: .regular, allowsHorizontal: false, allowsVertical: false) == .primaryOnly)
    }

    @Test("Without a fold the column count is the plain adaptive count")
    func columnsNoFold() {
        // 669 points wide, tiles at least 160 wide, 16 spacing: (669+16)/(176) = 3
        #expect(IHAdaptivePairRules.gridColumnCount(
            availableWidth: 669, minimumColumnWidth: 160, spacing: 16, hasDivision: false) == 3)
    }

    @Test("With a fold an odd count drops to the next even number")
    func columnsFoldEven() {
        #expect(IHAdaptivePairRules.gridColumnCount(
            availableWidth: 669, minimumColumnWidth: 160, spacing: 16, hasDivision: true) == 2)
        // Already even stays even.
        #expect(IHAdaptivePairRules.gridColumnCount(
            availableWidth: 951, minimumColumnWidth: 160, spacing: 16, hasDivision: true) == 4)
    }

    @Test("One column is never changed, and nonsense widths give one column")
    func columnsEdges() {
        #expect(IHAdaptivePairRules.gridColumnCount(
            availableWidth: 200, minimumColumnWidth: 160, spacing: 16, hasDivision: true) == 1)
        #expect(IHAdaptivePairRules.gridColumnCount(
            availableWidth: 0, minimumColumnWidth: 160, spacing: 16, hasDivision: true) == 1)
        #expect(IHAdaptivePairRules.gridColumnCount(
            availableWidth: 400, minimumColumnWidth: 0, spacing: 16, hasDivision: false) == 1)
    }

    @Test("The gap is never smaller than the fold or the normal gap")
    func gap() {
        #expect(IHAdaptivePairRules.gapAvoidingFold(baseGap: 16, foldWidth: 0) == 16)
        #expect(IHAdaptivePairRules.gapAvoidingFold(baseGap: 16, foldWidth: 40) == 40)
        #expect(IHAdaptivePairRules.gapAvoidingFold(baseGap: 16, foldWidth: -5) == 16)
    }

    @Test("Fold info: none has no division and zero width; inactive fold has zero width")
    func foldInfo() {
        #expect(IHFoldInfo.none.hasDivision == false)
        #expect(IHFoldInfo.none.width == 0)
        let inactive = IHFoldInfo(frame: CGRect(x: 334, y: 0, width: 0, height: 951), isActive: false)
        #expect(inactive.hasDivision == true)
        #expect(inactive.width == 0)
        let active = IHFoldInfo(frame: CGRect(x: 320, y: 0, width: 28, height: 951), isActive: true)
        #expect(active.width == 28)
    }
}
