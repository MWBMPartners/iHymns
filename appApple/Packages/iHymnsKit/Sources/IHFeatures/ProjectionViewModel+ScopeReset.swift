// ProjectionViewModel+ScopeReset.swift
// IHFeatures
//
// ELI5: When someone signs in or out on the TV (or what the reader may see changes), whatever the
// projection holds - the song on screen, the songs got ready, the frozen picture - is emptied, so a
// song only the previous reader could see never lingers. After a SIGN-IN, a song that was refused
// ("Sign in on this TV to show this song.") is asked for again through the very same fetch, so if the
// account may see it, it now appears; if not, it stays refused (public-domain rule #57 untouched).
//
// DETAILED (S1b, #2333): `AppRootViewModel+ContentScope` posts `.ihContentScopeDidReset` with a
// `ContentScopeReset.Reason` raw value. The retry uses `selectSong`, i.e. the injected
// `fetchSongDetail` (production: `AppRootViewModel.songDetail(id:)`, the gated path) - nothing here
// reads or decides song visibility. Never carries lyric text anywhere, never sees WHO is driving (D-11).
import Foundation

extension Notification.Name {
    /// Posted by the "Sign in" button on the projection screen's refusal notice. The root view of the
    /// TV observes it and shows Settings > Account (the projection code cannot change tabs itself).
    public static let ihTVSignInRequested = Notification.Name("app.ihymns.tvSignInRequested")
}

/// Removes its observer when released, so a view model that goes away stops listening.
final class ScopeResetObservation: @unchecked Sendable {
    private let center: NotificationCenter
    private let token: NSObjectProtocol
    init(center: NotificationCenter, token: NSObjectProtocol) { (self.center, self.token) = (center, token) }
    deinit { center.removeObserver(token) }
}

extension ProjectionViewModel {
    /// Starts listening for `.ihContentScopeDidReset`. Called once from `init`.
    func observeContentScope(on center: NotificationCenter) -> ScopeResetObservation {
        let token = center.addObserver(
            forName: .ihContentScopeDidReset, object: nil, queue: .main
        ) { [weak self] note in
            let reason = note.userInfo?[ContentScopeReset.reasonKey] as? String
            Task { @MainActor [weak self] in await self?.handleScopeReset(reason: reason) }
        }
        return ScopeResetObservation(center: center, token: token)
    }

    /// Empties the screen, the prepared songs, the frozen picture and any remembered refusal.
    public func reset() {
        clearSong()
        blockedSongId = nil
    }

    /// The reaction to `.ihContentScopeDidReset` (`reason` as in `ContentScopeReset.Reason`).
    /// `signedIn` asks again for a song that was refused; the other reasons only empty.
    public func handleScopeReset(reason: String?) async {
        let blocked = blockedSongId
        reset()
        if reason == ContentScopeReset.Reason.signedIn.rawValue, let blocked {
            _ = await selectSong(songId: blocked)
        }
    }
}
