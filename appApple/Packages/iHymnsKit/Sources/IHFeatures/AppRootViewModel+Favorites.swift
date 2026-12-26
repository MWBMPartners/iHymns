// AppRootViewModel+Favorites.swift
// IHFeatures
//
// ELI5: Everything about "which songs have I favourited, and how do I add or remove one", reached through
// `AppRootViewModel` like every other engine operation.
//
// DETAILED: #2300 step S6. `favorites` is shown by `show(_:)` (`AppRootViewModel+SavedItems.swift`) and nothing else
// sets it. A tap on the heart is one edit applied to the stored favourite of the open account: it is on disk before any
// request is made and stays marked until the account confirms it, then `AccountSyncWorker` sends it. Favourites
// need an account: while signed out, or while the account number is not known yet, a tap does nothing (the heart on
// `SongDetailToolbar` is disabled then anyway). The older names below (`flushPendingFavoriteOps`,
// `refreshFavoritesFromServer`) stay so no screen changes; each one is now "run the worker once".
import Foundation
import IHAPI
import IHModels
import IHPersistence

extension AppRootViewModel {
    /// Whether `songId` is currently favourited, per what is on screen.
    ///
    /// ELI5: "Have I favourited this song?"
    public func isFavorite(_ songId: SongID) -> Bool {
        favorites.contains { $0.songId == songId }
    }

    /// Shows the saved favourites from the device, once per app run. Safe to call from any screen's `.task {}`.
    ///
    /// ELI5: "What have I favourited?" Read from the device.
    public func loadFavoritesIfNeeded() async {
        guard !hasLoadedFavoritesFromCache else { return }
        hasLoadedFavoritesFromCache = true
        await refreshAccountState()
    }

    /// Sends what is waiting and reads the account's lists. A no-op unless an account is open.
    ///
    /// ELI5: "Make the device and the account agree."
    public func refreshFavoritesFromServer() async {
        await syncAccount()
    }

    /// Adds or removes `songId` from favourites. The change is saved on the device first and sent afterwards. A no-op
    /// unless an account is open.
    ///
    /// ELI5: "Tap the heart": add it if it is not favourited yet, remove it if it is.
    public func toggleFavorite(songId: SongID, title: String, songbookAbbreviation: String, number: Int?) async {
        let existingTags = favorites.first { $0.songId == songId }?.tags ?? []
        let now = Date()
        await applyFavoriteEdit(songId: songId) { current in
            guard current == nil else { return .remove }
            return .save(FavoriteSong(
                songId: songId, title: title, songbookAbbreviation: songbookAbbreviation, number: number, tags: existingTags, addedAt: now
            ))
        }
    }

    /// Sends every marked favourite. Kept under its old name for callers; it is one run of the worker.
    public func flushPendingFavoriteOps() async {
        await syncAccount()
    }
}
