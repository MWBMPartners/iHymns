// RemoteSetlistDriver.swift
// IHFeatures
//
// ELI5: "Play this set list on the TV." The phone remembers which place in the list it is at, sends
// the TV one song at a time, and warms up the next song in the background. "Next song" and
// "Previous song" move along the list. If the TV may not show a song, the phone ASKS before
// skipping it.
//
// DETAILED: R2 (#2346). Rule #51: the place in the list is a SLOT NUMBER (a position), never a song
// id looked up in the list, so a song that is in the list twice is two separate places and editing the
// list while it plays cannot move the phone to the wrong song. The driver keeps its own copy of the
// order taken when play starts; it does not follow later edits (stated in the view). Titles are never
// kept here: the view finds a title in the phone's catalogue (rule #57), "Song not available" when the
// account may not see the song. Nothing but a song id travels to the TV, through the existing
// `selectSong` / `prepare` messages. The sending is behind `SetlistShowing` so the rules are tested
// with a fake; `RemoteLinkController` is the real one, so the "read first, send once, never send again
// on a lost reply" rules of Show on TV (R1) apply to every step.
import IHModels
import Observation

/// What happened when one song was sent.
enum SetlistShowOutcome: Equatable {
    case shown
    /// The TV shows a song somebody else chose; the person must say yes first.
    case confirmReplace
    /// The TV may not show this song.
    case notAvailable
    case unreachable
    case notConfirmed
    case busy
}

@MainActor
protocol SetlistShowing: AnyObject {
    func show(_ songId: SongID, confirmedReplace: Bool) async -> SetlistShowOutcome
    func prepare(_ songId: SongID)
}

@MainActor
@Observable
final class RemoteSetlistDriver {
    enum Question: Equatable {
        /// Replace what the TV is showing now? (`slot` is the place waiting to be sent.)
        case replace(slot: Int)
        /// The TV may not show this place's song. Skip it?
        case skip(slot: Int)
        /// The TV could not be reached or did not confirm.
        case problem(slot: Int)
    }

    private(set) var name = ""
    /// The song ids in play order, one per place. Places are positions: the same song twice is two places.
    private(set) var slots: [SongID] = []
    /// The place the TV is on now (`nil` until the first song is shown).
    private(set) var current: Int?
    var question: Question?
    private(set) var isBusy = false

    @ObservationIgnored private let link: any SetlistShowing
    /// Which way the person was moving, so "skip" carries on the same way.
    @ObservationIgnored private var direction = 1

    init(link: any SetlistShowing) { self.link = link }

    var isActive: Bool { !slots.isEmpty }
    var hasNext: Bool { next(after: current ?? -1) != nil }
    var hasPrevious: Bool { current.map { $0 > 0 } ?? false }
    /// The place after the current one (what "Next song" would send).
    var nextSlot: Int? { current.flatMap { next(after: $0) } }
    var previousSlot: Int? { current.flatMap { $0 > 0 ? $0 - 1 : nil } }

    private func next(after slot: Int) -> Int? { slot + 1 < slots.count ? slot + 1 : nil }

    /// Takes a copy of the order and shows the first song.
    func start(name: String, songs: [SongID]) async {
        guard !songs.isEmpty else { return }
        self.name = name
        slots = songs
        current = nil
        question = nil
        direction = 1
        await go(to: 0)
    }

    func nextSong() async {
        guard !isBusy, let target = nextSlot ?? (current == nil ? 0 : nil) else { return }
        direction = 1
        await go(to: target)
    }

    func previousSong() async {
        guard !isBusy, let target = previousSlot else { return }
        direction = -1
        await go(to: target)
    }

    /// The person said "yes, replace what the TV shows".
    func confirmReplace() async {
        guard case .replace(let slot) = question else { return }
        question = nil
        await go(to: slot, confirmedReplace: true)
    }

    /// The person said "skip it" after the TV said it may not show a song.
    func skipUnavailable() async {
        guard case .skip(let slot) = question else { return }
        question = nil
        let target = slot + direction
        guard slots.indices.contains(target) else { return }
        await go(to: target)
    }

    func dismissQuestion() { question = nil }

    func stop() {
        slots = []
        current = nil
        question = nil
        name = ""
    }

    /// `confirmedReplace` is true only for the one send that follows the person's "yes"; every other
    /// step still asks if somebody else changed the TV (a song this phone sent is replaced without asking).
    private func go(to slot: Int, confirmedReplace: Bool = false) async {
        guard slots.indices.contains(slot) else { return }
        isBusy = true
        defer { isBusy = false }
        let outcome = await link.show(slots[slot], confirmedReplace: confirmedReplace)
        switch outcome {
        case .shown:
            current = slot
            // Warm up the next song while this one is on the TV. One song at a time, by place.
            if let upcoming = next(after: slot) { link.prepare(slots[upcoming]) }
        case .confirmReplace: question = .replace(slot: slot)
        case .notAvailable: question = .skip(slot: slot)
        case .unreachable, .notConfirmed, .busy: question = .problem(slot: slot)
        }
    }
}

// MARK: - The real link

extension RemoteLinkController: SetlistShowing {
    func show(_ songId: SongID, confirmedReplace: Bool) async -> SetlistShowOutcome {
        let result = await showOnTV(songId, interactive: false, confirmedReplace: confirmedReplace)
        switch result {
        case .shown: return .shown
        case .busy: return .busy
        case .needs(let prompt):
            switch prompt {
            case .confirmReplace: return .confirmReplace
            case .notAvailable: return .notAvailable
            case .notConfirmed: return .notConfirmed
            case .unreachable, .noTV, .chooseTV: return .unreachable
            }
        }
    }

    func prepare(_ songId: SongID) { prepareOnTV(songId) }
}
