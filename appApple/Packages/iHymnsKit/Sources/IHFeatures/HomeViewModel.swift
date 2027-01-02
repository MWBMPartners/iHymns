// HomeViewModel.swift
// IHFeatures
//
// ELI5: The little helper behind the Home screen — asks for today's
// featured song over the network and remembers whether that's still
// loading, succeeded, or failed; also hands `HomeView` the "Continue
// Reading" song and the "Recently Viewed" shelf list, both read straight
// from `AppRootViewModel` (this view model owns no persistence of its own).
//
// DETAILED: #183 (Apple P1 Home surface: "SOTD hero + resume + live banner
// + favourites shelf" per strategy §2.2, narrowed by this task's own brief
// to hero + resume + a browse-songbooks shelf + a recently-viewed shelf —
// see `HomeView.swift`'s header for why a live banner/favourites shelf
// aren't built here). Mirrors `SongbooksViewModel`'s shape exactly: a
// per-screen view model (constructed fresh by `HomeView`, unlike the single
// app-wide `AppRootViewModel`) that delegates the actual network call to
// `AppRootViewModel.songOfTheDay()` rather than holding an `APIClient` of
// its own — there is exactly ONE `APIClient` instance per app run (owned by
// `AppRootViewModel`), and every screen that needs a network call reaches
// it through that one root view model.
//
// #1457 UPDATE — `activitySummary` reads `UsageActivityStore` (#1446, the
// SAME local-only store the full "Your Activity" screen uses — never a
// second copy) directly, purely LOCAL and synchronous (no network, no
// `AppRootViewModel` pass-through needed), so it's a plain computed
// property rather than a `load()`-populated stored one — mirrors
// `resumeSong`'s identical "recompute at render time" shape one section up.
import IHAPI
import IHModels
import Observation

/// Loads today's Song of the Day and surfaces the "Continue Reading"/
/// "Recently Viewed" state Home renders alongside it.
///
/// ELI5: "Go get today's featured song, and tell me what I was reading
/// last."
@MainActor
@Observable
public final class HomeViewModel {
    /// The current load state of today's Song of the Day.
    public private(set) var songOfTheDayState: LoadState<SongOfTheDay> = .idle

    private let rootViewModel: AppRootViewModel

    /// Whose answer is on screen, and which load is the latest (#2607): an earlier person's answer
    /// that arrives late is not written.
    private var loadedFor = 0
    private var loadNumber = 0

    /// #1457 — injectable purely for test isolation (a throwaway
    /// `UserDefaults` suite), mirroring `UsageStatsViewModel`'s identical
    /// `store:` parameter; the real app always uses the default.
    private let usageActivityStore: UsageActivityStore

    public init(rootViewModel: AppRootViewModel, usageActivityStore: UsageActivityStore = UsageActivityStore()) {
        self.rootViewModel = rootViewModel
        self.usageActivityStore = usageActivityStore
    }

    /// The Home "Your Activity" card's data — `nil` hides the card
    /// entirely. See `HomeActivitySummary`'s own header for the full "why
    /// this reuses UsageStatsCalculator, never re-forks it" reasoning.
    ///
    /// ELI5: "Is there enough reading activity yet to show a Home card, and
    /// if so, what should it say?"
    public var activitySummary: HomeActivitySummary? {
        HomeActivitySummary.make(from: usageActivityStore.snapshot())
    }

    /// Fetches the Song of the Day, but only if it hasn't already been
    /// fetched (or isn't currently mid-fetch) — safe to call from
    /// `HomeView`'s `.task {}` on every re-appearance (e.g. switching back
    /// to the Home tab) without re-issuing the network call each time.
    ///
    /// ELI5: "Get today's featured song, but only if we don't already have
    /// it."
    public func loadIfNeeded() async {
        // Also when the person has changed since what is shown was read (#2607).
        if case .idle = songOfTheDayState {} else if loadedFor == rootViewModel.readerChange { return }
        await load()
    }

    /// Forces a Song-of-the-Day (re)fetch regardless of current state — the
    /// hook a future manual "retry"/pull-to-refresh action calls into.
    public func load() async {
        loadedFor = rootViewModel.readerChange
        loadNumber += 1
        let mine = loadNumber
        songOfTheDayState = .loading
        do {
            let song = try await rootViewModel.songOfTheDay()
            guard mine == loadNumber else { return }
            songOfTheDayState = .loaded(song)
        } catch let error as APIError {
            guard mine == loadNumber else { return }
            songOfTheDayState = .error(error.userFacingMessage)
        } catch {
            guard mine == loadNumber else { return }
            songOfTheDayState = .error("Something went wrong loading today's song. Please try again.")
        }
    }

    /// Forgets today's Song of the Day so the next `loadIfNeeded()` fetches it again — called when what
    /// this device may show changed (sign-in, sign-out, scope change; H1 #2343), so a title fetched for
    /// the other kind of reader is never kept.
    public func reset() {
        songOfTheDayState = .idle
    }

    /// The most recently opened song, if any — "Continue Reading"'s data
    /// source.
    ///
    /// ELI5: "What was I reading last?"
    ///
    /// DETAILED: A computed property reading straight from
    /// `AppRootViewModel.recentlyViewedSongs` on every access (never cached
    /// into a `HomeViewModel`-owned `@State`/stored property) — `Observable`
    /// tracks the read, so `HomeView` re-renders automatically the moment
    /// `AppRootViewModel.recordRecentlyViewed(_:)` updates that array (e.g.
    /// returning to Home right after reading a song), with no manual
    /// refresh call needed on this type at all.
    public var resumeSong: RecentlyViewedSong? {
        rootViewModel.recentlyViewedSongs.first
    }

    /// Every OTHER recently viewed song, excluding the one already featured
    /// as "Continue Reading" above — the "Recently Viewed" shelf's row set.
    ///
    /// ELI5: "What else have I read lately?"
    public var recentlyViewedShelfSongs: [RecentlyViewedSong] {
        Array(rootViewModel.recentlyViewedSongs.dropFirst())
    }
}
