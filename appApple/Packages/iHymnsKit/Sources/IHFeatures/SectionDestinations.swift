// SectionDestinations.swift
// IHFeatures
//
// ELI5: The one list of "what screen opens for this kind of thing" (a song, a songbook, a set
// list) used by the song side of a list-and-song split, so a saved place, a deep link and a tap
// all open the same screen.
//
// DETAILED (#2283): the list screens register their own destinations because they can be hosted
// in their own stack. The song side of the iPhone and iPad split view hosts the same four so that
// `AppNavigationState.open(_:in:)` can push onto it (a deep link, App Intent or menu command).
// https://developer.apple.com/documentation/swiftui/view/navigationdestination(for:destination:)
#if os(iOS)
import IHModels
import SwiftUI

extension View {
    func ihSectionDestinations(rootViewModel: AppRootViewModel) -> some View {
        self
            .navigationDestination(for: SongID.self) { SongDetailView(songId: $0, rootViewModel: rootViewModel) }
            .navigationDestination(for: SongPagerRequest.self) {
                SongPagerView(initialSongId: $0.songId, context: $0.context, rootViewModel: rootViewModel)
            }
            .navigationDestination(for: Songbook.self) { SongbookSongsView(songbook: $0, rootViewModel: rootViewModel) }
            .navigationDestination(for: Setlist.self) { SetlistDetailView(setlistId: $0.id, rootViewModel: rootViewModel) }
    }
}
#endif
