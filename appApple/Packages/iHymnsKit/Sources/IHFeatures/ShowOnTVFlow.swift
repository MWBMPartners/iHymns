// ShowOnTVFlow.swift
// IHFeatures
//
// ELI5: The rulebook for "show this song on the TV". It reads what the TV is showing BEFORE it
// sends anything, sends the song once, and if the TV's reply goes missing it asks the TV what it is
// showing instead of sending again. It also stops to ask before replacing a song somebody else put
// on the screen.
//
// DETAILED: R1 (#2345), plan `docs/plans/apple-tv-programme.md` section R1. No networking and no
// SwiftUI here: the link is a small protocol (`ShowOnTVLinking`) so the rules are tested with a
// fake link. Nothing here carries lyric text or a title; only a song id, as `selectSong` already does.
//
// The rules:
//  1. Read first. `waitForControlling` returns the TV's own state (after a reconnect that is the
//     fresh state the TV sends on attach). Nothing is sent before it arrives.
//  2. Already showing it: send nothing.
//  3. The TV shows a DIFFERENT song that this phone did not put there (another phone, or the TV's
//     own Home): ask before replacing it. A song this phone sent is replaced without asking.
//  4. Send `selectSong` exactly once. Wait for the TV's state to name the song, or for it to say
//     it may not show it.
//  5. No answer: NEVER send again. Wait for the link to come back (a reconnect delivers a fresh
//     state) and read that. Still not showing it: report "not confirmed" and let the person choose.
import Foundation
import IHLive
import IHModels

/// What the flow needs from the phone-to-TV link. `RemoteLinkController` is the real one.
@MainActor
protocol ShowOnTVLinking: AnyObject {
    /// How many times the TV has said it may not show a song (`RemoteControlCoordinator.contentRefusalCount`).
    var refusalCount: Int { get }
    /// Waits until the link is controlling and returns the TV's latest state; `nil` on time-out.
    func waitForControlling(timeout: TimeInterval) async -> IHRPState?
    /// Waits for a state satisfying `matches`, or a new refusal; returns the matching state, else `nil` on time-out.
    func waitForState(timeout: TimeInterval, matches: @escaping @Sendable (IHRPState) -> Bool) async -> IHRPState?
    func send(_ message: IHRPMessage) async
}

enum ShowOnTVFlow {
    enum Outcome: Equatable {
        /// The TV now shows the song.
        case shown
        /// The TV was already showing it; nothing was sent.
        case alreadyShowing
        /// The TV shows another song this phone did not choose. Nothing was sent.
        case needsReplaceConfirmation(currentSongId: SongID)
        /// The TV said it may not show this song (it is not signed in for it).
        case notAvailable
        /// The link never came up.
        case unreachable
        /// The song was sent once, the TV did not confirm, and a fresh read still did not show it.
        case notConfirmed
    }

    struct Timing: Sendable {
        var connect: TimeInterval = 12
        var confirm: TimeInterval = 4
        var reread: TimeInterval = 12
        static let standard = Timing()
    }

    /// - Parameters:
    ///   - lastSentByThisPhone: the song this phone last put on this TV, if any.
    ///   - confirmedReplace: the person already said "yes, replace it".
    @MainActor
    static func run(
        songId: SongID, link: any ShowOnTVLinking, lastSentByThisPhone: SongID?,
        confirmedReplace: Bool, timing: Timing = .standard
    ) async -> Outcome {
        // 1. Read first.
        guard let before = await link.waitForControlling(timeout: timing.connect) else { return .unreachable }
        // 2. Already there.
        if before.songId == songId { return .alreadyShowing }
        // 3. Somebody else's song.
        if let current = before.songId, current != lastSentByThisPhone, !confirmedReplace {
            return .needsReplaceConfirmation(currentSongId: current)
        }
        // 4. Send once.
        let refusalsBefore = link.refusalCount
        await link.send(.selectSong(songId: songId, componentIndex: nil, lineIndex: nil))
        let confirmed = await link.waitForState(timeout: timing.confirm) { $0.songId == songId }
        if link.refusalCount > refusalsBefore { return .notAvailable }
        if confirmed != nil { return .shown }
        // 5. No answer: never send again. Read what the TV shows after the link settles.
        if let reread = await link.waitForControlling(timeout: timing.reread) {
            if link.refusalCount > refusalsBefore { return .notAvailable }
            return reread.songId == songId ? .shown : .notConfirmed
        }
        return .notConfirmed
    }
}
