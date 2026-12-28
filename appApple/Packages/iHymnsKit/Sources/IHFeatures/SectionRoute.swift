// SectionRoute.swift
// IHFeatures
//
// ELI5: "What is this section's song side showing?" as one small, typed, saveable value. Tapping a song
// in a list, a card on Home or a songbook tile all become one of these, so the app (not the system) owns
// what you chose, and can keep it when an iPhone Duo opens or closes and when the app is reopened.
//
// DETAILED (#2283, plan docs/plans/duo-keep-place-taps-2283.md design A, decision D-023): Apple's
// documented pattern for a list-and-detail split view is "the selection in the list column decides the
// detail column's starting screen" (the WWDC22 "Bringing robust navigation structure" sample). Screens
// pushed ON TOP of that starting screen stay in the section's `NavigationPath` (`AppNavigationState.paths`).
// A set list is stored by its id, not the whole value: it may have been renamed or deleted since.
// https://developer.apple.com/documentation/swiftui/navigationsplitview
import IHModels

public enum SectionRoute: Hashable, Codable, Sendable {
    /// One song, opened from a list row, a Home card, a link, an App Intent or Spotlight.
    case song(SongID)
    /// A song inside a songbook or set list, swipeable to the next and previous one.
    case pager(SongPagerRequest)
    /// A songbook's own song list.
    case songbook(Songbook)
    /// A set list, by id.
    case setlist(String)
    /// Home's "Your Activity" card.
    case activity
    /// Home's "Browse Songbooks" card.
    case songbooksBrowser

    /// Whether this route shows something personal to the signed-in person (cleared at sign-out).
    public var isPersonal: Bool {
        if case .setlist = self { return true }
        return false
    }

    /// A short plain description for the debug readout and the tests, for example `song:HYM-0003`.
    public var debugDescription: String {
        switch self {
        case .song(let id): "song:\(id.rawValue)"
        case .pager(let request): "pager:\(request.songId.rawValue)"
        case .songbook(let book): "songbook:\(book.id)"
        case .setlist(let id): "setlist:\(id)"
        case .activity: "activity"
        case .songbooksBrowser: "songbooks"
        }
    }
}
