// RemoteAppearanceRules.swift
// IHFeatures
//
// ELI5: The little sums behind the phone remote's "smaller text" and "larger
// text" buttons, and the rule for the song name shown on the phone.
//
// DETAILED: Apple TV programme T0 (#2332). Before this, the buttons sent the
// fixed numbers 0.9 and 1.1, so the second press asked for the size the TV was
// already at and nothing happened. Now the phone works out an ABSOLUTE next
// size from what the TV reports (`IHRPState.textScale`); an older TV reports
// nothing, so the phone uses the size it last sent. The song name is never
// sent over the link: the phone finds it in its own song list, and says
// "Song not available" when this account may not see the song.
import Foundation
import IHLive
import IHModels

enum RemoteAppearanceRules {
    static let minimumTextScale = 0.5
    static let maximumTextScale = 3.0
    static let step = 0.1

    /// The absolute size to ask for. `reported` (from the TV) wins over
    /// `lastSent` (what this phone sent last); both missing means 1.0.
    static func nextTextScale(reported: Double?, lastSent: Double?, larger: Bool) -> Double {
        let current = reported ?? lastSent ?? 1.0
        let moved = current + (larger ? step : -step)
        let clamped = min(max(moved, minimumTextScale), maximumTextScale)
        return (clamped * 100).rounded() / 100
    }

    static let unavailableTitle = "Song not available"

    /// The name to show on the phone for the song the TV reports.
    /// `nil` song id: nothing selected. A catalogue that has not loaded yet
    /// returns `nil` (caller shows the id-free placeholder), never a guess.
    static func displayTitle(for songId: SongID?, in songs: [SongSummary]?) -> String? {
        guard let songId else { return nil }
        guard let songs else { return nil }
        return songs.first(where: { $0.songId == songId })?.title ?? unavailableTitle
    }
}
