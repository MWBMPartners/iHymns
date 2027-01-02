// TVHomeViewModel.swift
// IHFeatures
//
// ELI5: The brain behind the TV Home. It loads today's song and the songbook colours, remembers what
// was shown on this TV, and empties itself whenever who is signed in (or what they may see) changes.
//
// DETAILED: H1 (#2343, D-045). Songs come ONLY from `rootViewModel.loadedCatalogue`, the list the
// server already filtered for this reader (rule #57); nothing here asks for songs by itself. While the
// catalogue is being refetched after a change of reader, Home shows "loading" rather than the old
// list, so a song only the previous reader could see never flashes up.
//
// Scope changes arrive as `.ihContentScopeDidReset` (posted by `AppRootViewModel+ContentScope`, S1).
// On any of its three reasons this clears the recently-shown notebook, today's song and the songbook
// list; on sign-out it also turns "This is my own TV" off.
import Foundation
import IHAPI
import IHModels
import Observation

@MainActor
@Observable
public final class TVHomeViewModel {
    public let home: HomeViewModel
    private let rootViewModel: AppRootViewModel
    private let store: RecentlyProjectedStore
    private let defaults: UserDefaults
    /// H2 (#2344): writes the Apple TV home-screen banner's note from what Home shows.
    private let topShelf: TopShelfPublisher

    private var lastRandom: SongID?
    private(set) var songbooks: [Songbook] = []
    private(set) var recentlyProjected: [RecentlyProjectedEntry]
    /// True from a scope reset until the catalogue has been fetched again.
    private(set) var isRefreshingAfterReset = false

    public init(rootViewModel: AppRootViewModel, store: RecentlyProjectedStore = RecentlyProjectedStore(),
                defaults: UserDefaults = .standard, topShelf: TopShelfPublisher? = nil) {
        self.rootViewModel = rootViewModel
        self.home = HomeViewModel(rootViewModel: rootViewModel)
        self.store = store
        self.defaults = defaults
        self.topShelf = topShelf ?? TopShelfPublisher()
        self.recentlyProjected = store.load()
    }

    var isSignedIn: Bool {
        if case .signedIn = rootViewModel.sessionState { return true }
        return false
    }

    var state: TVHomeState {
        if isRefreshingAfterReset { return .loading }
        switch rootViewModel.catalogueLoadState {
        case .idle, .loading: return .loading
        case .error(let message): return .offline(message)
        case .loaded: return .ready
        }
    }

    /// The tiles, recomputed from live state on every read (never cached) so a hidden song cannot linger.
    func shelves(ownTV: Bool) -> TVHomeShelves {
        guard state == .ready else { return TVHomeShelves() }
        var sotd: SongID?
        if case .loaded(let day) = home.songOfTheDayState { sotd = day.song?.songId }
        return TVHomeShelves.make(
            catalogue: rootViewModel.loadedCatalogue,
            projected: recentlyProjected,
            accountHistory: rootViewModel.recentlyViewedSongs,
            ownTV: ownTV, isSignedIn: isSignedIn,
            songOfTheDay: sotd, songbooks: songbooks
        )
    }

    /// The "Random song" tile: from the list the server served this reader, never asked of the server.
    func randomSong() async -> ShuffleOutcome {
        let outcome = await rootViewModel.shuffle(current: lastRandom)
        if case .song(let song) = outcome { lastRandom = song.songId }
        return outcome
    }

    /// Every song of one book, from the filtered catalogue only, in number order.
    func songs(inBook abbreviation: String) -> [TVSongTile] {
        guard state == .ready else { return [] }
        return rootViewModel.loadedCatalogue
            .filter { $0.songbookAbbreviation == abbreviation }
            .sorted { ($0.number ?? Int.max, $0.title) < ($1.number ?? Int.max, $1.title) }
            .map(TVSongTile.init)
    }

    public func load() async {
        await rootViewModel.loadCatalogueIfNeeded()
        await home.loadIfNeeded()
        if songbooks.isEmpty, let books = try? await rootViewModel.songbooks() { songbooks = books }
        publishTopShelf()
    }

    /// Updates the banner note from what Home shows now. Never account history (the room sees the banner),
    /// and nothing at all while the list is being fetched again after a change of reader.
    private func publishTopShelf() {
        guard !isRefreshingAfterReset, state == .ready else { return }
        topShelf.publish(shelves: shelves(ownTV: false))
    }

    /// The Retry button: fetch everything again.
    public func retry() async {
        await rootViewModel.loadCatalogue()
        await home.load()
        if let books = try? await rootViewModel.songbooks() { songbooks = books }
        publishTopShelf()
    }

    /// Called when a song actually went on this TV's screen, by any driver (Siri Remote, phone, service).
    /// Records nothing while a service is followed by somebody unlicensed (#2607, D-264).
    public func recordProjected(_ id: SongID, fromRoom: Bool = false) async {
        guard await rootViewModel.mayKeepSongs(fromRoom: fromRoom) else { return }
        store.record(id)
        recentlyProjected = store.load()
        publishTopShelf()
    }

    /// The hook for `.ihContentScopeDidReset` (reason raw value as in `ContentScopeReset.Reason`).
    public func handleScopeReset(reason: String?) async {
        store.clear()
        recentlyProjected = []
        songbooks = []
        home.reset()
        if reason == ContentScopeReset.Reason.signedOut.rawValue { TVHomeSettings.setOwnTV(false, defaults) }
        isRefreshingAfterReset = true
        await rootViewModel.loadCatalogue()
        isRefreshingAfterReset = false
        await load()
    }
}
