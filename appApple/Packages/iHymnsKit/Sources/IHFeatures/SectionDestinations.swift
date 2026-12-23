// SectionDestinations.swift
// IHFeatures
//
// ELI5: The one list of "what screen opens for this kind of thing" (a song, a songbook, a set
// list) used by the song side of a list-and-song split, so a saved place, a deep link and a tap
// all open the same screen.
//
// DETAILED (#2283): the song side of the iPhone and iPad split view registers the four destinations ONCE
// so that `AppNavigationState.open(_:in:)` can push onto it (a deep link, App Intent or menu command) and
// every list screen's own copy is switched off inside the shell (`ihStandaloneDestination`). The song
// side's starting screen is `SectionRouteRoot`: whatever the reader picked in the list (`SectionRoute`).
// https://developer.apple.com/documentation/swiftui/view/navigationdestination(for:destination:)
#if os(iOS)
import IHModels
import SwiftUI

extension View {
    func ihSectionDestinations(rootViewModel: AppRootViewModel) -> some View {
        self
            .navigationDestination(for: SongID.self) { SongDetailView(songId: $0, rootViewModel: rootViewModel) }
            .navigationDestination(for: SongPagerRequest.self) {
                SongPagerView(initialSongId: $0.songId, context: $0.context, rootViewModel: rootViewModel, setlistId: $0.setlistId, slot: $0.slot)
            }
            .navigationDestination(for: Songbook.self) { SongbookSongsView(songbook: $0, rootViewModel: rootViewModel) }
            .navigationDestination(for: Setlist.self) { SetlistDetailView(setlistId: $0.id, rootViewModel: rootViewModel) }
    }
}

/// The starting screen of a section's song side: what the reader picked, or the placeholder.
struct SectionRouteRoot: View {
    let route: SectionRoute?
    let rootViewModel: AppRootViewModel

    var body: some View {
        switch route {
        case .song(let id)?:
            SongDetailView(songId: id, rootViewModel: rootViewModel)
        case .pager(let request)?:
            SongPagerView(initialSongId: request.songId, context: request.context, rootViewModel: rootViewModel, setlistId: request.setlistId, slot: request.slot)
        case .songbook(let book)?:
            SongbookSongsView(songbook: book, rootViewModel: rootViewModel)
        case .setlist(let id)?:
            SetlistDetailView(setlistId: id, rootViewModel: rootViewModel)
        case .activity?:
            UsageStatsView(rootViewModel: rootViewModel)
        case .songbooksBrowser?:
            SongbooksView(rootViewModel: rootViewModel)
        case nil:
            ContentUnavailableView(
                "Select a Song",
                systemImage: "music.note.list",
                description: Text("Choose a song from the list to view its lyrics.")
            )
        }
    }
}
#endif
