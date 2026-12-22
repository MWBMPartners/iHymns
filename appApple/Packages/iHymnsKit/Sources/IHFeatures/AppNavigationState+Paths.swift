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
        selectedSection = section
        var path = paths[section] ?? NavigationPath()
        path.append(value)
        paths[section] = path
    }

    /// Takes every pushed screen off `section`, back to its list.
    public func popToRoot(_ section: RootSection) {
        paths[section] = nil
        spreadSections.remove(section)
    }

    /// Whether a song (or any screen) is showing on the song side of `section`.
    public func hasSongShowing(in section: RootSection) -> Bool {
        depth(of: section) > 0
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
        case .home, .songbooks, .search, .favorites, .setlists: true
        case .live, .settings: false
        }
    }
}
