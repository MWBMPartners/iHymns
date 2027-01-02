// AppRootViewModel+Live.swift
// IHFeatures
//
// ELI5: The one function that builds the REAL app — wires up the real
// Keychain, the real network client, and (for now) an in-memory offline
// cache, all pointed at one server environment.
//
// DETAILED: #1399's original composition-root factory, split out of
// `AppRootViewModel.swift` itself (native login/account UI + favourites
// task) purely to keep that file from re-growing past the repo's
// LOC-budget tripwire (`Scripts/loc-budget.sh`) now that it also carries
// `favorites`/`currentUser` state — the exact same "a Swift extension can't
// add new STORED properties, so behaviour-only code is free to live in its
// own file" reasoning `AppRootViewModel+Search.swift`'s own header already
// documents. `makeLive(environment:)` itself is UNCHANGED from its original
// `AppRootViewModel.swift` home — this is a pure file move, not a
// behavioural edit.
import Foundation
import IHAPI
import IHAuth
import IHLive
import IHLiveActivity
import IHPersistence

extension AppRootViewModel {
    /// Builds the "real" four-engine composition every live app shell
    /// should use — Keychain-backed auth, the given API environment, and a
    /// REAL on-disk offline cache — centralised here so this exact wiring is
    /// defined ONCE rather than repeated (and inevitably drifting) across
    /// `IHymnsApp.swift`/a future `IHymnsTVApp.swift`/`IHymnsWatchApp.swift`
    /// real-screen wiring.
    ///
    /// ELI5: "Build me the real app, talking to this environment."
    ///
    /// DETAILED: #1399's original Phase-0 version of this factory opened an
    /// IN-MEMORY `OfflineStore(path: nil)` — an honest placeholder at the
    /// time, since nothing yet WROTE anything worth persisting (the
    /// `song_summary` cache table existed but no call site ever upserted
    /// into it). #181's favourites feature is the first genuinely
    /// persist-worthy write this package makes, and its own brief is
    /// explicit that a favourite made offline must "survive relaunch" — an
    /// in-memory database, by definition, cannot do that (every row
    /// vanishes the moment the process exits). `offlineStorePath()` below
    /// switches this factory to a REAL on-disk SQLite file, which also
    /// happens to make the pre-existing `song_summary` cache durable across
    /// relaunches for the first time too — a welcome side effect, not scope
    /// creep: it was always going to need a real path eventually (strategy
    /// §3.4's "#187 offline" Phase-1 work), and #181 is what actually needs
    /// it now. Every EXISTING test in this package still opens its own
    /// `OfflineStore(path: nil)` directly (never through this factory), so
    /// this change has zero effect on `swift test`.
    @MainActor
    public static func makeLive(environment: APIEnvironment) -> AppRootViewModel {
        // An earlier version's file fetches could leave the website's sign-in cookie behind, which
        // would answer for whoever was signed in then (#2607).
        HTTPCookieStorage.shared.cookies?.filter { $0.name == "ihymns_auth" }
            .forEach { HTTPCookieStorage.shared.deleteCookie($0) }
        // Song reads wait until the saved sign-in is in place (#2607).
        let apiClient = APIClient(environment: environment, holdsSongsUntilSignInIsKnown: true)
        // PR 3b (I2a, #2180): the device's OWN sign-in lives in a this-device-only
        // Keychain item built by `AuthStorage.live()`, which is the one place the
        // Keychain items and their per-platform settings are decided. The older
        // apps' shared item is no longer saved over by this app.
        let authStorage = AuthStorage.live()
        let sessionController = SessionController(
            tokenStore: authStorage.deviceTokenStore,
            apiClient: apiClient,
            deviceSignIn: authStorage.support
        )
        // swiftlint:disable:next force_try
        let offlineStore = try! OfflineStore(
            path: offlineStorePath(), mediaCacheDirectory: mediaCacheDirectory(), legacyNotes: .readFromDefaults()
        )
        // The older notes were only needed by the one-off copy; forget them once the older tables are gone (#2300 S10).
        if offlineStore.oldSavedItemTablesRemoved { LegacySavedItemNotes.forgetFromDefaults() }
        let liveFollowEngine = LiveFollowEngine(apiClient: apiClient)
        // PR-10 (#1426, #1427) — the composition root stays the ONE real
        // wiring; an explicit instance here (rather than relying on
        // `AppRootViewModel.init`'s own defaulted fallback) keeps every
        // engine this view model owns visibly constructed in one place.
        let serviceModeEngine = ServiceModeEngine(apiClient: apiClient)

        let viewModel = AppRootViewModel(
            sessionController: sessionController,
            apiClient: apiClient,
            offlineStore: offlineStore,
            liveFollowEngine: liveFollowEngine,
            serviceModeEngine: serviceModeEngine,
            nowSingingActivity: makeNowSingingActivityController(),
            connectivityMonitor: NetworkPathConnectivityMonitor()
        )
        // Started here, not by a screen, so the held reads are never left waiting for one to appear.
        Task { await viewModel.restoreSessionIfNeeded() }
        return viewModel
    }

    /// PR-16 (#1429) — the ONE place the REAL `NowSingingActivityController`
    /// is ever constructed, mirroring this file's own "wiring is defined
    /// ONCE here, never repeated across app shells" charter. `nil` on every
    /// platform without ActivityKit (`IHLiveActivity`'s own `#if os(iOS) &&
    /// canImport(ActivityKit)` gate) — `AppRootViewModel`'s every
    /// Live-Activity call site is written to treat that `nil` as a silent
    /// no-op.
    ///
    /// ELI5: "If this device can actually show a Live Activity, build the
    /// real controller for it — otherwise, there's nothing to build."
    @MainActor
    private static func makeNowSingingActivityController() -> (any NowSingingActivityControlling)? {
        #if os(iOS) && canImport(ActivityKit)
        return NowSingingActivityController()
        #else
        return nil
        #endif
    }

    /// The on-disk path for the live app's offline database — inside the
    /// platform's standard Application Support directory (identical API on
    /// every Apple platform this package targets, per Apple's
    /// `FileManager.SearchPathDirectory` docs:
    /// https://developer.apple.com/documentation/foundation/filemanager/searchpathdirectory/applicationsupportdirectory),
    /// in an `iHymns` subfolder (created if missing) so this database file
    /// never collides with another app's data on macOS's shared-per-user
    /// Application Support root.
    ///
    /// ELI5: "Where on this device should we keep the offline notebook
    /// file, so it's still there next time the app opens?"
    ///
    /// DETAILED: Falls back to `temporaryDirectory` only in the practically
    /// -unreachable case `FileManager` can't resolve Application Support at
    /// all — still a valid writable path (so `OfflineStore.init` never
    /// force-unwraps into a crash), just one the OS may purge sooner; this
    /// mirrors the defensive-but-never-blocking posture the rest of this
    /// package takes toward storage failures (e.g. `CachedSongSummary
    /// .toSongSummary()`'s "one bad row never takes down the cache").
    private static func offlineStorePath() -> String {
        let base = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask).first
            ?? FileManager.default.temporaryDirectory
        let directory = base.appendingPathComponent("iHymns", isDirectory: true)
        try? FileManager.default.createDirectory(at: directory, withIntermediateDirectories: true)
        return directory.appendingPathComponent("offline.sqlite").path
    }

    /// The on-disk directory for the live app's cached media FILES (#1440)
    /// — a `MediaCache` subfolder alongside `offlineStorePath()`'s own
    /// `offline.sqlite`, inside the SAME `iHymns` Application Support
    /// folder (never a second top-level location) so both halves of this
    /// device's offline data live under one predictable root. `OfflineStore
    /// .init(path:mediaCacheDirectory:)` itself creates this directory if
    /// it doesn't already exist, so this function only needs to compute the
    /// path — see that initializer's own doc comment.
    ///
    /// ELI5: "Where on this device should we keep downloaded audio/PDF/MIDI/
    /// MusicXML files?"
    private static func mediaCacheDirectory() -> URL {
        let base = FileManager.default.urls(for: .applicationSupportDirectory, in: .userDomainMask).first
            ?? FileManager.default.temporaryDirectory
        return base.appendingPathComponent("iHymns", isDirectory: true).appendingPathComponent("MediaCache", isDirectory: true)
    }
}
