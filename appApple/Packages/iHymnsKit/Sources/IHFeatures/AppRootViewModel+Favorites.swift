// AppRootViewModel+Favorites.swift
// IHFeatures
//
// ELI5: Everything about "which songs have I favourited, and how do I
// add/remove one" — the #181 favourites half of this task, reached through
// `AppRootViewModel` exactly like every other engine operation.
//
// DETAILED: The core of #181. Design, in order:
//   - `favorites` (declared in the primary file — extensions can't add
//     stored properties) is the OFFLINE-FIRST source of truth every screen
//     reads. It's populated from `IHPersistence.OfflineStore`'s local cache
//     FIRST (`loadFavoritesIfNeeded()`, near-instant, works with zero
//     network), and only ever refined afterwards by a best-effort server
//     sync — never the other way around, so a `SongDetailView`'s heart icon
//     or `FavoritesView`'s list never flashes empty while waiting on the
//     network.
//   - `toggleFavorite(...)` is fully OPTIMISTIC: it mutates `favorites` and
//     the on-disk cache FIRST, synchronously from the caller's perspective,
//     THEN attempts the server call. A network failure at that point
//     doesn't roll anything back — it queues a `PendingFavoriteOp`
//     (`IHPersistence.CachedFavorite.swift`) instead, so the toggle still
//     "worked" from the user's perspective (the heart stays filled/
//     unfilled, survives relaunch) and gets told to the server the next
//     time `flushPendingFavoriteOps()` runs with connectivity.
//   - Every method here requires `sessionState.isSignedIn` before touching
//     the network (the `favorites`/`favorites_sync`/`favorites_remove`
//     endpoints are ALL `security: bearerAuth` — `FavoritesEndpoints.swift`'s
//     header) — `SongDetailToolbar`'s heart button is itself `.disabled`
//     when signed out (this task's "gate auth-only affordances on
//     `SessionController.isSignedIn`" instruction), so in practice
//     `toggleFavorite` should never even be REACHABLE while signed out, but
//     this file's own guards are the defensive backstop regardless of which
//     UI path calls in.
import Foundation
import IHAPI
import IHModels
import IHPersistence

extension AppRootViewModel {
    /// Whether `songId` is currently favourited, per the LOCAL cache
    /// mirror (`favorites`) — the check `SongDetailToolbar`'s heart icon and
    /// `SongDetailViewModel.toggleFavorite()` both use.
    ///
    /// ELI5: "Have I favourited this song?"
    public func isFavorite(_ songId: SongID) -> Bool {
        favorites.contains { $0.songId == songId }
    }

    /// Loads `favorites` from the local offline cache, but only once per
    /// app run — safe to call from ANY screen's `.task {}` on every
    /// re-appearance (mirrors `loadCatalogueIfNeeded()`'s identical guard
    /// shape). Near-instant (a local SQLite read via
    /// `IHPersistence.OfflineStore`), so this is deliberately NOT a
    /// `LoadState`-gated network-style load — there is no meaningful
    /// "loading" moment worth showing a spinner for.
    ///
    /// ELI5: "What have I favourited?" — read from the device.
    public func loadFavoritesIfNeeded() async {
        await loadFavoritesIfNeeded(includingAccountData: false)
    }

    /// Once the sign-in check at launch is finished, a device that holds an account's favourites but is not signed in
    /// shows none of them (they stay saved on the device for that person's next sign-in). `includingAccountData` is
    /// for the sign-out step that sets the device's items aside, which must read them whoever they belong to.
    func loadFavoritesIfNeeded(includingAccountData: Bool) async {
        guard !hasLoadedFavoritesFromCache else { return }
        if !includingAccountData, hasFinishedSessionRestore, syncMonitor.owner.ownerId != nil, !(await isSignedInNow()) {
            favorites = []
            return
        }
        hasLoadedFavoritesFromCache = true
        favorites = (try? await offlineStore.allFavorites()) ?? []
    }

    /// Pulls the server's AUTHORITATIVE favourites list and reconciles the
    /// local cache to match it (`OfflineStore.replaceFavorites(with:)`),
    /// then refreshes the `favorites` mirror from that reconciled cache.
    ///
    /// ELI5: "Ask the server for the real, complete favourites list, and
    /// make my local notebook match it exactly."
    ///
    /// DETAILED: A no-op while signed out (nothing to sync; a request that
    /// needs a sign-in would only end with `APIError.notSignedIn`). Best-effort on
    /// failure: `favorites` is left exactly as the local cache already had
    /// it — a `.offline`/`.maintenance`/`.server` hiccup here must never
    /// blank out favourites the user can see perfectly well offline.
    public func refreshFavoritesFromServer() async {
        let session = syncMonitor.sessionNumber
        guard await isSignedInNow() else { return }
        await resolveUnknownOwner()
        guard !syncMonitor.decisionOpen, !syncMonitor.isAnswering else { return }
        // #2300 A6 — never replace the device's list over the top of a change that has not reached the account yet.
        if let waiting = try? await offlineStore.pendingFavoriteOps(), !waiting.isEmpty { return }
        guard session == syncMonitor.sessionNumber else { return }
        guard let entries = try? await apiClient.favorites() else { return }
        // A change made while the request was out is not replaced; a reply that arrives after the device's data was
        // cleared is not written.
        if let waiting = try? await offlineStore.pendingFavoriteOps(), !waiting.isEmpty { return }
        guard session == syncMonitor.sessionNumber else { return }
        try? await offlineStore.replaceFavorites(with: entries)
        favorites = (try? await offlineStore.allFavorites()) ?? favorites
    }

    /// Adds or removes `songId` from favourites — optimistic, offline-safe
    /// (see this file's header). A no-op while signed out.
    ///
    /// ELI5: "Tap the heart" — add it if it isn't favourited yet, remove it
    /// if it already is; works instantly even offline, and tells the server
    /// as soon as it can.
    ///
    /// - Parameters:
    ///   - songId: The song to toggle.
    ///   - title: Display title — only used when ADDING (a remove only
    ///     needs the id); `SongDetailViewModel.toggleFavorite()` supplies
    ///     these from its already-loaded `SongDetail`.
    ///   - songbookAbbreviation: The owning songbook's abbreviation.
    ///   - number: The song's number, if any.
    public func toggleFavorite(songId: SongID, title: String, songbookAbbreviation: String, number: Int?) async {
        guard await isSignedInNow() else { return }

        if isFavorite(songId) {
            await removeFavoriteOptimistically(songId)
        } else {
            await addFavoriteOptimistically(
                songId: songId,
                title: title,
                songbookAbbreviation: songbookAbbreviation,
                number: number
            )
        }
    }

    /// Drains every queued `PendingFavoriteOp`, replaying each against the
    /// server — called after every `syncAfterSignIn()` and available for a
    /// future manual "retry now" affordance. A no-op while signed out.
    ///
    /// ELI5: "Tell the server about every favourite change I made while
    /// offline."
    ///
    /// DETAILED: Ops that STILL fail (still offline, or a genuine server
    /// rejection) stay queued for the next flush attempt — this method
    /// never drops a queued op just because one attempt to replay it
    /// failed. A row whose `songId`/`kind` somehow doesn't parse (see
    /// `PendingFavoriteOp.kind`'s own doc comment — practically
    /// unreachable, since this package only ever writes valid values) is
    /// skipped rather than crashing; it's inert dead weight, not a
    /// correctness hazard.
    public func flushPendingFavoriteOps() async {
        let session = syncMonitor.sessionNumber
        guard await isSignedInNow() else { return }
        await resolveUnknownOwner()
        guard session == syncMonitor.sessionNumber, !sendsAreHeld else { return }
        // A copy of the change counters is noted BEFORE the queue is read: a song changed after that is left for
        // the next flush, and nothing is sent once a different person is signed in.
        let counters = syncMonitor.favoriteSeq
        guard let ops = try? await offlineStore.pendingFavoriteOps() else { return }

        for pendingOp in ops {
            guard session == syncMonitor.sessionNumber else { return }
            guard let songId = SongID(rawValue: pendingOp.songId), let kind = pendingOp.kind else { continue }
            let seq = counters[songId]
            if syncMonitor.favoriteSeq[songId] != seq { continue }
            do {
                switch kind {
                case .add:
                    let favorite = pendingOp.favoriteToReplay() ?? FavoriteSong(songId: songId)
                    let saved = try await sendFavoriteAdds([favorite], session: session) { taken in
                        if taken.contains(where: { $0.songId == songId }), self.syncMonitor.favoriteSeq[songId] == seq { try? await self.offlineStore.dequeuePendingFavoriteOp(songId: songId) }
                    }
                    guard saved else { await refreshSyncStatus(); continue }
                case .remove:
                    try await apiClient.favoritesRemove(songId: songId)
                    guard session == syncMonitor.sessionNumber else { return }
                    if syncMonitor.favoriteSeq[songId] == seq { try? await offlineStore.dequeuePendingFavoriteOp(songId: songId) }
                }
                guard session == syncMonitor.sessionNumber else { return }
                await noteSyncSuccess()
                await resendFavoriteIfSuperseded(songId, sentAt: seq, session: session)
            } catch {
                // Still failing — leave it queued for the NEXT flush
                // attempt rather than losing the user's intent.
                guard session == syncMonitor.sessionNumber else { return }
                await noteSyncFailure(error)
                continue
            }
        }
    }

    /// The "remove" half of `toggleFavorite(...)` — optimistic local
    /// mutation, then an immediate server attempt, falling back to the
    /// offline queue on failure.
    private func removeFavoriteOptimistically(_ songId: SongID) async {
        // The sign-in is noted first: reading who is signed in below is itself a request to the account.
        let session = syncMonitor.sessionNumber
        let seq = syncMonitor.nextFavoriteSeq(songId)
        favorites.removeAll { $0.songId == songId }
        try? await offlineStore.removeFavorite(songId)

        // The change is queued BEFORE anything can read who is signed in (that read can bring the account's list in,
        // which is skipped while a change is queued). A successful send removes the entry again.
        try? await offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: songId, operation: .remove, favorite: nil))
        // #2300 A6 — while sending is held (saving paused, or the merge question open) the change only waits.
        await resolveUnknownOwner()
        guard session == syncMonitor.sessionNumber else { return }
        guard !sendsAreHeld else {
            await refreshSyncStatus()
            return
        }
        do {
            try await apiClient.favoritesRemove(songId: songId)
            guard session == syncMonitor.sessionNumber else { return }
            if syncMonitor.favoriteSeq[songId] == seq { try? await offlineStore.dequeuePendingFavoriteOp(songId: songId) }
            await noteSyncSuccess()
            await resendFavoriteIfSuperseded(songId, sentAt: seq, session: session)
        } catch {
            // A failed send leaves the queued entry in place.
            guard session == syncMonitor.sessionNumber else { return }
            await noteSyncFailure(error)
        }
    }

    /// The "add" half of `toggleFavorite(...)` — same optimistic-then-sync
    /// -then-queue-on-failure shape as `removeFavoriteOptimistically`
    /// above. Preserves any tags this device already knew about the song
    /// (re-favouriting after a removal, or refining a placeholder server-
    /// only entry) rather than discarding them.
    private func addFavoriteOptimistically(
        songId: SongID,
        title: String,
        songbookAbbreviation: String,
        number: Int?
    ) async {
        // The sign-in is noted first: reading who is signed in below is itself a request to the account.
        let session = syncMonitor.sessionNumber
        let seq = syncMonitor.nextFavoriteSeq(songId)
        let existingTags = favorites.first { $0.songId == songId }?.tags ?? []
        let favorite = FavoriteSong(
            songId: songId,
            title: title,
            songbookAbbreviation: songbookAbbreviation,
            number: number,
            tags: existingTags,
            addedAt: Date()
        )
        favorites.insert(favorite, at: 0)
        try? await offlineStore.upsertFavorite(favorite)

        // Queued BEFORE anything can read who is signed in; a successful send removes the entry again.
        try? await offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: songId, operation: .add, favorite: favorite))
        await resolveUnknownOwner()
        guard session == syncMonitor.sessionNumber else { return }
        guard !sendsAreHeld else {
            await refreshSyncStatus()
            return
        }
        do {
            let saved = try await sendFavoriteAdds([favorite], session: session) { taken in
                if taken.contains(where: { $0.songId == songId }), self.syncMonitor.favoriteSeq[songId] == seq { try? await self.offlineStore.dequeuePendingFavoriteOp(songId: songId) }
            }
            guard session == syncMonitor.sessionNumber else { return }
            guard saved else { await refreshSyncStatus(); return }
            await noteSyncSuccess()
            await resendFavoriteIfSuperseded(songId, sentAt: seq, session: session)
        } catch {
            guard session == syncMonitor.sessionNumber else { return }
            await noteSyncFailure(error)
        }
    }

    /// Sends additions in groups of at most the number one request carries. `onSaved` is told which entries the
    /// account actually returned as saved, group by group, so only those leave the waiting queue; an entry the account
    /// did not return stays waiting. The sign-in is checked before every group, not only after it. When `counters` is
    /// given, an entry changed since those numbers were noted is left out (its own change is sent separately), and an
    /// entry changed while its group was out is sent again with its latest state. Returns false when it stopped early or
    /// something was not saved: the site only read the request (saving is paused, which is noted), the sign-in changed,
    /// or the account did not return an entry. A failed request throws, leaving the unsaved entries where they are.
    func sendFavoriteAdds(
        _ items: [FavoriteSong], session: Int, counters: [SongID: Int]? = nil, onSaved: ([FavoriteSong]) async -> Void
    ) async throws -> Bool {
        let limit = FavoritesSyncOutcome.requestLimit
        var start = 0
        var everythingSaved = true
        while start < items.count {
            guard session == syncMonitor.sessionNumber, !sendsAreHeld else { return false }
            let slice = Array(items[start..<min(start + limit, items.count)])
            start += slice.count
            let group = counters.map { noted in slice.filter { syncMonitor.favoriteSeq[$0.songId] == noted[$0.songId] } } ?? slice
            if group.isEmpty { continue }
            let outcome = try await apiClient.favoritesSyncOutcome(mode: .merge, favorites: group.map(\.asEntry))
            guard session == syncMonitor.sessionNumber else { return false }
            if outcome.readOnly {
                syncMonitor.notePaused()
                return false
            }
            let returned = Set(outcome.favorites.map(\.songId))
            let taken = group.filter { returned.contains($0.songId) }
            await onSaved(taken)
            guard session == syncMonitor.sessionNumber else { return false }
            if let counters {
                for favourite in taken where syncMonitor.favoriteSeq[favourite.songId] != counters[favourite.songId] {
                    await resendFavoriteIfSuperseded(favourite.songId, sentAt: counters[favourite.songId], session: session)
                }
            }
            if outcome.truncated || taken.count < group.count { everythingSaved = false }
            if outcome.truncated { return false }
        }
        return everythingSaved
    }

    /// When a request for `songId` completes after a newer change to the same song was already sent and finished, the
    /// account may now hold the older state. The latest state is sent again. A newer change that is still waiting is
    /// left to its own send.
    func resendFavoriteIfSuperseded(_ songId: SongID, sentAt seq: Int?, session: Int) async {
        guard session == syncMonitor.sessionNumber, syncMonitor.favoriteSeq[songId] != seq else { return }
        if let waiting = try? await offlineStore.pendingFavoriteOps(), waiting.contains(where: { $0.songId == songId.rawValue }) { return }
        let latest: PendingFavoriteOp
        if let current = favorites.first(where: { $0.songId == songId }) {
            latest = PendingFavoriteOp(songId: songId, operation: .add, favorite: current)
        } else {
            latest = PendingFavoriteOp(songId: songId, operation: .remove, favorite: nil)
        }
        try? await offlineStore.enqueuePendingFavoriteOp(latest)
        await flushPendingFavoriteOps()
    }
}
