// AppNavigationState.swift
// IHFeatures
//
// ELI5: "Which top-level tab/sidebar section is showing right now, and is
// the keyboard-shortcuts help sheet open?" — pulled OUT of
// `RootContainerView` into its own small, shared object so a Mac menu-bar
// command (built in the app shell, `IHymnsApp.swift`) can change the
// selected section too, not just a tap on the sidebar/tab bar.
//
// DETAILED: #185 (Apple Phase 1, navigation & UX consolidation) fixes two
// real gaps found while auditing the existing shell against the issue's
// checklist: (1) `RootContainerView`'s compact-width `TabView` had NO
// `selection:` binding at all — it was a plain `TabView { ... .tabItem
// {...} }` with no way to programmatically switch tabs, which is exactly
// what a Mac "Go to Search" (⌘F) menu command, or a future deep-link/
// notification-driven tab switch, needs; (2) "Keyboard shortcuts overlay
// (press ? on iPad/Mac)" was ticked complete on the issue but nothing in
// the codebase implemented it (verified by grepping for
// `CommandGroup`/`onKeyPress`/"shortcuts" before starting — zero hits).
//
// `RootSection` moved here (was a `private enum` at the bottom of
// `RootContainerView.swift`) and made `public` for the SAME reason this
// whole type exists: `IHymnsApp.swift` (a different module — the `IHymns`
// app target, not `IHFeatures`) needs to reference it to build its
// section-switching `CommandGroup`.
//
// `RootSection`/`selectedSection` is NOT folded into `AppRootViewModel`
// itself — that file is already at the repo's LOC-budget tripwire edge
// (397/400 lines) and holds ENGINE state (auth/catalogue/favourites/
// setlists), whereas this is pure UI-chrome state with a completely
// different lifecycle owner (`RootContainerView`/`IHymnsApp`, not the
// app's one `AppRootViewModel`) — the same "extract into its own file
// rather than grow an already-large one" instinct `AppRootViewModel`'s own
// `AppRootViewModel+*.swift` siblings already establish, just for a type
// that was never going to fit there in the first place.
import IHAppSupport
import IHModels
import Observation
import SwiftUI

/// Cross-cutting "what's currently showing / presented" UI state for the
/// app shell — shared between `RootContainerView` (which reads/writes it
/// from taps) and `IHymnsApp`'s Mac menu commands (which write it from
/// keyboard shortcuts).
///
/// ELI5: "Which section am I looking at, and is the shortcuts help sheet
/// open?" — one small object both the screen and the Mac menu bar can
/// change.
@MainActor
@Observable
public final class AppNavigationState {
    /// Which top-level section is currently showing — a tab on iPhone, a
    /// sidebar row on iPad/Mac/vision. Defaults to `.home`, matching
    /// `RootContainerView`'s pre-#185 default exactly (no behaviour change
    /// for anyone who never touches a keyboard shortcut).
    public var selectedSection: RootSection = .home

    /// Whether the "Keyboard Shortcuts" help sheet (`KeyboardShortcutsOverlayView`)
    /// is currently presented — flipped `true` by the Mac ⌘/ command or a
    /// Settings row, and by the sheet's own dismissal back to `false`.
    public var isPresentingKeyboardShortcutsHelp = false
    /// The Number screen asked for from a menu (Mac "Go to Number…", #2580).
    public var isPresentingNumberEntry = false
    /// Goes up when a menu asks for a random song (Mac "Random Song").
    public var shuffleRequests = 0
    /// The last shuffled song, so the next shuffle gives a different one.
    public var lastShuffledSong: SongID?
    /// Song pages on screen: they answer a shuffle themselves, so Back returns to the song being read.
    public var shufflePages: Set<UUID> = []
    /// Screens where a shake does nothing (a set-list service).
    public var shakeBlockers: Set<UUID> = []

    /// #1415 — the ONE way an App Intent (`OpenSongIntent`/
    /// `PlaySongOfTheDayIntent`, `IHFeatures/AppIntents/`) hands a resolved
    /// destination to the UI: the intent runs in-process (via `@Dependency`,
    /// registered on this SAME instance by `Apps/iHymns/Sources/IHymnsApp.swift`'s
    /// `AppDependencyManager.shared.add(dependency:)`), sets this property,
    /// and that app shell's `.onChange(of:)` turns it into the SAME
    /// `incomingDeepLink` presentation a tapped Universal Link already uses
    /// — App Intents feed the EXISTING deep-link pipeline rather than
    /// inventing a second navigation path (this repo's modularity rule,
    /// `.claude/CLAUDE.md`).
    ///
    /// ELI5: "An App Intent just said 'go here' — the app shell picks this
    /// up and shows it, exactly like tapping a shared link would."
    public var pendingDeepLink: DeepLink?

    /// The screens pushed inside each section (#2283). Kept HERE, not inside the
    /// views, so opening or closing an iPhone Duo, rotating, or any other layout
    /// change never throws away the song you were reading. See
    /// `AppNavigationState+Paths.swift` for the helpers that use it.
    ///
    /// ELI5: "For each tab, the list of screens you have opened on top of it."
    public var paths: [RootSection: NavigationPath] = [:]

    /// What each list section's song side starts with (#2283, D-023): the song, songbook or set list the
    /// reader CHOSE in the list, a Home card or a link. The screens in `paths` are pushed on top of it.
    /// Kept here so it survives a layout change and can be saved for the next launch.
    ///
    /// ELI5: "For each tab, which song (or songbook, or set list) did the reader pick?"
    public var selection: [RootSection: SectionRoute] = [:]

    /// Which column each list section shows first while the split view is folded to one column (a closed
    /// phone): `.detail` after a pick, `.sidebar` (the list) otherwise. Bound to the split view's
    /// `preferredCompactColumn`. Measured on the Duo simulator: opening or closing the phone never changes
    /// it, only the reader's own Back or tap does.
    public var compactColumn: [RootSection: NavigationSplitViewColumn] = [:]

    /// The sections whose reading spread is switched on (#2283): in those the list column is hidden so the
    /// words and the companion page (sheet music, translation or details) get the whole screen. It is per
    /// section, so a spread in Search never hides Favourites' list. Use `isSpread(in:)`, which also
    /// requires that a song is actually showing, so a list is never hidden with nothing to read.
    public var spreadSections: Set<RootSection> = []

    /// D-118 and D-120 (#2403): the song pages (and the Compare page) that are open in the app's own screens,
    /// one entry per page, keyed by a number the page makes for itself. The value says whether that page is
    /// drawing its bottom buttons right now. A page adds itself when it appears, updates its entry when its
    /// buttons slide away or come back, and removes itself when it goes. One shared true/false flag was wrong:
    /// when one song replaced another, the new page appeared before the old one left, so the old page's
    /// "gone" wiped out the new page's "here", and the strip dropped back over the buttons.
    /// Pages shown in a sheet never add themselves (they are not in the app's own screens).
    var songPages: [UUID: Bool] = [:]
    /// The section each open page (and each set-list bar) belongs to. Only pages of the section on screen count:
    /// a page in a tab that is not showing must never keep the tab bar hidden or the strip lifted (#2403, D-125).
    var songPageSections: [UUID: RootSection] = [:]
    /// Set-list bars (previous, list, next) that are open, with their measured height (D-125). Keyed like `songPages`.
    var pageBottomBars: [UUID: CGFloat] = [:]
    /// Measured: the room a tab's page leaves at the bottom, and the screen's own bottom edge. Their difference is
    /// the tab bar's real height (0 when the tabs are not at the bottom, as on iPad or an open Duo).
    public var tabContentBottomInset: CGFloat = 0
    public var screenBottomInset: CGFloat = 0
    /// S2 (#2403, D-134): the room the selected tab leaves at the bottom as last reported, whether or not the tab bar
    /// is hidden for a song. Kept apart from `tabContentBottomInset` (which a narrow screen with a song open never
    /// updates) so that opening an iPhone Duo wide re-measures instead of trusting a number taken while held tall.
    public var rawTabInset: CGFloat = 0
    /// The tab bar's real height, in whole points (a tiny change in the measurement must never re-run the layout).
    /// While the shell hides the tab bar for a song, the number kept from before is used; otherwise the latest report.
    public var tabBarHeight: CGFloat {
        let inset = tabBarHiddenForSong ? tabContentBottomInset : rawTabInset
        return max(0, (inset - screenBottomInset).rounded())
    }
    private func inShownSection(_ token: UUID) -> Bool { (songPageSections[token] ?? selectedSection) == selectedSection }

    /// True while ANY open song page is drawing its bottom buttons. The now-playing strip lifts above them;
    /// every other page is unchanged. The system draws those buttons at the very bottom and ignores the space
    /// the app reserves under it, so the strip has to be lifted by hand.
    public var songBottomButtonsShowing: Bool { songPages.contains { inShownSection($0.key) && $0.value } }

    /// True while any song page or Compare page is open (even with its buttons slid away). On iPhone the tab
    /// bar is hidden then, so it can never be drawn over the page's own bottom buttons.
    public var songPageShowing: Bool { songPages.keys.contains { inShownSection($0) } }

    /// D-125 (#2403): how far the now-playing strip is lifted: just above whatever is at the bottom. On a song page
    /// that is the song's own buttons (about 50 points) plus a set-list bar when one is open; on every other page it
    /// is the tab bar (measured). This extends D-120.
    public var bottomLift: CGFloat {
        let setlistBar = pageBottomBars.filter { inShownSection($0.key) }.map(\.value).max() ?? 0
        let lift: CGFloat
        if songPageShowing {
            // The tab bar is hidden on iPhone while a song shows; wide-and-short phones keep it and move the buttons up.
            let tab = tabBarHiddenForSong ? 0 : tabBarHeight
            lift = max(tab, songBottomButtonsShowing ? Self.songButtonsHeight : 0) + setlistBar
        } else if setlistBar > 0 {
            lift = setlistBar
        } else {
            lift = tabBarHeight
        }
        return min(lift, liftRoom)
    }
    /// D-134 (#2403): the most the strip can be lifted: the screen's height, less the room kept clear at the top for
    /// the top bar, less the strip's own height. It follows the real sizes (text size, turned sideways), so the strip
    /// never reaches the top bar and never stops short of what it must clear. Not yet measured (0) means no limit.
    public var liftRoom: CGFloat {
        guard shellHeight > 0 else { return .greatestFiniteMagnitude }
        return max(0, shellHeight - Self.topRoomReserve - bottomStripHeight)
    }
    /// The room kept clear at the top of the screen for the top bar (Back and the song's buttons when they sit up there).
    static let topRoomReserve: CGFloat = 80
    /// Measured: the height of the shell the strip sits in (set beside `screenBottomInset`).
    public var shellHeight: CGFloat = 0
    /// D-134 (#2403): true while a tab bar is drawn at the bottom of a wide screen (an open iPhone Duo held tall).
    /// The song's buttons then go to the top bar, as they do on a large phone turned sideways.
    public var tabBarAtBottom: Bool { tabBarHeight >= Self.tabBarAtBottomMinimum }
    static let tabBarAtBottomMinimum: CGFloat = 20
    /// D-134 (#2403): the room a scrolling LIST beside an open song leaves at its end: the strip's height plus whatever
    /// the strip is lifted above the tab bar (the song's buttons, a set-list bar). With no song page showing it is the strip's height
    /// alone: the shell's own margin is replaced by this one (S1), so it must not be zero.
    public var listColumnBottomMargin: CGFloat {
        guard songPageShowing else { return bottomStripHeight }
        return bottomStripHeight + max(0, bottomLift - tabBarHeight)
    }
    /// True while the shell hides the tab bar for an open song page (iPhone, narrow width). Set by the shell.
    public var tabBarHiddenForSong = false
    /// The song page's bottom buttons are about 36 points high and never grow with text size (checked at the largest sizes).
    static let songButtonsHeight: CGFloat = 50

    /// How tall the now-playing strip is right now (0 when nothing is playing). The song's scroll views leave
    /// this much room at the end, so the last shelf (Related Songs) can be scrolled clear of the strip.
    public var bottomStripHeight: CGFloat = 0

    public init() {}
}

/// The top-level screens `RootContainerView` switches between — a tab on
/// iPhone, a sidebar row on iPad/Mac/vision. `public` (moved out of
/// `RootContainerView.swift`, where it was `private`) so `IHymnsApp.swift`'s
/// Mac `CommandGroup` can target one by name (e.g. `navigationState
/// .selectedSection = .search` for ⌘F).
public enum RootSection: String, CaseIterable, Identifiable, Hashable, Sendable, Codable {
    case home
    case songbooks
    case search
    case favorites
    case setlists
    case live
    // The former standalone `.account` section became `.settings`: the
    // Settings screen (`SettingsView`) NESTS the account UI inside it (an
    // "Account" row → `AccountView`), matching the conventional iOS "Apple
    // ID sits at the top of Settings" shape and keeping the compact
    // `TabView` at 7 tabs rather than overflowing into a system "More" tab.
    case settings

    public var id: String { rawValue }

    public var title: String {
        switch self {
        case .home: "Home"
        case .songbooks: "Songbooks"
        case .search: "Search"
        case .favorites: "Favourites"
        case .setlists: "Setlists"
        case .live: "Live"
        case .settings: "Settings"
        }
    }

    public var systemImage: String {
        switch self {
        case .home: "house"
        case .songbooks: "books.vertical"
        case .search: "magnifyingglass"
        case .favorites: "heart"
        case .setlists: "list.bullet.rectangle.portrait"
        case .live: "dot.radiowaves.left.and.right"
        case .settings: "gearshape"
        }
    }

    /// A single digit `1`–`7`, matching this section's position in
    /// `allCases` — the Mac `CommandGroup`'s ⌘1…⌘7 section-switch shortcuts
    /// key off this so the menu labels/shortcuts and this enum's case order
    /// can never drift apart into two competing "which number is Search?"
    /// sources of truth.
    public var keyboardShortcutDigit: Character {
        let index = Self.allCases.firstIndex(of: self) ?? 0
        return Character("\(index + 1)")
    }
}
