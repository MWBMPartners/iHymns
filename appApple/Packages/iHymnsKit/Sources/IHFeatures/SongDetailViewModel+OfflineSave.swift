// SongDetailViewModel+OfflineSave.swift
// IHFeatures
//
// ELI5: The "Save for Offline" button of one song: saving, removing, and saying why when it cannot save.
import Foundation
import IHAPI
import IHModels

extension SongDetailViewModel {
    /// Saves or removes THIS song's offline copy — `SongDetailToolbar`'s
    /// save/saved button wires this the same way `onToggleFavorite` wires
    /// `toggleFavorite()`.
    ///
    /// ELI5: "Tap the download button for the song I'm currently reading."
    ///
    /// DETAILED: A no-op while the primary load hasn't produced a `SongDetail`
    /// yet (`loadState` isn't `.loaded`). Deliberately has NO `isSignedIn` gate:
    /// saving a song offline needs no account at all. Removing always works.
    /// Saving is refused while a service is followed by somebody who may not see
    /// every song (#2607, D-264), and the song only shows as saved once the save
    /// has succeeded.
    public func toggleOfflineSave() async {
        guard case .loaded(var detail) = loadState else { return }
        if isSavedOffline {
            try? await rootViewModel.removeSavedSong(detail.songId)
            // #1440 — cached media has no reason to survive a song the user
            // explicitly un-saved; leaving it behind would be an orphaned
            // file with no `saved_song` row to associate it with.
            try? await rootViewModel.removeAllCachedMedia(forSong: detail.songId)
            isSavedOffline = false
            return
        }
        let session = rootViewModel.syncMonitor.sessionNumber
        do {
            if await !rootViewModel.mayKeepSongs(fromRoom: loadedFromRoom) {
                // The room's copy is never kept. Once the room is left, ask again as the person.
                guard loadedFromRoom, await rootViewModel.mayKeepSongs() else { throw NotSavedInService() }
                let answer = try await rootViewModel.songDetailAnswer(id: detail.songId)
                guard session == rootViewModel.syncMonitor.sessionNumber else { return }
                detail = answer.song
                loadState = .loaded(detail)
                loadedFromRoom = answer.fromRoom
                isServingCachedCopy = false
            }
            try await rootViewModel.saveSongForOffline(detail, fromRoom: loadedFromRoom)
        } catch APIError.server(status: 404, _) {
            // The only request here is asking again as the person, after a service (#2607).
            saveProblem = AppRootViewModel.songNotOnAccountMessage
            return
        } catch let error as APIError {
            saveProblem = error.userFacingMessage
            return
        } catch let error as NotSavedInService {
            saveProblem = error.errorDescription
            return
        } catch {
            saveProblem = "Couldn't save this song. Please try again."
            return
        }
        isSavedOffline = true
        // #189 — only the SAVE path; "offline_save" measures the save
        // action, not "offline storage state changed" in general.
        IHAnalyticsService().offlineSaveToggled(songId: detail.songId.rawValue)
        // #1440 — best-effort, AFTER the song text itself is already safely
        // saved: a media download failure never undoes the save above. The
        // loop is shared with Save All (`AppRootViewModel+MediaCache.swift`).
        if await !rootViewModel.cacheAllMedia(for: detail, fetcher: mediaFetcher) {
            saveProblem = AppRootViewModel.filesNotSavedInServiceMessage
        }
    }
}
