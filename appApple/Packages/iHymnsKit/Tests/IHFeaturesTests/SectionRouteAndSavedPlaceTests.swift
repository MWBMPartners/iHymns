// SectionRouteAndSavedPlaceTests.swift
// IHFeaturesTests
//
// ELI5: Checks that picking something in a list is recorded by the app (so it can be kept when an iPhone Duo
// opens or closes), that the record can be written down and read back, and that a damaged or out-of-date
// record is ignored instead of crashing the app.
//
// DETAILED (#2283, plan docs/plans/duo-keep-place-taps-2283.md sections 5 and 8, D-023).
import Foundation
import IHTestFixtures
import IHModels
import SwiftUI
import Testing
@testable import IHFeatures

@MainActor
@Suite("Section selection and saved place (#2283)")
struct SectionRouteAndSavedPlaceTests {

    private func songbook() throws -> Songbook {
        struct Envelope: Decodable { let songbooks: [Songbook] }
        return try #require(JSONDecoder().decode(Envelope.self, from: ContractFixtures.songbooks()).songbooks.first)
    }

    private func song(_ raw: String) -> SongID { SongID(rawValue: raw)! }

    // MARK: show / clear

    @Test("show sets section, selection and compact column, and empties the pushed screens")
    func showSetsEverything() {
        let state = AppNavigationState()
        state.open(song("HYM-0001"), in: .search)
        state.show(.song(song("HYM-0003")), in: .search)
        #expect(state.selectedSection == .search)
        #expect(state.selection[.search] == .song(song("HYM-0003")))
        #expect(state.compactColumnBinding(for: .search).wrappedValue == .detail)
        #expect(state.depth(of: .search) == 0)
    }

    @Test("a second show replaces the first and empties screens pushed on top")
    func secondShowReplaces() {
        let state = AppNavigationState()
        state.show(.song(song("HYM-0001")), in: .search)
        state.open(song("HYM-0002"), in: .search)
        state.show(.song(song("HYM-0003")), in: .search)
        #expect(state.selection[.search] == .song(song("HYM-0003")))
        #expect(state.depth(of: .search) == 0)
    }

    @Test("clearSelection and popToRoot clear selection and path of that section only")
    func clearing() {
        let state = AppNavigationState()
        state.show(.song(song("HYM-0001")), in: .search)
        state.show(.song(song("HYM-0002")), in: .favorites)
        state.open(song("HYM-0003"), in: .favorites)
        state.clearSelection(.search)
        #expect(state.selection[.search] == nil)
        #expect(state.compactColumnBinding(for: .search).wrappedValue == .sidebar)
        #expect(state.selection[.favorites] != nil)
        state.popToRoot(.favorites)
        #expect(state.selection[.favorites] == nil)
        #expect(state.depth(of: .favorites) == 0)
    }

    @Test("a pick from the list replaces the selection and empties the pushed screens; clearing it works")
    func listSelectionBinding() {
        let state = AppNavigationState()
        state.show(.song(song("HYM-0001")), in: .search)
        state.open(song("HYM-0002"), in: .search)
        let binding = state.selectionBinding(for: .search)
        binding.wrappedValue = .song(song("HYM-0005"))
        #expect(state.selection[.search] == .song(song("HYM-0005")))
        #expect(state.depth(of: .search) == 0)
        binding.wrappedValue = nil
        #expect(state.selection[.search] == nil)
    }

    @Test("Back while closed (split view moves the column to the list) forgets the pick; other changes do not")
    func backForgets() {
        let state = AppNavigationState()
        state.show(.song(song("HYM-0001")), in: .home)
        let binding = state.compactColumnBinding(for: .home)
        binding.wrappedValue = .detail            // no change of meaning
        #expect(state.selection[.home] != nil)
        binding.wrappedValue = .sidebar           // the reader tapped Back
        #expect(state.selection[.home] == nil)
    }

    @Test("a song showing counts for the spread through the selection, and the spread needs one")
    func spreadFollowsSelection() {
        let state = AppNavigationState()
        state.setSpread(true, in: .search)
        #expect(!state.isSpread(in: .search))
        state.show(.song(song("HYM-0001")), in: .search)
        state.setSpread(true, in: .search)
        #expect(state.isSpread(in: .search))
        state.clearSelection(.search)
        #expect(!state.isSpread(in: .search))
    }

    @Test("the debug readout names each list section's pick and depth")
    func placeDescription() {
        let state = AppNavigationState()
        state.show(.song(song("HYM-0003")), in: .search)
        #expect(state.placeDescription.contains("search=song:HYM-0003+0"))
        #expect(state.placeDescription.contains("home=-+0"))
    }

    // MARK: SavedPlace

    @Test("every route case, and a path holding song, pager and songbook values, round-trip")
    func roundTrip() throws {
        let book = try songbook()
        let request = SongPagerRequest(songId: song("HYM-0002"), context: SongNavigationContext(songIds: [song("HYM-0001"), song("HYM-0002")]))
        let routes: [SectionRoute] = [.song(song("HYM-0001")), .pager(request), .songbook(book), .setlist("abc"), .activity, .songbooksBrowser]
        for route in routes {
            let data = try JSONEncoder().encode(route)
            #expect(try JSONDecoder().decode(SectionRoute.self, from: data) == route)
        }
        let source = AppNavigationState()
        source.show(.songbook(book), in: .songbooks)
        source.open(request, in: .songbooks)
        source.open(song("HYM-0001"), in: .songbooks)
        source.show(.song(song("HYM-0003")), in: .search)
        source.selectedSection = .songbooks
        let data = try #require(SavedPlace.capture(from: source).encoded())

        let target = AppNavigationState()
        try #require(SavedPlace.decoded(data)).restore(into: target)
        #expect(target.selectedSection == .songbooks)
        #expect(target.selection[.songbooks] == .songbook(book))
        #expect(target.depth(of: .songbooks) == 2, "depth \(target.depth(of: .songbooks)) sel \(target.selection) source \(source.depth(of: .songbooks))")
        #expect(target.selection[.search] == .song(song("HYM-0003")))
        #expect(target.compactColumnBinding(for: .search).wrappedValue == .detail)
    }

    @Test("a garbled blob, an unknown version and a bad part give nothing or a partial place, never a throw")
    func forgiving() throws {
        #expect(SavedPlace.decoded(Data("not json".utf8)) == nil)
        #expect(SavedPlace.decoded(nil) == nil)
        var future = SavedPlace()
        future.version = 99
        #expect(SavedPlace.decoded(try JSONEncoder().encode(future)) == nil)

        var partial = SavedPlace()
        partial.selections["search"] = try JSONEncoder().encode(SectionRoute.song(song("HYM-0003")))
        partial.selections["favorites"] = Data("garbage".utf8)
        partial.paths["search"] = Data("garbage".utf8)
        let state = AppNavigationState()
        try #require(SavedPlace.decoded(try JSONEncoder().encode(partial))).restore(into: state)
        #expect(state.selection[.search] == .song(song("HYM-0003")))
        #expect(state.selection[.favorites] == nil)
        #expect(state.depth(of: .search) == 0)
    }

    @Test("nothing worth keeping gives no bytes")
    func emptyIsNil() {
        #expect(SavedPlace().encoded() == nil)
    }

    @Test("a link that already chose something wins over the remembered place")
    func launchLinkWins() throws {
        let source = AppNavigationState()
        source.show(.song(song("HYM-0001")), in: .favorites)
        let place = SavedPlace.capture(from: source)

        let target = AppNavigationState()
        target.show(.song(song("HYM-0005")), in: .search)   // the launch link
        place.restore(into: target)
        #expect(target.selection[.search] == .song(song("HYM-0005")))
        #expect(target.selection[.favorites] == nil)
        #expect(target.selectedSection == .search)
    }

    @Test("pruning removes a set list that no longer exists, keeps one that does, and leaves songs")
    func pruning() {
        let state = AppNavigationState()
        state.show(.setlist("gone"), in: .setlists)
        state.show(.setlist("kept"), in: .home)
        state.show(.song(song("HYM-0001")), in: .search)
        SavedPlace.pruneSetlists(in: state, existingIds: ["kept"])
        #expect(state.selection[.setlists] == nil)
        #expect(state.selection[.home] == .setlist("kept"))
        #expect(state.selection[.search] != nil)
    }

    @Test("sign-out clearing removes every set list route and the Setlists screens, keeps songs")
    func clearingPersonal() {
        let state = AppNavigationState()
        state.show(.setlist("a"), in: .home)
        state.show(.setlist("b"), in: .setlists)
        state.open(song("HYM-0002"), in: .setlists)
        state.show(.song(song("HYM-0001")), in: .search)
        SavedPlace.clearPersonal(in: state)
        #expect(state.selection[.home] == nil)
        #expect(state.selection[.setlists] == nil)
        #expect(state.depth(of: .setlists) == 0)
        #expect(state.selection[.search] == .song(song("HYM-0001")))
    }
}
