// AppNavigationState+Paths.swift
// IHFeatures
//
// ELI5: Remembers, for every section of the app, the screens you have opened on
// top of it (a songbook, then a song), so the place is kept when the phone
// is opened or closed, rotated, or the layout changes shape. Also gives deep
// links, App Intents and Mac menu commands one way to say "go to this song in
// that section".
//
// DETAILED (#2283, plan docs/plans/iphone-duo-2283.md section 3.1, D-021/D-022): an iPhone
// Duo changes its width class when opened or closed. Before this, the layout was
// rebuilt on that change and the pushed screens were lost (they lived inside views).
// The per-section `NavigationPath` now lives in `AppNavigationState`, which the app
// shell owns for the whole run, and the section's navigation container binds to it.
// https://developer.apple.com/documentation/swiftui/navigationpath
import IHModels
import SwiftUI

extension AppNavigationState {

    /// A binding to one section's path, for `NavigationStack(path:)`.
    ///
    /// ELI5: "Give this tab's stack the shared list, so it never starts empty by accident."
    public func pathBinding(for section: RootSection) -> Binding<NavigationPath> {
        Binding(
            get: { self.paths[section] ?? NavigationPath() },
            set: { self.paths[section] = $0 }
        )
    }

    /// How many screens are pushed on `section` right now.
    public func depth(of section: RootSection) -> Int {
        paths[section]?.count ?? 0
    }

    /// Shows `section` and pushes `value` on top of it. Used by deep links, App Intents
    /// and menu commands, so they all land in the same place a tap would.
    ///
    /// `value` must be one of the types the section's views register with
    /// `.navigationDestination(for:)` (`SongID`, `SongPagerRequest`, `Songbook`, `Setlist`).
    public func open<Value: Hashable>(_ value: Value, in section: RootSection) {
        go(to: section)
        var path = paths[section] ?? NavigationPath()
        path.append(value)
        paths[section] = path
    }

    /// The same, for values that can be written down. This overload is what keeps the path SAVEABLE:
    /// `NavigationPath.append` only stores a value in a form that can be encoded when it is called with a
    /// type known to be `Codable` at the call site, so a generic `Hashable` call would make the whole saved
    /// path unwritable (`NavigationPath.codable` answers `nil`).
    public func open<Value: Hashable & Codable>(_ value: Value, in section: RootSection) {
        go(to: section)
        var path = paths[section] ?? NavigationPath()
        path.append(value)
        paths[section] = path
    }

    /// True when the section being shown has a pushed screen to go back from (#2404, D-121). The Mac "Go > Back"
    /// menu item (Command-[) is switched off when this is false.
    public var canGoBack: Bool { depth(of: selectedSection) > 0 }

    /// Takes the top pushed screen off the section being shown: the same step as the system Back button.
    /// Does nothing when nothing is pushed.
    public func goBack() {
        guard var path = paths[selectedSection], !path.isEmpty else { return }
        path.removeLast()
        paths[selectedSection] = path
    }

    /// Takes every pushed screen off `section`, back to its list, and forgets what was picked there.
    public func popToRoot(_ section: RootSection) {
        paths[section] = nil
        selection[section] = nil
        compactColumn[section] = .sidebar
        spreadSections.remove(section)
    }

    /// Shows `route` on the song side of `section` (#2283, D-023). The ONE way a tap on a Home card or a
    /// songbook tile, a deep link, an App Intent and Spotlight all open something, so "linked" and
    /// "tapped" can never behave differently. Replaces whatever was there, including screens pushed on
    /// top of it, and makes a folded (closed) phone show the song side.
    public func show(_ route: SectionRoute, in section: RootSection) {
        go(to: section)
        paths[section] = nil
        selection[section] = route
        compactColumn[section] = .detail
        spreadSections.remove(section)
    }

    /// Opens one song the way a tap does (#2580). Call it from the action's own button or task: a move
    /// to the song side made inside `.onChange` (part of a view update) can be missed on iPhone (paths
    /// with no action of their own go through `pendingDeepLink`, which `RootContainerView.openInPlace` delays). On
    /// iPhone and iPad the song opens in the current list section (Search if it is not one) and any
    /// app-wide sheet over it is closed; Mac and Vision keep the song sheet.
    public func openSong(_ songId: SongID) {
        #if os(iOS)
        songOpenings += 1
        isPresentingKeyboardShortcutsHelp = false
        isPresentingNumberEntry = false
        show(.song(songId), in: selectedSection.hasListAndSongSplit ? selectedSection : .search)
        #else
        pendingDeepLink = .song(songId)
        #endif
    }

    /// Forgets what was picked in `section` (the reader tapped Back while the phone was closed). The
    /// section shows its list, and an opened phone shows "Select a Song".
    public func clearSelection(_ section: RootSection) {
        selection[section] = nil
        paths[section] = nil
        compactColumn[section] = .sidebar
        spreadSections.remove(section)
    }

    /// A binding for the list's own selection (`List(selection:)`): reading gives what is picked, a pick
    /// from the list replaces it and empties the screens pushed on top of the old one.
    public func selectionBinding(for section: RootSection) -> Binding<SectionRoute?> {
        Binding(
            get: { self.selection[section] },
            set: { newValue in
                guard newValue != self.selection[section] else { return }
                self.selection[section] = newValue
                self.paths[section] = nil
                if newValue == nil { self.spreadSections.remove(section) }
            }
        )
    }

    /// A binding for the split view's `preferredCompactColumn`. When the system moves it back to the list
    /// (the reader tapped Back on the song side of a closed phone) what was picked is forgotten, matching
    /// what the reader last did.
    public func compactColumnBinding(for section: RootSection, isCollapsed: Bool = true) -> Binding<NavigationSplitViewColumn> {
        Binding(
            get: { self.compactColumn[section] ?? .sidebar },
            set: { newValue in
                let old = self.compactColumn[section] ?? .sidebar
                // Only a COLLAPSED split view (a closed phone, one column on screen) means "Back to the list".
                // An open Duo or an iPad shows both columns, and the split view still writes `.sidebar` there
                // when the song side pops, which must not wipe the pick (#2283 review).
                if newValue == .sidebar, old == .detail {
                    // S2 (#2403, D-125): while a page is still pushed on the song side (a song opened from a book, on its
                    // way back), the split view reports `.sidebar` during the Back animation. That is the page leaving,
                    // not the reader leaving the book, so the pick is kept; the next Back, from the book, clears it.
                    if isCollapsed, self.depth(of: section) > 0 { return }
                    if isCollapsed { self.clearSelection(section) } else { self.compactColumn[section] = .sidebar }
                } else {
                    self.compactColumn[section] = newValue
                }
            }
        )
    }

    /// Whether a song (or any screen) is showing on the song side of `section`.
    public func hasSongShowing(in section: RootSection) -> Bool {
        selection[section] != nil || depth(of: section) > 0
    }

    /// Whether the reading spread is on for `section` AND there is something to read. A list is never
    /// hidden while the song side shows only the "Select a Song" placeholder.
    public func isSpread(in section: RootSection) -> Bool {
        spreadSections.contains(section) && hasSongShowing(in: section)
    }

    /// Switches the reading spread on or off for one section.
    public func setSpread(_ on: Bool, in section: RootSection) {
        if on { spreadSections.insert(section) } else { spreadSections.remove(section) }
    }

    /// A short readout of the saved place, for the Debug-only UI-test hook, for example
    /// `search=song:HYM-0003+0;home=-`.
    public var placeDescription: String {
        RootSection.allCases.filter(\.hasListAndSongSplit).map { section in
            "\(section.rawValue)=\(selection[section]?.debugDescription ?? "-")+\(depth(of: section))"
        }.joined(separator: ";")
    }
}

/// Which section's song side a song screen is inside (#2283). `nil` everywhere else (a sheet, the Mac
/// and Vision split, a pushed deep link): the reading-spread button is only offered where the list column
/// it would hide really sits beside the song.
private struct SongSideSectionKey: EnvironmentKey {
    static let defaultValue: RootSection? = nil
}

extension EnvironmentValues {
    var songSideSection: RootSection? {
        get { self[SongSideSectionKey.self] }
        set { self[SongSideSectionKey.self] = newValue }
    }
}

extension RootSection {
    /// The sections that are a LIST you choose from, so on iPhone and iPad they show the list on one
    /// side and the song on the other. Live and Settings are menus of controls, not lists of songs.
    var hasListAndSongSplit: Bool {
        switch self {
        case .home, .search, .number, .songbooks, .library, .shuffle: true
        case .live, .settings: false
        }
    }
}
