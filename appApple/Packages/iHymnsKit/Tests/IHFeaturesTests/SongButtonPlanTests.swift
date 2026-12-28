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
}
