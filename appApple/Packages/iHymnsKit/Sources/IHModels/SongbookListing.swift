// SongbookListing.swift
// IHModels
//
// ELI5: The one rule for "which songbooks do we show?": a songbook with no songs in it is not shown.
//
// DETAILED: #2410 (D-122). Every list of songbooks in the apps (the Songbooks tab, the TV shelf, a
// deep link to one book) gets its books from `AppRootViewModel.songbooks()`, which passes them
// through `listed(_:)`. Nothing else may filter a songbook list by hand, so the rule has one home
// (`tests/test-apple-empty-songbooks.js` keeps it so). The count is the one the server sent, and
// the server counts only the songs THIS reader may see: a public-domain-only reader (store builds,
// signed-out people, D-017..D-020, rule #57) gets counts of confirmed public-domain songs only and
// books left with none are dropped by the server, so a book hidden by that scope has a zero (or no)
// count here too. A book is hidden only when its count IS zero: while the list is still loading
// there is no list yet, so nothing flashes away. Web parity: `includes/pages/songbooks.php` and
// `home.php` skip `songCount` of 0.
import Foundation

/// Which songbooks the apps may list.
public enum SongbookListing {
    /// A book whose known count says it has no songs.
    public static func isKnownEmpty(_ book: Songbook) -> Bool { book.songCount <= 0 }

    /// `books` without the empty ones, in the same order.
    public static func listed(_ books: [Songbook]) -> [Songbook] {
        books.filter { !isKnownEmpty($0) }
    }
}
