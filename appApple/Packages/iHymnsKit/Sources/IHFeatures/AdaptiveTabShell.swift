// AdaptiveTabShell.swift
// IHFeatures
//
// ELI5: The one container that shows the app's seven sections on an iPhone or
// iPad. Closed (a normal phone, or a closed iPhone Duo) it is a tab bar at the
// bottom (or the side). Open (iPad, or an open iPhone Duo) the tabs become a sidebar,
// and the list sections show the list on one side and the song on the other,
// like an open hymn book. It is the SAME container in both cases, so opening or
// closing the phone never throws away the song you were reading.
//
// DETAILED (#2283, plan docs/plans/iphone-duo-2283.md section 3.1, decision D-022 OD-2):
// before this, iOS chose between two different view trees with
// `if horizontalSizeClass == .compact { TabView } else { NavigationSplitView }`, so
// every width change (an iPhone Duo opening or closing; an iPad changing split
// view) rebuilt the whole screen. Now there is one `TabView` with the
// `.sidebarAdaptable` style (iOS 18+; Apple names it for iPhone Duo's inner screen),
// and each LIST section hosts a two-column `NavigationSplitView` (list, then song)
// that collapses to the usual phone stack when narrow. Pushed screens are kept in
// `AppNavigationState.paths`.
// https://developer.apple.com/documentation/swiftui/tabviewstyle/sidebaradaptable
// https://developer.apple.com/documentation/swiftui/navigationsplitview
#if os(iOS)
import IHAppSupport
import SwiftUI

struct AdaptiveTabShell: View {
    let viewModel: AppRootViewModel
    @Bindable var navigationState: AppNavigationState
    let settingsViewModel: SettingsViewModel

    var body: some View {
        TabView(selection: $navigationState.selectedSection) {
            ForEach(RootSection.allCases) { section in
                Tab(section.title, systemImage: section.systemImage, value: section) {
                    sectionContent(section)
                }
            }
        }
        .tabViewStyle(.sidebarAdaptable)
        .modifier(BottomStatusHost(viewModel: viewModel, navigationState: navigationState))
    }

    /// The sections that are a LIST you choose from, so they get a list-and-song split.
    /// Live and Settings are menus of controls, not lists of songs, so they stay a plain stack.
    private func usesListAndSongSplit(_ section: RootSection) -> Bool {
        switch section {
        case .home, .songbooks, .search, .favorites, .setlists: true
        case .live, .settings: false
        }
    }

    @ViewBuilder
    private func sectionContent(_ section: RootSection) -> some View {
        if usesListAndSongSplit(section) {
            NavigationSplitView {
                sectionRoot(section)
            } detail: {
                ContentUnavailableView(
                    "Select a Song",
                    systemImage: "music.note.list",
                    description: Text("Choose a song from the list to view its lyrics.")
                )
            }
        } else {
            NavigationStack(path: navigationState.pathBinding(for: section)) {
                sectionRoot(section)
            }
        }
    }

    @ViewBuilder
    private func sectionRoot(_ section: RootSection) -> some View {
        switch section {
        case .home: HomeView(rootViewModel: viewModel)
        case .songbooks: SongbooksView(rootViewModel: viewModel)
        case .search: CatalogueListView(viewModel: viewModel)
        case .favorites: FavoritesView(rootViewModel: viewModel)
        case .setlists: SetlistsView(rootViewModel: viewModel)
        case .live: LiveHubView(rootViewModel: viewModel)
        case .settings: SettingsView(rootViewModel: viewModel, settings: settingsViewModel)
        }
    }
}

/// Hosts the "now playing" bar and the live banner.
///
/// #2283 — on iOS 26.1 and later they live in the tab view's own bottom-accessory slot instead of a
/// home-made bar, so they sit correctly beside the vertical bars on an iPhone Duo and clear of the
/// fold. When a song is playing AND a live session is active, the banner keeps its own strip above
/// the tab bar. On iOS 26.0 (no accessory with an on/off switch) the old bottom bars are used.
private struct BottomStatusHost: ViewModifier {
    let viewModel: AppRootViewModel
    let navigationState: AppNavigationState
    @Environment(NowPlayingViewModel.self) private var nowPlayingViewModel

    private var isLive: Bool { viewModel.liveState != .idle }
    private var isPlaying: Bool { nowPlayingViewModel.currentSong != nil }

    @ViewBuilder
    func body(content: Content) -> some View {
        if #available(iOS 26.1, *) {
            content
                .tabViewBottomAccessory(isEnabled: isPlaying || isLive) {
                    if isPlaying {
                        NowPlayingBar(rootViewModel: viewModel, inTabAccessory: true)
                    } else {
                        LiveStatusBanner(rootViewModel: viewModel, navigationState: navigationState)
                    }
                }
                .safeAreaInset(edge: .bottom) {
                    if isPlaying && isLive {
                        LiveStatusBanner(rootViewModel: viewModel, navigationState: navigationState)
                    }
                }
        } else {
            content
                .safeAreaInset(edge: .bottom) {
                    VStack(spacing: 4) {
                        NowPlayingBar(rootViewModel: viewModel)
                        LiveStatusBanner(rootViewModel: viewModel, navigationState: navigationState)
                    }
                }
        }
    }
}
#endif
