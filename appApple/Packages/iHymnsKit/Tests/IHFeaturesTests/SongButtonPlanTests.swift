// SongButtonPlanTests.swift
// IHFeaturesTests
//
// ELI5: Checks which devices show more song buttons directly (D-104): Mac and iPad yes, iPhone no.
import Testing
@testable import IHFeatures

@Suite("SongButtonPlan")
struct SongButtonPlanTests {
    @Test("Mac and iPad show more buttons; iPhone keeps four")
    func devices() {
        #expect(SongButtonPlan.showsMoreButtons(on: .mac))
        #expect(SongButtonPlan.showsMoreButtons(on: .pad))
        #expect(!SongButtonPlan.showsMoreButtons(on: .phone))
        #expect(!SongButtonPlan.showsMoreButtons(on: .other))
    }

    @Test("only the Mac has nothing left for the menu")
    func menuEmpty() {
        #expect(SongButtonPlan.menuIsEmptyWhenButtonsShown(on: .mac))
        #expect(!SongButtonPlan.menuIsEmptyWhenButtonsShown(on: .pad))
        #expect(!SongButtonPlan.menuIsEmptyWhenButtonsShown(on: .phone))
    }

    @Test("an iPad in a narrow window (Slide Over, a thin split) keeps the four like an iPhone; the Mac never narrows (review round 2)")
    func narrowWindows() {
        #expect(!SongButtonPlan.showsMoreButtons(on: .pad, isCompactWidth: true))
        #expect(SongButtonPlan.showsMoreButtons(on: .pad, isCompactWidth: false))
        #expect(SongButtonPlan.showsMoreButtons(on: .mac, isCompactWidth: true))
        #expect(!SongButtonPlan.showsMoreButtons(on: .phone, isCompactWidth: false))
        #expect(!SongButtonPlan.showsMoreButtons(on: .other, isCompactWidth: false))
    }

    @Test("the \"...\" menu is hidden only on a Mac that shows the extras in the bar (review round 2)")
    func menuShown() {
        #expect(!SongButtonPlan.showsMoreMenu(on: .mac, extrasInBar: true))
        #expect(SongButtonPlan.showsMoreMenu(on: .mac, extrasInBar: false))
        #expect(SongButtonPlan.showsMoreMenu(on: .pad, extrasInBar: true))
        #expect(SongButtonPlan.showsMoreMenu(on: .phone, extrasInBar: false))
    }
}

@Suite("SongButtonPlan placement (#2403, D-130)")
struct SongButtonPlacementTests {
    @Test("wide and short (a large iPhone sideways) moves the buttons to the top bar; everything else keeps the bottom bar")
    func placement() {
        #expect(!SongButtonPlan.usesBottomBar(widthIsRegular: true, heightIsCompact: true))
        #expect(SongButtonPlan.usesBottomBar(widthIsRegular: false, heightIsCompact: true))
        #expect(SongButtonPlan.usesBottomBar(widthIsRegular: true, heightIsCompact: false))
        #expect(SongButtonPlan.usesBottomBar(widthIsRegular: false, heightIsCompact: false))
    }
}
