// TabPlanTests.swift
// IHFeaturesTests
//
// ELI5: Checks which buttons sit along the bottom, that a place without a button opens over the top,
// and that a place saved by the older app is not lost. (#2580, D-074, D-246, D-247)
import Foundation
import Testing
@testable import IHFeatures
@testable import IHModels

@Suite("Tabs (#2580)")
@MainActor
struct TabPlanTests {
    @Test("the default iPhone bar is D-246")
    func standard() {
        #expect(TabPlan().chosen == [.home, .search, .number, .songbooks, .library])
        #expect(RootSection.library.title == "My Library")
    }

    @Test("Home cannot be removed, there are no repeats and at most seven")
    func limits() {
        #expect(TabPlan(chosen: [.search, .search]).chosen == [.home, .search])
        #expect(TabPlan(chosen: RootSection.allCases).chosen.count == 7)
        #expect(TabPlan(chosen: [.shuffle, .live, .settings, .library, .number, .search, .songbooks]).chosen.first == .home)
    }

    @Test("a narrow bar shows the choice; a wide one shows everything but an unchosen Shuffle")
    func shown() {
        let plan = TabPlan()
        #expect(!plan.isShown(.live, wide: false))
        #expect(plan.isShown(.live, wide: true))
        #expect(!plan.isShown(.shuffle, wide: true))
        #expect(plan.order.count == RootSection.allCases.count)
    }

    @Test("a section with no tab opens as a sheet, and becomes a tab again when there is room")
    func sheetAndFold() {
        let state = AppNavigationState()
        state.fit(phoneTabs: TabPlan.standard)
        state.go(to: .settings)
        #expect(state.sheetSection == .settings)
        #expect(state.selectedSection == .home)
        state.fit(phoneTabs: nil)
        #expect(state.sheetSection == nil)
        #expect(state.selectedSection == .settings)
        state.fit(phoneTabs: TabPlan.standard)
        #expect(state.sheetSection == .settings)
        #expect(state.selectedSection == .home)
    }

    @Test("a saved place from the old Favourites or Setlists opens My Library, keeping the pick")
    func migration() throws {
        for (old, shelf) in [("favorites", LibraryShelf.favorites), ("setlists", .setlists)] {
            let route = try JSONEncoder().encode(SectionRoute.setlist("a")).base64EncodedString()
            let json = #"{"version":1,"selectedSection":"\#(old)","selections":{"\#(old)":"\#(route)"}}"#
            let place = try #require(SavedPlace.decoded(Data(json.utf8)))
            let state = AppNavigationState()
            place.restore(into: state)
            #expect(state.selectedSection == .library)
            #expect(state.libraryShelf == shelf)
            #expect(state.selection[.library] == .setlist("a"))
        }
    }

    @Test("a section this version does not know does not lose the saved place")
    func unknownSection() throws {
        let route = try JSONEncoder().encode(SectionRoute.setlist("a")).base64EncodedString()
        let json = #"{"version":1,"selectedSection":"future","selections":{"search":"\#(route)"}}"#
        let place = try #require(SavedPlace.decoded(Data(json.utf8)))
        #expect(place.selectedSection == nil)
        #expect(place.selections["search"] != nil)
    }

    @Test("the person's own choice is kept, and read back")
    func keeping() {
        #expect(TabPlan().saved.isEmpty)
        let own = TabPlan().removing(.number).adding(.shuffle).adding(.live)
        #expect(own.chosen == [.home, .search, .songbooks, .library, .shuffle, .live])
        #expect(TabPlan(saved: own.saved) == own)
        #expect(TabPlan(saved: "").chosen == TabPlan.standard)
        #expect(TabPlan(saved: "future,nonsense").chosen == TabPlan.standard)
        #expect(TabPlan(saved: "favorites,setlists").chosen == [.home, .library])
    }

    @Test("no more than seven, and Home stays")
    func adding() {
        let full = TabPlan().adding(.live).adding(.settings)
        #expect(full.chosen.count == 7)
        #expect(!full.canAdd)
        #expect(full.adding(.shuffle) == full)
        #expect(full.removing(.home) == full)
    }

    @Test("a section taken out of the bar is still offered on Home")
    func stillReachable() {
        #expect(TabPlan.withoutATab(bar: TabPlan.standard).isEmpty)
        #expect(TabPlan.withoutATab(bar: [.home, .shuffle]) == [.search, .number, .songbooks, .library])
    }
}
