// AppRootViewModel+HistoryControls.swift
// IHFeatures
//
// ELI5: Removing one song from "recently viewed", or clearing the whole list. The server forgets the person's name on
// those views (the views stay as anonymous counts), and this device forgets its own copy too.
//
// DETAILED: #2300 phase A7 (the web's W14). Both calls go to the account first; this device's own list is changed only
// after the account has taken the change, so the two never disagree about what was removed. While the person is offline
// nothing is changed and nothing is queued: the screen says so and the person tries again (there is no second queue, A6).
// The "Pause history" switch is `HistoryPauseRow` (A6) and is reused as it is. Words come from `HistoryControlsMessages`
// by status plus reason word (rule #35).
import Foundation
import IHAPI
import IHModels

extension AppRootViewModel {
    /// The person's viewing history from the account, newest first. Throws so the screen can say why it is empty.
    func loadViewingHistory() async throws -> [ViewedSong] {
        try await apiClient.songHistory()
    }

    /// Takes one song off the person's history on every device. Returns nil when it worked, otherwise the sentence to show.
    func removeFromHistory(_ songId: SongID, onRejected: (@MainActor () -> Void)? = nil) async -> String? {
        let session = syncMonitor.sessionNumber
        do {
            _ = try await apiClient.songHistoryRemove(songId: songId)
            guard session == syncMonitor.sessionNumber else { return nil }
            recentlyViewedStore.remove(songId: songId)
            recentlyViewedSongs = recentlyViewedStore.load()
            await noteSyncSuccess()
            return nil
        } catch {
            if session == syncMonitor.sessionNumber { await noteSyncFailure(error) }
            let refusal = AccountRefusal(error)
            if refusal.status == 401 { onRejected?() }
            return HistoryControlsMessages.removeFailure(refusal)
        }
    }

    /// Clears the person's whole history on every device. Returns nil when it worked, otherwise the sentence to show.
    func clearViewingHistory(onRejected: (@MainActor () -> Void)? = nil) async -> String? {
        let session = syncMonitor.sessionNumber
        do {
            _ = try await apiClient.songHistoryClear()
            guard session == syncMonitor.sessionNumber else { return nil }
            recentlyViewedStore.clear()
            recentlyViewedSongs = recentlyViewedStore.load()
            await noteSyncSuccess()
            return nil
        } catch {
            if session == syncMonitor.sessionNumber { await noteSyncFailure(error) }
            let refusal = AccountRefusal(error)
            if refusal.status == 401 { onRejected?() }
            return HistoryControlsMessages.clearFailure(refusal)
        }
    }
}

enum HistoryControlsMessages {
    static let clearTitle = "Clear viewing history?"
    static let clearMessage = "Every song comes off your recently viewed list on all your devices. Songs still count your visit in their totals, but not your name. This cannot be undone."

    static func loadFailure(_ refusal: AccountRefusal) -> String {
        switch refusal.status {
        case nil: return "You're offline, or iHymns could not be reached. Check your connection and try again."
        case 401?: return "You are no longer signed in on this device. Sign in again to see your history."
        default: return "Your viewing history could not be loaded. Please try again."
        }
    }

    static func removeFailure(_ refusal: AccountRefusal) -> String {
        switch (refusal.status, refusal.reason) {
        case (nil, _):
            return "You're offline, or iHymns could not be reached. The song was not removed."
        case (409, _) where refusal.isSavingPaused:
            return AccountProfileMessages.pausedHere
        case (400, _):
            return "That song could not be removed from your history."
        case (401, _):
            return "You are no longer signed in on this device. Sign in again, then try again."
        case (503, .historyUnavailable?):
            return "Viewing history cannot be changed on this site right now. Please try again later."
        default:
            return "The song could not be removed just now. Please try again."
        }
    }

    static func clearFailure(_ refusal: AccountRefusal) -> String {
        switch (refusal.status, refusal.reason) {
        case (nil, _):
            return "You're offline, or iHymns could not be reached. Your history was not cleared."
        case (409, _) where refusal.isSavingPaused:
            return AccountProfileMessages.pausedHere
        case (401, _):
            return "You are no longer signed in on this device. Sign in again, then try again."
        case (503, .historyUnavailable?):
            return "Viewing history cannot be changed on this site right now. Please try again later."
        default:
            return "Your history could not be cleared just now. Please try again."
        }
    }
}
