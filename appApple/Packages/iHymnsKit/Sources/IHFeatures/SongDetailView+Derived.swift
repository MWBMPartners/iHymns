// SongDetailView+Derived.swift
// IHFeatures
//
// ELI5: Small facts the song screen works out from the loaded song (does it have chords, what link
// and title does Share use, what does "Add to Set List" add). Moved here, unchanged, so the song
// screen file stays under the size budget.
import IHAppSupport
import IHModels
import SwiftUI

extension SongDetailView {
    /// Whether ANY component in the loaded song carries at least one chord
    /// — the check `SongDetailToolbarContent` uses to decide whether the
    /// chords-toggle button even appears (no dead toggle on the songs that,
    /// per this task's dev-API survey, have no chords at all today).
    var hasChords: Bool {
        guard case .loaded(let detail) = viewModel.loadState else { return false }
        return detail.components.contains { ($0.chords ?? []).contains { $0 != nil } }
    }

    /// The canonical web URL for this song, e.g.
    /// `https://ihymns.app/song/MP-0031` — what `ShareLink` shares, per this
    /// task's explicit instruction (never a custom scheme — strategy §1.7:
    /// "every share surface must emit the canonical web URL"). `nil` while
    /// still loading/errored, which hides the Share button entirely rather
    /// than sharing a broken/placeholder link.
    ///
    /// #186 — now built via `IHAppSupport.CanonicalURL.song(_:)` (the ONE
    /// shared URL-builder) rather than an inline `URL(string:)` — see this
    /// file's header.
    var shareURL: URL? {
        guard case .loaded(let detail) = viewModel.loadState else { return nil }
        return CanonicalURL.song(detail.songId)
    }

    /// "Title — Songbook #Number" for the `ShareLink`'s `SharePreview` —
    /// `nil` while still loading/errored, mirroring `shareURL`'s own guard
    /// (`SongDetailToolbarContent` only builds a `SharePreview` when both
    /// are non-`nil`).
    var shareTitle: String? {
        guard case .loaded(let detail) = viewModel.loadState else { return nil }
        var title = "\(detail.title) — \(detail.songbookName.isEmpty ? detail.songbookAbbreviation : detail.songbookName)"
        if let number = detail.number {
            title += " #\(number)"
        }
        return title
    }

    /// This song as a `SetlistSongEntry`, for `AddToSetlistSheet` — `nil`
    /// while still loading/errored, which is also why the toolbar's "Add to
    /// Setlist" sheet content guards on it (this file's `body` above): there
    /// is nothing meaningful to add yet.
    var setlistEntry: SetlistSongEntry? {
        guard case .loaded(let detail) = viewModel.loadState else { return nil }
        return SetlistSongEntry(
            songId: detail.songId,
            title: detail.title,
            songbookAbbreviation: detail.songbookAbbreviation,
            number: detail.number ?? 0
        )
    }
}
