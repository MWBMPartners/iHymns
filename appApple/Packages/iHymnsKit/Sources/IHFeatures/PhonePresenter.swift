// PhonePresenter.swift
// iHymns (IHFeatures)
//
// ELI5: Lets an iPhone or iPad put the words of the song you are reading on a projector, TV or AirPlay
// screen, while the phone stays in your hand as the remote. This type is the little brain behind that:
// it knows whether the screen is switched on, which song is up, and what to say if a song cannot be shown.
//
// DETAILED (#2283 step 13, plan section 6.1, D-017/D-018): the screen's picture is the SAME
// `ProjectionCanvasView` the Apple TV app draws, fed by the SAME `ProjectionViewModel`. The ONE rule that
// matters here is what may be shown: the song text is fetched through `AppRootViewModel.songDetail(id:)`,
// i.e. the normal API client, which sends the build's content scope (store builds ask for public-domain
// songs only) and the reader's sign-in. The server answers "not available" for a song this reader may not
// see, and `ProjectionViewModel` maps that to `.unavailable`. So the outside screen can never show a song
// the phone itself would hide. Nothing is fetched from anywhere else, and nothing is kept on disk.
// When what the reader may see changes (a different content scope arrives, or they sign out) the screen is
// emptied at once (`clear()`), so nothing shown under the old rule stays up.
// The phone screen controls (`PhonePresentControlsView`) drive `projection`; the system draws the screen
// through `PhonePresentAccessory` (iOS 27.0+, `ExternalNonInteractiveAccessory`). Nothing here is tied to
// iOS, so the logic is unit-tested on every platform.
import Foundation
import IHModels
import Observation

@MainActor
@Observable
public final class PhonePresenter {

    /// The words-on-screen model the outside display draws. Public so the accessory and controls can read it.
    public let projection: ProjectionViewModel

    /// True while the reader has chosen to show songs on a connected screen. The system shows the accessory
    /// only while this is on (and a screen is connected).
    public var isOn = false

    /// Whether the system says a screen is connected. `nil` until the system has said anything.
    public private(set) var isScreenAvailable: Bool?

    /// The song the reader last asked to show (even if it could not be shown), for the controls' title.
    public private(set) var requestedSongId: SongID?

    /// Why the last "show this song" did not work, in plain words; `nil` when it did.
    public private(set) var problem: String?

    /// Counts "show" and "clear" requests, so an answer that arrives after a newer request is ignored.
    @ObservationIgnored private var generation: UInt64 = 0

    public init(
        notificationCenter: NotificationCenter = .default,
        fetchSongDetail: @escaping @Sendable (SongID) async throws -> SongDetail
    ) {
        projection = ProjectionViewModel(notificationCenter: notificationCenter, fetchSongDetail: fetchSongDetail)
    }

    /// True when this system can draw on a second screen at all (iOS 27.0 or later on iPhone/iPad).
    public static var isSupportedHere: Bool {
        #if os(iOS)
        ProcessInfo.processInfo.isOperatingSystemAtLeast(OperatingSystemVersion(majorVersion: 27, minorVersion: 0, patchVersion: 0))
        #else
        false
        #endif
    }

    /// Turns the screen on and shows `songId`. A song this reader may not see leaves the screen EMPTY
    /// (never the previous song under a new title) and sets `problem`.
    @discardableResult
    public func show(songId: SongID) async -> ProjectionViewModel.SongResult {
        isOn = true
        requestedSongId = songId
        problem = nil
        generation += 1
        let mine = generation
        let result = await projection.selectSong(songId: songId)
        // A newer show/clear happened while we waited: that request owns the screen now, so touch nothing.
        guard mine == generation else { return result }
        switch result {
        case .shown:
            break
        case .unavailable, .failed:
            projection.clearSong()
            problem = Self.message(for: result)
        }
        return result
    }

    /// Turns the screen off and empties it.
    public func stop() {
        isOn = false
        clear()
    }

    /// Empties the screen without switching it off (the reader's rights changed).
    public func clear() {
        generation += 1
        projection.clearSong()
        requestedSongId = nil
        problem = nil
    }

    /// The system tells us a screen appeared or went away.
    public func setScreenAvailable(_ available: Bool) {
        isScreenAvailable = available
    }

    /// Plain-words text for a song that could not be shown.
    nonisolated static func message(for result: ProjectionViewModel.SongResult) -> String? {
        switch result {
        case .shown: nil
        case .unavailable: "This song cannot be shown on a screen with your current access."
        case .failed(let text): text
        }
    }
}
