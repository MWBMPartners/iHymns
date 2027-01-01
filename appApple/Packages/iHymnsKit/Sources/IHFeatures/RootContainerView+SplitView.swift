// RootContainerView+SplitView.swift
// IHFeatures
//
// ELI5: The Mac and Vision layout: sections on the left, the section's list, then the song.
//
// DETAILED: moved out of `RootContainerView.swift` unchanged apart from the #2580 sections.
import SwiftUI

extension RootContainerView {
    #if os(macOS) || os(visionOS)
    /// Mac/visionOS root: a 3-column `NavigationSplitView` —
    /// a section-picker SIDEBAR (#1437's "sidebar section" ask), the chosen
    /// section's own list as the CONTENT column, and the pushed song (or
    /// the placeholder) as the DETAIL column.
    var splitView: some View {
        NavigationSplitView {
            // `List(selection:)` wants an OPTIONAL binding (a sidebar
            // selection can be momentarily empty mid-diff); `navigationState
            // .selectedSection` itself stays non-optional (simpler for
            // `TabView`/the Mac commands, neither of which has a "nothing
            // selected" state) — this small adapter bridges the two, folding
            // a cleared selection straight back to `.home` rather than ever
            // leaving the content column blank.
            let sidebarSelection = Binding<RootSection?>(
                get: { navigationState.selectedSection },
                set: { navigationState.go(to: $0 ?? .home) }
            )
            List(RootSection.sidebar, selection: sidebarSelection) { section in
                Label(section.title, systemImage: section.systemImage).tag(section)
            }
            .navigationTitle("iHymns")
        } content: {
            switch navigationState.selectedSection {
            case .home:
                HomeView(rootViewModel: viewModel)
            case .songbooks:
                SongbooksView(rootViewModel: viewModel)
            case .search:
                CatalogueListView(viewModel: viewModel)
            case .number:
                NumberSectionView(rootViewModel: viewModel)
            case .library:
                LibraryView(rootViewModel: viewModel)
            case .shuffle:
                ShuffleSectionView(rootViewModel: viewModel)
            case .live:
                LiveHubView(rootViewModel: viewModel)
            case .settings:
                SettingsView(rootViewModel: viewModel, settings: settingsViewModel)
            }
        } detail: {
            ContentUnavailableView(
                "Select a Song",
                systemImage: "music.note.list",
                description: Text("Choose a song from the list to view its lyrics.")
            )
        }
        .safeAreaInset(edge: .bottom) { liveStatusBanner }
    }
    #endif
}
