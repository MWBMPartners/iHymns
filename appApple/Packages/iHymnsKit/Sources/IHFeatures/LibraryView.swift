// LibraryView.swift
// IHFeatures
//
// ELI5: My Library: favourites, set lists, saved songs and history in one place, with a choice at the
// top of which to show.
//
// DETAILED: #2580, D-074 and D-247. It reuses the four screens as they are; `ihShelfTitle` gives each
// the section's one name and tells it that it is a shelf, not a screen of its own.
import IHModels
import SwiftUI

extension EnvironmentValues {
    /// Set inside My Library: the title the shelf screen shows.
    @Entry var ihShelfTitle: String?
}

#if !os(watchOS) && !os(tvOS)
struct LibraryView: View {
    let rootViewModel: AppRootViewModel
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize
    @State private var ownShelf = LibraryShelf.favorites

    private var shelf: Binding<LibraryShelf> {
        Binding(
            get: { navigationState?.libraryShelf ?? ownShelf },
            set: { ownShelf = $0; navigationState?.libraryShelf = $0 }
        )
    }

    var body: some View {
        content
            .environment(\.ihShelfTitle, RootSection.library.title)
            .safeAreaInset(edge: .top) {
                Group {
                    // Four words side by side do not fit at the largest text sizes.
                    if dynamicTypeSize.isAccessibilitySize {
                        picker.pickerStyle(.menu)
                    } else {
                        picker.pickerStyle(.segmented)
                    }
                }
                .padding(.horizontal)
                .padding(.vertical, 6)
                .background(.bar)
            }
    }

    private var picker: some View {
        Picker("Shelf", selection: shelf) {
            ForEach(LibraryShelf.allCases) { Text($0.title).tag($0) }
        }
        .accessibilityIdentifier("library.shelf")
    }

    @ViewBuilder private var content: some View {
        switch shelf.wrappedValue {
        case .favorites: FavoritesView(rootViewModel: rootViewModel)
        case .setlists: SetlistsView(rootViewModel: rootViewModel)
        case .saved: OfflineStorageView(rootViewModel: rootViewModel)
        case .history: ViewingHistoryView(rootViewModel: rootViewModel)
        }
    }
}

#endif

/// A song row on a shelf: tapping it opens the song. Outside My Library it is just the words.
struct ShelfSongRow<Label: View>: View {
    let songId: SongID
    @ViewBuilder let label: () -> Label
    @Environment(\.ihShelfTitle) private var shelfTitle
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?

    var body: some View {
        if shelfTitle == nil {
            label()
        } else {
            Button { navigationState?.pendingDeepLink = .song(songId) } label: { label() }
                .buttonStyle(.plain)
                .accessibilityHint("Opens the song.")
        }
    }
}
