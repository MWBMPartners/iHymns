// SavedPlaceReviewTests.swift
// IHFeaturesTests
//
// ELI5: Checks the clean-up rules for the remembered place: a pager from a deleted set list is dropped, a
// signed-out launch clears set list picks, and a screen that cannot be written down is reported, not lost quietly.
// DETAILED (#2283 review items 3 and 4). https://developer.apple.com/documentation/swiftui/navigationpath/codable
import Foundation
import IHModels
import SwiftUI
import Testing
@testable import IHFeatures

@MainActor
@Suite("SavedPlace review rules")
struct SavedPlaceReviewTests {
    private func song(_ raw: String) -> SongID { SongID(rawValue: raw)! }
    private func pager(_ raw: String, setlistId: String?) -> SectionRoute {
        .pager(SongPagerRequest(songId: song(raw), context: SongNavigationContext(songIds: [song(raw)]), setlistId: setlistId))
    }

    @Test("A pager opened from a deleted set list is dropped; one from an existing set list stays")
    func prunesPagers() {
        let state = AppNavigationState()
        state.show(pager("HYM-0001", setlistId: "gone"), in: .setlists)
        state.show(pager("HYM-0002", setlistId: "kept"), in: .home)
        state.show(pager("HYM-0003", setlistId: nil), in: .search)
        SavedPlace.pruneSetlists(in: state, existingIds: ["kept"])
        #expect(state.selection[.setlists] == nil)
        #expect(state.selection[.home] != nil)
        #expect(state.selection[.search] != nil)
    }

    @Test("Signed out clears set list picks and set list pagers, and keeps ordinary songs")
    func clearsPersonal() {
        let state = AppNavigationState()
        state.show(.setlist("a"), in: .setlists)
        state.show(pager("HYM-0001", setlistId: "a"), in: .home)
        state.show(.song(song("HYM-0002")), in: .search)
        SavedPlace.clearPersonal(in: state)
        #expect(state.selection[.setlists] == nil)
        #expect(state.selection[.home] == nil)
        #expect(state.selection[.search] != nil)
    }

    private struct NotCodable: Hashable { let x = 1 }

    @Test("A pushed value that cannot be saved is reported by name, and the pick is kept")
    func reportsUnsavablePath() {
        let state = AppNavigationState()
        state.show(.song(song("HYM-0001")), in: .search)
        var path = NavigationPath()
        path.append(NotCodable())           // Hashable only: the path is not saveable
        state.paths[.search] = path
        let place = SavedPlace.capture(from: state)
        #expect(place.unsavedPathSections == [RootSection.search.rawValue])
        #expect(place.paths[RootSection.search.rawValue] == nil)
        #expect(place.selections[RootSection.search.rawValue] != nil)
    }

    @Test("A saved place from before the new key still reads")
    func readsOlderPlace() throws {
        let json = #"{"version":1,"selections":{},"paths":{}}"#
        let place = try JSONDecoder().decode(SavedPlace.self, from: Data(json.utf8))
        #expect(place.unsavedPathSections.isEmpty)
    }
}
