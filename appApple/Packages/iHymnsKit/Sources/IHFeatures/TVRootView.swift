// TVRootView.swift
// IHFeatures
//
// ELI5: The tvOS app's actual home screen — a tab bar with "Home" (shelves
// of big tiles: Continue, Song of the Day, Songbooks, Recently projected),
// "Project" (the live projection screen), "Songbooks," "Search," "Live"
// (PR-15's server-following projector), and "Settings" (the trusted-remotes/
// pairing screens), each reusing the EXACT SAME shared screens the iOS/Mac app
// already has (or, for Settings/Live, tvOS-only content).
//
// DETAILED: #1504/#1421/#1428 (`.claude/apple-phase2-pr5-spec.md` §5.3,
// `.claude/apple-phase2-pr6-spec.md` §6.3, `.claude/apple-native-strategy.md`
// §2.4.7). Strategy §2.2's tvOS tab set is Home · Songbooks · Search ·
// Project · Settings. Home was deferred here until H1 (#2343, D-043): it is now
// the FIRST tab (`TVHomeView`, shelves of large tiles; a press hands the song
// to the one `ProjectionViewModel` and switches to Project). Tab numbers live
// in the `TVTab` enum below, never as bare numbers. Settings is NO LONGER
// deferred as of #1421 — PR-5's own header comment named "PR-6's
// trusted-remotes/pairing screens" as the reason it was waiting, and this
// is that PR. Shipping Project/Songbooks/Search/Settings now — reusing
// `SongbooksView`/`CatalogueListView` completely unmodified — proves the
// shared-screen composition works on tvOS well before Home needs to be
// designed for it. PR-15 (#1428) adds the 5th tab, "Live" — a SEPARATE,
// SECOND `ServiceModeEngine` instance (never the root `viewModel`'s own —
// `TVServiceFollowCoordinator.swift`'s own header explains the
// single-consumer reason why), but driving the SAME SINGLE
// `projectionViewModel` this file already builds — `ProjectionViewModel`
// is deliberately driver-agnostic (its own header: "it can be driven by
// ANYTHING"), so the Siri Remote (`ProjectionSceneView`), the LAN remote
// (`TVRemoteControlCoordinator`), and now the server-following loop
// (`followCoordinator`) all call methods on the ONE canonical instance —
// there is still only ONE "what's actually on screen" truth, whichever
// driver last moved it.
//
// Compiles on EVERY platform this package targets (it's built by the
// macOS `swift test`/build gate too) — only the `iHymnsTV` app shell
// (`IHymnsTVApp.swift`) actually instantiates it, mirroring the posture
// `RootContainerView`'s own header documents for ITS `#else` (tvOS/watchOS)
// branch, which this task does NOT touch (dead code for now — a future PR
// may consolidate the two root views).
import IHAPI
import IHAppSupport
import IHDesign
import IHLive
import SwiftUI

/// The tabs, in order. The raw value is the tag; always use the name, never a bare number.
enum TVTab: Int {
    case home = 0, project, songbooks, search, live, settings
}

/// The tvOS shell's root view: `TabView { Home · Project · Songbooks · Search ·
/// Live · Settings }`, with the pairing overlay layered on top while active.
public struct TVRootView: View {
    private let viewModel: AppRootViewModel

    /// The ONE `ProjectionViewModel` this app run uses — built from
    /// `viewModel.songDetail(id:)` (the SAME "one `APIClient` per app run,
    /// reached through the root view model" pass-through every other
    /// screen already uses), never a second `APIClient`/`AppRootViewModel`.
    /// Shared by EVERY driver, including PR-15's `followCoordinator` below
    /// — see this file's header.
    @State private var projectionViewModel: ProjectionViewModel

    /// The ONE `TVRemoteControlCoordinator` this app run uses (#1421) —
    /// built alongside `projectionViewModel` in `init` (it needs that SAME
    /// instance, not a second one) so the listener ↔ projection bridge
    /// drives the identical view-model the Siri-Remote driver
    /// (`ProjectionSceneView`) does.
    @State private var coordinator: TVRemoteControlCoordinator

    /// PR-15 (#1428): the ONE `TVServiceFollowCoordinator` this app run
    /// uses — its own `ServiceModeEngine(apiClient: viewModel.apiClient)`
    /// is a SECOND, independent engine instance (never the root
    /// `viewModel`'s own — the single-consumer rule this file's header
    /// explains), constructed HERE (never inside the coordinator itself,
    /// same "engines are injected, never self-constructed" rule
    /// `AppRootViewModel.init`'s header documents) so it is visibly this
    /// composition root's responsibility, exactly like `coordinator` above.
    @State private var followCoordinator: TVServiceFollowCoordinator

    /// H1 (#2343): the Home shelves' data and "recently projected" notebook. Fed by what the ONE
    /// `projectionViewModel` shows, whichever driver moved it.
    @State private var homeViewModel: TVHomeViewModel

    /// Which tab is showing. Only the Debug screenshot mode (#2275) ever sets it from outside.
    @State private var selectedTab = TVTab.home.rawValue

    /// PR-15: forwards app-level backgrounding to `followCoordinator` —
    /// the `RemoteControlView.swift`/`AppRootViewModel.setLiveScenePhaseActive(_:)`
    /// precedent, applied to this SECOND engine.
    @Environment(\.scenePhase) private var scenePhase

    /// - Parameter viewModel: `AppRootViewModel` is `@MainActor`; the
    ///   `fetchSongDetail` closure below is `@Sendable async` and simply
    ///   `await`s onto it — fine under strict concurrency (the closure
    ///   never touches `viewModel`'s isolated state directly, only calls
    ///   its own `async` method, which is what makes crossing into the
    ///   `@Sendable` closure type sound here).
    public init(viewModel: AppRootViewModel) {
        self.viewModel = viewModel
        let projectionViewModel = ProjectionViewModel(fetchSongAnswer: { id in
            try await viewModel.songDetailAnswer(id: id)
        })
        _projectionViewModel = State(initialValue: projectionViewModel)
        _coordinator = State(initialValue: TVRemoteControlCoordinator(projectionViewModel: projectionViewModel))
        _homeViewModel = State(initialValue: TVHomeViewModel(rootViewModel: viewModel))
        _followCoordinator = State(initialValue: TVServiceFollowCoordinator(
            projectionViewModel: projectionViewModel, engine: TVServiceFollowCoordinator.makeProjectorEngine(apiClient: viewModel.apiClient),
            assetBaseURL: viewModel.apiClient.environment.baseURL
        ))
    }

    private var isFollowingService: Bool {
        if case .following = followCoordinator.phase { return true }
        return false
    }

    public var body: some View {
        ZStack {
            // `.tabItem { Label(...) }` + `TabView` (not the newer `Tab(_:
            // systemImage:)` builder) — matches `RootContainerView.tabbedRoot`'s
            // existing convention exactly (this repo's modularity rule: one
            // established pattern, not two competing ones for the same thing).
            TabView(selection: $selectedTab) {
                TVHomeView(
                    viewModel: homeViewModel,
                    isFollowingService: isFollowingService,
                    leaveService: { await followCoordinator.leave() },
                    project: { id in await projectionViewModel.selectSong(songId: id) },
                    onProjected: { selectedTab = TVTab.project.rawValue }
                )
                .tabItem { Label("Home", systemImage: "house") }
                .tag(TVTab.home.rawValue)

                ProjectionSceneView(rootViewModel: viewModel, viewModel: projectionViewModel)
                    .tabItem { Label("Project", systemImage: "tv") }
                    .tag(TVTab.project.rawValue)

                NavigationStack {
                    SongbooksView(rootViewModel: viewModel)
                }
                .tabItem { Label("Songbooks", systemImage: "books.vertical") }
                    .tag(TVTab.songbooks.rawValue)

                NavigationStack {
                    CatalogueListView(viewModel: viewModel)
                }
                .tabItem { Label("Search", systemImage: "magnifyingglass") }
                    .tag(TVTab.search.rawValue)

                // PR-15 (#1428) — the server-following projector tab. No
                // `NavigationStack` (matches "Project" above, also a
                // full-bleed surface with no navigation chrome of its own).
                TVServiceFollowView(projectionViewModel: projectionViewModel, coordinator: followCoordinator)
                    .tabItem { Label("Live", systemImage: "dot.radiowaves.left.and.right") }
                    .tag(TVTab.live.rawValue)

                NavigationStack {
                    TVSettingsRemoteView(coordinator: coordinator, rootViewModel: viewModel)
                }
                .tabItem { Label("Settings", systemImage: "gear") }
                    .tag(TVTab.settings.rawValue)
            }

            // The pairing ceremony overlay — a full-bleed layer ABOVE the
            // tabs while a ceremony is running, never a sheet/full-screen-
            // cover (a Settings-tab-triggered "Pair a remote…" should feel
            // like the WHOLE TV pausing to pair, not a modal on one tab).
            if coordinator.isPairingActive {
                TVPairingOverlayView(coordinator: coordinator)
            }
        }
        .task {
            // Same two one-shot-guarded calls `RootContainerView
            // .restoreAndSync()` makes — browse works signed-out either way.
            await viewModel.restoreSessionIfNeeded()
            await viewModel.loadFavoritesIfNeeded()
        }
        .task {
            // Idempotent (`TVRemoteControlCoordinator.start()`'s own guard)
            // — starts the LAN listener + spawns its bridge tasks once.
            await coordinator.start()
        }
        .task {
            // PR-15: idempotent (`TVServiceFollowCoordinator.start()`'s own
            // guard) — spawns the events consumer, then attempts a
            // cold-start resume.
            await followCoordinator.start()
        }
        .onChange(of: projectionViewModel.song?.songId) { _, newId in
            // Whatever driver put a song on this TV's screen, write it in the "recently projected" notebook.
            // Whether it is the room's copy is read now: the service may end before it is written (#2607).
            let fromRoom = projectionViewModel.songIsFromRoom
            if let newId { Task { await homeViewModel.recordProjected(newId, fromRoom: fromRoom) } }
        }
        .onChange(of: scenePhase) { _, newPhase in
            followCoordinator.setScenePhaseActive(newPhase == .active)
        }
        .mergeAskDialog(viewModel) // #2300 A6
        .onOpenURL { url in
            // A Top Shelf tile (#2344) opens `ihymns://song/<id>`. The song goes through the same gated
            // fetch as every other press, so a song this reader may not see is refused, never shown.
            guard case .song(let songId)? = DeepLinkRouter.resolve(url) else { return }
            selectedTab = TVTab.project.rawValue
            Task { _ = await projectionViewModel.selectSong(songId: songId) }
        }
        .onReceive(NotificationCenter.default.publisher(for: .ihTVSignInRequested)) { _ in
            // The projection notice's "Sign in" button asks for Settings (it cannot change tabs itself).
            selectedTab = TVTab.settings.rawValue
        }
        // The animated opening (D-051): once per launch, over the first screen, Select or Play/Pause skips it.
        .ihOpening()
    }
}
