// AppNavigationPathsTests.swift
// IHFeaturesTests
//
// ELI5: Checks that the screens you have opened in each section are remembered by the
// shared navigation state, so a layout change (an iPhone Duo opening or closing) cannot
// lose your place (#2283).
import IHModels
import SwiftUI
import Testing
@testable import IHFeatures

@MainActor
@Suite("AppNavigationState paths")
struct AppNavigationPathsTests {

    @Test("A new state has nothing pushed anywhere")
    func startsEmpty() {
        let state = AppNavigationState()
        for section in RootSection.allCases { #expect(state.depth(of: section) == 0) }
    }

    @Test("Opening a value selects the section and pushes it")
    func openSelectsAndPushes() {
        let state = AppNavigationState()
        state.open(SongID(rawValue: "HYM-0001")!, in: .search)
        #expect(state.selectedSection == .search)
        #expect(state.depth(of: .search) == 1)
        #expect(state.depth(of: .home) == 0)
    }

    @Test("Each section keeps its own stack, and switching section keeps both")
    func sectionsAreIndependent() {
        let state = AppNavigationState()
        state.open(SongID(rawValue: "HYM-0001")!, in: .search)
        state.open(SongID(rawValue: "HYM-0002")!, in: .favorites)
        state.open(SongID(rawValue: "HYM-0003")!, in: .favorites)
        state.selectedSection = .search
        #expect(state.depth(of: .search) == 1)
        #expect(state.depth(of: .favorites) == 2)
    }

    @Test("The binding reads and writes the shared path (what a layout change sees)")
    func bindingRoundTrip() {
        let state = AppNavigationState()
        state.open(SongID(rawValue: "HYM-0001")!, in: .songbooks)
        let binding = state.pathBinding(for: .songbooks)
        #expect(binding.wrappedValue.count == 1)
        var path = binding.wrappedValue
        path.append(SongID(rawValue: "HYM-0002")!)
        binding.wrappedValue = path
        #expect(state.depth(of: .songbooks) == 2)
        // A binding built again later (after the layout was rebuilt) still sees the place.
        #expect(state.pathBinding(for: .songbooks).wrappedValue.count == 2)
    }

    @Test("Popping to the root empties just that section")
    func popToRoot() {
        let state = AppNavigationState()
        state.open(SongID(rawValue: "HYM-0001")!, in: .search)
        state.open(SongID(rawValue: "HYM-0002")!, in: .home)
        state.popToRoot(.search)
        #expect(state.depth(of: .search) == 0)
        #expect(state.depth(of: .home) == 1)
    }

    // MARK: - Reading spread is per section and needs a song (#2283)

    @Test("The spread needs a song showing: switched on with an empty song side it does not hide the list")
    func spreadNeedsASong() {
        let state = AppNavigationState()
        state.setSpread(true, in: .search)
        #expect(!state.isSpread(in: .search))
        state.open(SongID(rawValue: "HYM-0001")!, in: .search)
        #expect(state.isSpread(in: .search))
    }

    @Test("The spread is per section: Search's spread does not touch Favourites")
    func spreadIsPerSection() {
        let state = AppNavigationState()
        state.open(SongID(rawValue: "HYM-0001")!, in: .search)
        state.open(SongID(rawValue: "HYM-0002")!, in: .favorites)
        state.setSpread(true, in: .search)
        #expect(state.isSpread(in: .search))
        #expect(!state.isSpread(in: .favorites))
        state.selectedSection = .favorites
        #expect(state.isSpread(in: .search))
        state.setSpread(false, in: .search)
        #expect(!state.isSpread(in: .search))
    }

    @Test("Popping to the root ends that section's spread, and only that section's")
    func popEndsSpread() {
        let state = AppNavigationState()
        state.open(SongID(rawValue: "HYM-0001")!, in: .search)
        state.open(SongID(rawValue: "HYM-0002")!, in: .favorites)
        state.setSpread(true, in: .search)
        state.setSpread(true, in: .favorites)
        state.popToRoot(.search)
        #expect(!state.spreadSections.contains(.search))
        #expect(state.spreadSections.contains(.favorites))
    }

    @Test("Go back pops one pushed screen of the shown section, and is off when nothing is pushed (D-121)")
    func goBackPopsOne() {
        let state = AppNavigationState()
        #expect(!state.canGoBack)
        state.goBack()
        #expect(state.depth(of: .home) == 0)
        state.open(SongID(rawValue: "HYM-0001")!, in: .search)
        state.open(SongID(rawValue: "HYM-0002")!, in: .search)
        #expect(state.canGoBack)
        state.goBack()
        #expect(state.depth(of: .search) == 1)
        state.goBack()
        #expect(state.depth(of: .search) == 0)
        #expect(!state.canGoBack)
    }
}
