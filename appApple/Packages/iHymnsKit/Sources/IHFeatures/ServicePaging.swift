// ServicePaging.swift
// IHFeatures
//
// ELI5: The rules for paging through a set list during a service: which song
// you are on ("3 of 7"), what comes next, what happens at the ends, and how to
// stay on YOUR song if someone re-orders the list while you sing.
//
// DETAILED (#2305 phase A2, decisions D-037 and D-038; mirrors the web's
// `js/modules/service-run.js`): the place is a SLOT NUMBER, never a song id,
// because a set list may hold the same song twice and finding the place by id
// would always land on the first copy (rule #51). When the order changes, the
// place is found by WHICH COPY of the song it is (second copy stays second copy),
// or, if the number of copies changed, the copy NEAREST the old slot. A song that
// has been removed is never replaced by a guessed neighbour: the old order is
// kept, flagged `isDetached`, so the person can finish the song they are on.
// Pure value type: no view, no storage, no network, so tests run the real code.
import IHLive
import IHModels

public struct ServicePaging: Sendable, Equatable {
    public enum Direction: Sendable { case previous, next }

    /// What a step did.
    public enum StepResult: Sendable, Equatable {
        case moved
        case atStart
        case atEnd
    }

    /// What a changed order did to the person's place.
    public enum OrderChange: Sendable, Equatable {
        case same
        case moved
        case removed
    }

    public private(set) var songIds: [SongID]
    public private(set) var index: Int
    /// True once the song on screen is no longer in the live order (it was removed).
    public private(set) var isDetached = false

    /// - Parameter slot: where the person was last known to be. Trusted only while that slot still
    ///   holds `songId`; otherwise the first copy is used (the only honest fallback with no slot).
    public init?(songIds: [SongID], songId: SongID, slot: Int?) {
        if let slot, songIds.indices.contains(slot), songIds[slot] == songId {
            self.index = slot
        } else if let first = songIds.firstIndex(of: songId) {
            self.index = first
        } else {
            return nil
        }
        self.songIds = songIds
    }

    public var total: Int { songIds.count }
    public var currentSongId: SongID { songIds[index] }
    public var hasPrevious: Bool { index > 0 }
    public var hasNext: Bool { index < songIds.count - 1 }
    public var nextSongId: SongID? { hasNext ? songIds[index + 1] : nil }
    public var previousSongId: SongID? { hasPrevious ? songIds[index - 1] : nil }

    /// Which copy of the current song this slot is (0 = first). Together with the song it names the page,
    /// so the same song twice in a row still counts as two pages (rule #51).
    public var currentCopy: Int { songIds[..<index].filter { $0 == songIds[index] }.count }

    /// A stable name for the page on screen: the song plus which copy it is.
    public var pageKey: String { "\(songIds[index].rawValue)#\(currentCopy)" }

    /// The short note shown after the order changed under the person (D-038 answer 1).
    public func orderChangedNote(title: String?) -> String {
        guard hasNext else { return "Order changed: this is now the last song" }
        if let title, !title.isEmpty { return "Order changed: Next is now \(title)" }
        return "Order changed: Next is now song \(index + 2) of \(total)"
    }

    /// "3 of 7".
    public var positionLabel: String { "\(index + 1) of \(total)" }

    @discardableResult
    public mutating func step(_ direction: Direction) -> StepResult {
        switch direction {
        case .previous:
            guard hasPrevious else { return .atStart }
            index -= 1
        case .next:
            guard hasNext else { return .atEnd }
            index += 1
        }
        return .moved
    }

    /// The "what is next" line. A title that may not be shown (public-domain scope, D-017/D-038)
    /// arrives as `nil` and the line says "Next: song 4 of 7" with no title.
    public func nextLine(title: String?) -> String {
        guard hasNext else { return "Last song" }
        if let title, !title.isEmpty { return "Next: \(title)" }
        return "Next: song \(index + 2) of \(total)"
    }

    /// What the Apple Watch is told: "Song 3 of 7" and the next line. `nextTitle` MUST already have passed
    /// `visibleTitle` (D-017..D-020); this only words it (#2305 A4).
    public func watchRun(nextTitle: String?) -> WatchServiceRun? {
        WatchServiceRun(position: index + 1, total: total, nextLine: nextLine(title: nextTitle))
    }

    /// Re-read the order and keep the person on their song (D-038 question 1).
    @discardableResult
    public mutating func reconcile(to newIds: [SongID]) -> OrderChange {
        guard newIds != songIds else { return .same }
        let current = songIds[index]
        let candidates = newIds.indices.filter { newIds[$0] == current }
        guard !candidates.isEmpty else {
            // Removed: never guess a neighbour. Keep the old order so the song on screen still has a place.
            isDetached = true
            return .removed
        }
        let oldCopies = songIds.filter { $0 == current }.count
        let oldCopy = songIds[..<index].filter { $0 == current }.count
        let pick: Int
        if candidates.count == oldCopies {
            pick = candidates[oldCopy]
        } else {
            pick = candidates.min { abs($0 - index) < abs($1 - index) } ?? candidates[0]
        }
        let moved = pick != index
        songIds = newIds
        index = pick
        isDetached = false
        return moved ? .moved : .same
    }

    /// Whether a title may be shown. In the public-domain scope a title is shown only for a song the
    /// catalogue this device holds contains (it holds public-domain songs only, D-017..D-020);
    /// with the scope off or licensed, every title shows. Any doubt hides the title.
    public static func visibleTitle(
        _ title: String?, songId: SongID, scope: ContentScope?, catalogueIds: Set<SongID>?
    ) -> String? {
        guard scope == .publicDomain else { return title }
        guard let catalogueIds, catalogueIds.contains(songId) else { return nil }
        return title
    }
}
