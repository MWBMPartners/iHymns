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
// that collapses to the usual phone stack when narrow. What the reader PICKED in a list is the song side's
// starting screen (`AppNavigationState.selection`, a `SectionRoute`); screens pushed on top of it are kept in
// `AppNavigationState.paths`; both are saved for the next launch (`SavedPlace`). D-023, plan
// docs/plans/duo-keep-place-taps-2283.md.
// https://developer.apple.com/documentation/swiftui/tabviewstyle/sidebaradaptable
// https://developer.apple.com/documentation/swiftui/navigationsplitview
#if os(iOS)
import IHAppSupport
import IHModels
import SwiftUI

struct AdaptiveTabShell: View {
    let viewModel: AppRootViewModel
    @Bindable var navigationState: AppNavigationState
    let settingsViewModel: SettingsViewModel
    /// The remembered place, kept per window by the system (restored after the app was closed in the
    /// background; Apple's convention is that a force-quit forgets it, D-023).
    @SceneStorage("ihymns.place") private var savedPlaceData: Data?
    @State private var didRestorePlace = false
    @State private var saveTask: Task<Void, Never>?
    @Environment(\.scenePhase) private var scenePhase
    @Environment(\.horizontalSizeClass) private var horizontalSizeClass

    @Environment(\.verticalSizeClass) private var verticalSizeClass
    /// The person's own tabs (Settings, Tab Bar). Kept on the device, so every window follows it.
    @AppStorage(TabPlan.storageKey) private var savedTabs = ""
    private var plan: TabPlan { TabPlan(saved: savedTabs) }

    /// A phone's width, upright or sideways. An open iPhone Duo and an iPad have room for everything.
    private var isNarrow: Bool { horizontalSizeClass == .compact || verticalSizeClass == .compact }

    private func fitTabs() { navigationState.fit(phoneTabs: isNarrow ? plan.chosen : nil) }

    var body: some View {
        TabView(selection: $navigationState.selectedSection) {
            ForEach(plan.order) { section in
                Tab(section.title, systemImage: section.systemImage, value: section) {
                    sectionContent(section)
                        // S1 (#2403, D-125): ordinary pages end above the now-playing strip, so their last rows can be scrolled
                        // clear of it. Song pages leave their own room (`stripBottomMargin`), so they get none here.
                        .contentMargins(.bottom, navigationState.songPageShowing ? 0 : navigationState.bottomStripHeight, for: .scrollContent)
                        // D-118 (#2403): on iPhone the tab bar is hidden while a song page or Compare is open, so it is
                        // never drawn over that page's bottom buttons. Decided here, from the list of open song
                        // pages, so it also holds for a song restored after the app was reopened.
                        .toolbarVisibility(horizontalSizeClass == .compact && navigationState.songPageShowing ? .hidden : .automatic, for: .tabBar)
                        .environment(\.hostSection, section)
                        // D-125 (#2403): how tall the tab bar is, measured from the room the tab leaves at the bottom
                        // (all of it minus the screen's own bottom edge), so the strip can sit just above it.
                        .onGeometryChange(for: CGFloat.self) { $0.safeAreaInsets.bottom } action: { inset in
                            guard section == navigationState.selectedSection else { return }
                            let inset = inset.rounded()
                            navigationState.rawTabInset = inset
                            guard !(horizontalSizeClass == .compact && navigationState.songPageShowing) else { return }
                            navigationState.tabContentBottomInset = inset
                        }
                }
                .hidden(!plan.isShown(section, wide: !isNarrow))
            }
        }
        .tabViewStyle(.sidebarAdaptable)
        // A section with no tab here (Settings, Live & TV) opens over the top.
        .sheet(item: $navigationState.sheetSection) { section in
            sectionContent(section, isSheet: true)
                .ihSheetScope()
        }
        .onChange(of: isNarrow) { _, _ in fitTabs() }
        .onChange(of: savedTabs) { _, _ in fitTabs() }
        .onChange(of: horizontalSizeClass == .compact && navigationState.songPageShowing, initial: true) { _, hidden in
            navigationState.tabBarHiddenForSong = hidden
        }
        .environment(\.isInAdaptiveShell, true)
        .modifier(BottomStatusHost(viewModel: viewModel, navigationState: navigationState))
        // Remember the place for the next launch, and put it back once when the shell first appears
        // (before any link from launch, which always wins: `restore` skips what a link already chose).
        .onAppear {
            restorePlaceOnce()
            fitTabs()
            #if DEBUG
            openDemoServiceIfAsked()
            #endif
        }
        // The cheap readout of the place changes only when something worth saving changed; it is saved after a
        // short pause so a burst of changes (a swipe through songs) is encoded once, not on every pass.
        .onChange(of: "\(navigationState.selectedSection.rawValue)|\(navigationState.placeDescription)") { scheduleSave() }
        .onChange(of: scenePhase) { _, phase in if phase != .active { saveNow() } }
        // Set lists are personal. Once the saved sign-in has been looked at, a signed-out launch clears them from
        // the remembered place, a signed-in one drops those that no longer exist (on every relevant change).
        .onChange(of: PersonalPlaceInputs(viewModel: viewModel), initial: true) { reconcilePersonalPlace() }
        #if DEBUG
        .overlay(alignment: .topLeading) {
            VStack(alignment: .leading, spacing: 0) {
                Text("depth \(RootSection.allCases.map { navigationState.depth(of: $0) }.map(String.init).joined(separator: ","))")
                    .accessibilityIdentifier("debug.pathDepths")
                Text("place \(navigationState.placeDescription)")
                    .accessibilityIdentifier("debug.place")
            }
            .font(.system(size: 1)).opacity(0.01)
        }
        #endif
    }

    #if DEBUG
    /// UI tests only (D-125, #2403): `-IHYMNS_DEMO_SERVICE` opens the first of three songs as a set-list service in
    /// Search, so the strip can be checked against the set-list bar (Previous, List, Next).
    private func openDemoServiceIfAsked() {
        guard ProcessInfo.processInfo.arguments.contains("-IHYMNS_DEMO_SERVICE") else { return }
        Task { @MainActor in
            try? await Task.sleep(for: .seconds(2))
            let ids = ["HYM-0001", "HYM-0002", "HYM-0003"].compactMap { SongID(rawValue: $0) }
            guard let first = ids.first else { return }
            navigationState.show(.pager(SongPagerRequest(songId: first, context: SongNavigationContext(songIds: ids), setlistId: "demo-service")), in: .search)
        }
    }
    #endif

    private func restorePlaceOnce() {
        guard !didRestorePlace else { return }
        didRestorePlace = true
        var data = savedPlaceData
        #if DEBUG
        if ProcessInfo.processInfo.arguments.contains("-IHYMNS_PLACE_FROM_DEFAULTS") {
            data = UserDefaults.standard.data(forKey: "ihymns.place.debug")
        }
        #endif
        SavedPlace.decoded(data)?.restore(into: navigationState)
        reconcilePersonalPlace()
    }

    private func scheduleSave() {
        saveTask?.cancel()
        saveTask = Task {
            try? await Task.sleep(for: .milliseconds(400))
            guard !Task.isCancelled else { return }
            saveNow()
        }
    }

    private func saveNow() {
        saveTask?.cancel()
        let place = SavedPlace.capture(from: navigationState)
        savedPlaceData = place.encoded()
        #if DEBUG
        // UI tests cannot make the system end the app and bring scene storage back, so a Debug-only copy
        // in UserDefaults lets them prove the restore path (encode, decode, restore, show) end to end.
        if ProcessInfo.processInfo.arguments.contains("-IHYMNS_PLACE_TO_DEFAULTS") {
            UserDefaults.standard.set(place.encoded(), forKey: "ihymns.place.debug")
        }
        #endif
    }

    private func reconcilePersonalPlace() {
        guard viewModel.hasFinishedSessionRestore else { return }
        if !viewModel.sessionState.isSignedIn {
            SavedPlace.clearPersonal(in: navigationState)
        } else if viewModel.hasLoadedSetlistsFromCache {
            SavedPlace.pruneSetlists(in: navigationState, existingIds: Set(viewModel.setlists.map(\.id)))
        }
    }

    @ViewBuilder
    private func sectionContent(_ section: RootSection, isSheet: Bool = false) -> some View {
        if section.hasListAndSongSplit {
            ListAndSongSplit(section: section, viewModel: viewModel, navigationState: navigationState) {
                sectionRoot(section).modifier(SheetDoneButton(shown: isSheet, navigationState: navigationState))
            }
        } else {
            NavigationStack(path: navigationState.pathBinding(for: section)) {
                sectionRoot(section).modifier(SheetDoneButton(shown: isSheet, navigationState: navigationState))
            }
        }
    }

    @ViewBuilder
    private func sectionRoot(_ section: RootSection) -> some View {
        switch section {
        case .home: HomeView(rootViewModel: viewModel)
        case .songbooks: SongbooksView(rootViewModel: viewModel)
        case .search: CatalogueListView(viewModel: viewModel)
        case .number: NumberSectionView(rootViewModel: viewModel)
        case .library: LibraryView(rootViewModel: viewModel)
        case .shuffle: ShuffleSectionView(rootViewModel: viewModel)
        case .live: LiveHubView(rootViewModel: viewModel)
        case .settings: SettingsView(rootViewModel: viewModel, settings: settingsViewModel)
        }
    }
}

/// Everything `reconcilePersonalPlace` reads, so the shell re-checks when any of it changes.
private struct SheetDoneButton: ViewModifier {
    let shown: Bool
    let navigationState: AppNavigationState

    func body(content: Content) -> some View {
        content.toolbar {
            if shown {
                ToolbarItem(placement: .cancellationAction) { Button("Done") { navigationState.sheetSection = nil } }
            }
        }
    }
}

private struct PersonalPlaceInputs: Equatable {
    let finishedRestore: Bool
    let signedIn: Bool
    let loadedSetlists: Bool
    let setlistIds: [String]

    @MainActor
    init(viewModel: AppRootViewModel) {
        finishedRestore = viewModel.hasFinishedSessionRestore
        signedIn = viewModel.sessionState.isSignedIn
        loadedSetlists = viewModel.hasLoadedSetlistsFromCache
        setlistIds = viewModel.setlists.map(\.id)
    }
}

/// One list section: the list on one side, the song on the other (a plain phone stack when narrow).
///
/// The song side starts with what the reader picked (`navigationState.selection[section]`), and screens
/// pushed on top of it live in the saved path. The split view's own `preferredCompactColumn` is bound to
/// the saved compact column, so a closed phone shows the song side after a pick and Back returns to the
/// list. The column visibility is this view's own state, so what the system does while the phone folds
/// never touches the reading spread. Only the song screen's "Spread" button (through
/// `AppNavigationState.spreadSections`, per section) hides the list, and only while a song is showing.
private struct ListAndSongSplit<Root: View>: View {
    let section: RootSection
    let viewModel: AppRootViewModel
    @Bindable var navigationState: AppNavigationState
    @ViewBuilder let root: () -> Root
    @State private var columnVisibility = NavigationSplitViewVisibility.all
    /// A closed phone is compact width (one column on screen); an open Duo or an iPad is not.
    @Environment(\.horizontalSizeClass) private var horizontalSizeClass

    var body: some View {
        NavigationSplitView(
            columnVisibility: $columnVisibility,
            preferredCompactColumn: navigationState.compactColumnBinding(for: section, isCollapsed: horizontalSizeClass == .compact)
        ) {
            // The tab view already has a sidebar button; this column's own "Hide Sidebar" button
            // looked the same and did something different (hid the list), so it is removed (#2283,
            // owner answer: keep one). Hiding the list for reading is the song screen's "Spread" button.
            root()
                .toolbar(removing: .sidebarToggle)
                // D-134 (#2403): with a song open beside the list, the list ends above the strip (the shell leaves no room then).
                .contentMargins(.bottom, navigationState.listColumnBottomMargin, for: .scrollContent)
                .environment(\.sectionListContext, SectionListContext(section: section, state: navigationState))
        } detail: {
            NavigationStack(path: navigationState.pathBinding(for: section)) {
                SectionRouteRoot(route: navigationState.selection[section], rootViewModel: viewModel)
                    .ihSectionDestinations(rootViewModel: viewModel)
            }
            // #2403 (S-A): the "which page is this" mark goes on the stack, not on the page at its root. On the root it
            // made a new page appear and disappear in the same instant (entry removed, song load cancelled), so the
            // second song opened from a list showed "Couldn't Load Song".
            .id(navigationState.selection[section])
            .environment(\.songSideSection, section)
        }
        // The list column is hidden only for this section's own spread AND while a song is showing,
        // so Back (or anything that empties the song side) always brings the list back.
        .onChange(of: navigationState.isSpread(in: section), initial: true) { _, spread in
            columnVisibility = spread ? .detailOnly : .all
        }
        // The spread belongs to the song that asked for it: when a screen leaves the song side it ends.
        .onChange(of: navigationState.depth(of: section)) { old, new in
            if new < old { navigationState.setSpread(false, in: section) }
        }
    }
}

/// Hosts the "now playing" bar and the live banner as a strip above the bottom of the screen.
///
/// #2283 — tried first: the tab view's own bottom-accessory slot. Checked on the iPhone Duo simulator
/// (closed and open, 27.3): while the tab bar is the vertical side strip, the accessory is NOT drawn
/// (the song title is in the accessibility tree but nothing is visible, so the now-playing bar would be
/// silently missing), while this plain safe-area strip is drawn above the bottom edge and clear of the
/// side strip. So the strip is used on every layout. `NowPlayingBar.inTabAccessory` is kept for a
/// later retry once Apple changes this.
private struct BottomStatusHost: ViewModifier {
    let viewModel: AppRootViewModel
    let navigationState: AppNavigationState
    /// D-120 and D-125 (#2403): the strip sits just above whatever is at the bottom: the song's buttons, a set-list
    /// bar, or the tab bar (`AppNavigationState.bottomLift`). The lift is capped to the real room (`AppNavigationState.liftRoom`, D-134) so the strip stays clear of the top bar in landscape with large text.
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    func body(content: Content) -> some View {
        content
            .safeAreaInset(edge: .bottom) {
                VStack(spacing: 4) {
                    TVNowShowingBar(rootViewModel: viewModel)
                    NowPlayingBar(rootViewModel: viewModel)
                    LiveStatusBanner(rootViewModel: viewModel, navigationState: navigationState)
                }
                // Sit just above whatever is at the bottom (D-125).
                .onGeometryChange(for: CGFloat.self) { $0.size.height } action: { navigationState.bottomStripHeight = $0 }
                .padding(.bottom, navigationState.bottomLift)
                .animation(reduceMotion ? nil : .default, value: navigationState.bottomLift)
            }
            // Measured OUTSIDE the strip's own inset, so it is the screen's real bottom edge (home indicator) and
            // does not grow when the strip appears.
            .onGeometryChange(for: CGFloat.self) { $0.safeAreaInsets.bottom } action: { navigationState.screenBottomInset = $0 }
            .onGeometryChange(for: CGFloat.self) { $0.size.height } action: { navigationState.shellHeight = $0 }
    }
}
#endif
