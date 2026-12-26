// AppRootViewModel+MergeAsk.swift
// IHFeatures
//
// ELI5: When you sign in on a device that already holds set lists or favourites made before you signed in, the app asks
// first: "Add them to your account?" It never copies them in, and never throws them away, without your answer.
//
// DETAILED: #2300 phase A6 (the web's W8, D-035 / D-036). Two answers, the web's: "Add to My Account" (the device's items
// are sent next to what the account already holds, nothing removed) and "Keep Only on This Device" (the items are set
// aside in `SetAsideStore`, read back to check, and only then removed from view; the account's own items are shown; the
// set-aside items come back here when the person signs out). Closing the question means "keep only on this device": it
// sends nothing and loses nothing. There is no destructive default. Until the question is answered NOTHING about saved
// items is sent or replaced (`sendsAreHeld`), and an unanswered question survives a restart (`pendingAskUserId`).
//
// Decided in `MergeAskRules.mustAsk` (pure, tested as a table). A silent start-up sign-in with unclaimed items is the
// person already using the app and does not ask; a sign-in the person just made does. "Add" never trusts the network:
// each local item is queued first (the one offline queue, no second queue), so a failed send leaves it waiting, and the
// account's list is only pulled in over the top once nothing of the device's is still waiting (see the guard in
// `refreshSetlistsFromServer()` / `refreshFavoritesFromServer()`).
import Foundation
import IHModels
import IHPersistence

extension AppRootViewModel {
    /// Runs a sign-in step with the "decision about the device's items" hold already on, so nothing is sent or replaced
    /// from the moment the account is signed in. If the step fails, the hold is released.
    ///
    /// A note is also saved on the device that a decision is still owed, so a launch after the app closed before the
    /// decision was made treats the sign-in as one the person made (it asks, never decides silently).
    func holdingDecision(_ step: () async throws -> Void) async throws {
        let alreadyOwed = syncMonitor.owner.decisionOwed
        syncMonitor.owner.setDecisionOwed()
        syncMonitor.isDeciding = true
        do { try await step() } catch {
            syncMonitor.isDeciding = false
            if !alreadyOwed { syncMonitor.owner.clearDecisionOwed() }
            throw error
        }
    }

    /// What a sign-in does after the person is known: asks first when the device holds items that are not yet this
    /// person's, otherwise syncs as before and records that the device's items are theirs.
    func syncAfterSignIn(interactive: Bool = false) async {
        syncMonitor.isDeciding = true   // the hold starts before anything is awaited
        await refreshCurrentUser(resolvingUnknownOwner: false)
        // #2280 — the kind of reader depends on who is signed in (a licence), so ask again now.
        await refreshContentScope()
        await loadFavoritesIfNeeded()
        await loadSetlistsIfNeeded()
        await decideAfterSignIn(interactive: interactive)
    }

    /// The decision half of a sign-in, run once who is signed in is known. When it is not known and the device holds
    /// items, everything about saved items is held (nothing sent, nothing replaced) until a later read of the profile
    /// succeeds and this runs again (`refreshCurrentUser()`, Retry).
    func decideAfterSignIn(interactive: Bool) async {
        syncMonitor.isDeciding = false
        syncMonitor.setOwnerUnknown(false)
        if let userId = currentUser?.id {
            // Items and changes still waiting were made while another account was in use here. They belong to that
            // account: they are set aside (kept on the device), and nothing of them is sent under this one. If that
            // cannot be done, everything stays held and the sign-in tries again on Retry.
            if let owner = syncMonitor.owner.ownerId, owner != userId, !(await setAsideItemsOfAnotherAccount()) {
                syncMonitor.setOwnerUnknown(true, interactive: interactive)
                await noteSyncFailure(APIErrorPlaceholder.setAsideFailed)
                return
            }
            let monitor = syncMonitor
            let ask = MergeAskRules.mustAsk(
                userId: userId, owner: monitor.owner.ownerId, askOpenFor: monitor.owner.pendingAskUserId,
                interactive: interactive, favorites: favorites.count, setlists: setlists.count
            )
            if ask {
                monitor.owner.setPendingAsk(userId)
                monitor.owner.clearDecisionOwed()   // the open question is saved now, and it covers the restart
                monitor.mergeQuestion = MergeQuestion(userId: userId, favorites: favorites.count, setlists: setlists.count)
                // Settings are not saved items: they sync now. Saved items wait for the answer.
                await syncProfileSettings()
                await refreshSyncStatus()
                return
            }
            // No question is needed: an old saved "question open" note no longer applies.
            monitor.owner.clearPendingAsk()
        } else if await deviceHoldsItemsOrWaitingChanges() {
            // Who is signed in is not known (the profile read failed): do not guess whose items or changes these are.
            syncMonitor.setOwnerUnknown(true, interactive: interactive)
            await noteSyncFailure(APIErrorPlaceholder.unknownOwner)
            return
        }
        // Recorded before the sync starts, so a sign-out during the sync still knows whose items these are.
        if let userId = currentUser?.id { syncMonitor.owner.setOwner(userId) }
        syncMonitor.owner.clearDecisionOwed()
        await finishSignInSync()
    }

    /// True when the device holds saved items, or changes that have not been sent. A queue that cannot be read counts
    /// as holding something (unknown is never "nothing").
    private func deviceHoldsItemsOrWaitingChanges() async -> Bool {
        if !favorites.isEmpty || !setlists.isEmpty || !pendingSetlistDeletes.isEmpty { return true }
        guard let storedFavorites = try? await offlineStore.allFavorites(), let storedSetlists = try? await offlineStore.allSetlists(),
              let favouriteOps = try? await offlineStore.pendingFavoriteOps(), let setlistOps = try? await offlineStore.pendingSetlistOps()
        else { return true }
        return !storedFavorites.isEmpty || !storedSetlists.isEmpty || !favouriteOps.isEmpty || !setlistOps.isEmpty
    }

    /// Used only when the account now signed in is not the one the device's items were last agreed with. The saved
    /// favourites and set lists are put in the safe-keeping box (and read back) first; only then are they and every
    /// waiting change removed from the device's working copy. Any step that fails stops the rest and returns false,
    /// leaving what was not yet removed in place.
    private func setAsideItemsOfAnotherAccount() async -> Bool {
        let storedFavorites: [FavoriteSong]
        let storedSetlists: [Setlist]
        do {
            storedFavorites = try await offlineStore.allFavorites()
            storedSetlists = try await offlineStore.allSetlists()
        } catch { return false }
        let items = SetAsideItems(setlists: storedSetlists, favorites: storedFavorites)
        if !items.isEmpty, !syncMonitor.setAside.add(items) { return false }
        do {
            try await offlineStore.clearAllPendingSetlistOps()
            try await offlineStore.clearPendingFavoriteOps()
            try await offlineStore.clearSetlists()
            try await offlineStore.clearFavorites()
        } catch { return false }
        setlistEditStampStore.clearAll()
        cancelSetlistUndoTimers()
        pendingSetlistDeletes = []
        setlists = []
        favorites = []
        await refreshSyncStatus()
        return true
    }

    /// Sends what the device queued, then pulls the account's lists, then syncs the shared settings.
    func finishSignInSync() async {
        await flushPendingFavoriteOps()
        await refreshFavoritesFromServer()
        // #181 setlists half — same flush-before-authoritative-pull ordering as favourites, for the identical reason.
        await flushPendingSetlistOps()
        await refreshSetlistsFromServer()
        // PR 3b (I4): the shared settings, when the site has the new account sync switched on. A no-op otherwise.
        await syncProfileSettings()
        await refreshSyncStatus()
    }

    /// The person's answer (or the box being closed, which is `keepOnDevice`). Safe to call twice: the second call does nothing.
    public func answerMergeQuestion(_ choice: MergeChoice) async {
        let monitor = syncMonitor
        guard let question = monitor.mergeQuestion else {
            monitor.claimedChoice = nil
            monitor.isAnswering = false
            return
        }
        // The first answer pressed is the one carried out; the other cannot start while it runs.
        if let claimed = monitor.claimedChoice, claimed != choice || monitor.answerRunning { return }
        guard !monitor.answerRunning else { return }
        monitor.claimedChoice = choice
        monitor.isAnswering = true
        monitor.answerRunning = true
        defer {
            monitor.claimedChoice = nil
            monitor.isAnswering = false
            monitor.answerRunning = false
        }
        switch choice {
        case .add: await addDeviceItemsToAccount(question)
        case .keepOnDevice: await keepDeviceItemsOnDevice(question)
        }
    }

    /// Claims the answer at once (before any waiting), then carries it out. The buttons call this, so closing the box
    /// afterwards cannot start the other answer.
    public func submitMergeAnswer(_ choice: MergeChoice) {
        let monitor = syncMonitor
        guard monitor.mergeQuestion != nil, monitor.claimedChoice == nil else { return }
        monitor.claimedChoice = choice
        monitor.isAnswering = true
        Task { await answerMergeQuestion(choice) }
    }

    /// "Add to My Account": queue every set list and every favourite, make the items this person's, then send and pull.
    /// Everything is queued before anything is sent, so nothing is ever only in memory; a send removes only the
    /// entries that were not changed since they were queued.
    private func addDeviceItemsToAccount(_ question: MergeQuestion) async {
        let session = syncMonitor.sessionNumber
        let toSend = favorites
        // Everything is queued before anything is sent. A send removes a song's entry only if that song was not
        // changed after the entries were written (its change number has not moved).
        let counters = syncMonitor.favoriteSeq
        for list in setlists {
            try? await offlineStore.enqueuePendingSetlistOp(PendingSetlistOp(setlistId: list.id, operation: .upsert, snapshot: list))
        }
        for favourite in toSend {
            try? await offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: favourite.songId, operation: .add, favorite: favourite))
        }
        syncMonitor.owner.setOwner(question.userId)
        syncMonitor.owner.clearPendingAsk()
        syncMonitor.mergeQuestion = nil
        syncMonitor.isAnswering = false   // the device's items are queued and the question is closed: sending may begin
        if !toSend.isEmpty, !sendsAreHeld {
            do {
                // Groups of at most the number one request carries; only entries the account saved leave the queue.
                let saved = try await sendFavoriteAdds(toSend, session: session, counters: counters) { taken in
                    for favourite in taken where self.syncMonitor.favoriteSeq[favourite.songId] == counters[favourite.songId] {
                        try? await self.offlineStore.dequeuePendingFavoriteOp(songId: favourite.songId)
                    }
                }
                guard session == syncMonitor.sessionNumber else { return }
                if saved { await noteSyncSuccess() } else { await refreshSyncStatus() }
            } catch {
                guard session == syncMonitor.sessionNumber else { return }
                await noteSyncFailure(error)
            }
        }
        guard session == syncMonitor.sessionNumber else { return }
        await finishSignInSync()
    }

    /// "Keep Only on This Device": set aside (and check it reads back) BEFORE anything is removed from view.
    private func keepDeviceItemsOnDevice(_ question: MergeQuestion) async {
        let items = SetAsideItems(setlists: setlists, favorites: favorites)
        guard syncMonitor.setAside.add(items) else {
            // Could not put them somewhere safe: change nothing, keep the question open, say there was a problem.
            await noteSyncFailure(APIErrorPlaceholder.setAsideFailed)
            return
        }
        // Ownership is assigned only once the account-visible state is really cleared.
        do {
            try await offlineStore.clearAllPendingSetlistOps()
            try await offlineStore.clearPendingFavoriteOps()
            try await offlineStore.clearSetlists()
            try await offlineStore.clearFavorites()
        } catch {
            await noteSyncFailure(APIErrorPlaceholder.setAsideFailed)
            return
        }
        setlistEditStampStore.clearAll()
        setlists = []
        favorites = []
        syncMonitor.owner.setOwner(question.userId)
        syncMonitor.owner.clearPendingAsk()
        syncMonitor.mergeQuestion = nil
        syncMonitor.isAnswering = false
        await finishSignInSync()
    }

    /// At sign-out (and account deletion): the items set aside come back as this device's own. Nothing is removed from
    /// the box until every item is back in the offline store.
    func restoreSetAsideItems() async {
        let box = syncMonitor.setAside
        let items = box.load()
        syncMonitor.owner.clearAll()
        guard !items.isEmpty else { return }
        var allBack = true
        for list in items.setlists {
            do { try await offlineStore.upsertSetlist(list) } catch { allBack = false }
        }
        for favourite in items.favorites {
            do { try await offlineStore.upsertFavorite(favourite) } catch { allBack = false }
        }
        setlists = items.setlists
        favorites = items.favorites
        if allBack { box.clear() }
    }
}

/// Stand-in errors for the two cases that never reach the network, so they are told apart by KIND, not by a sentence.
enum APIErrorPlaceholder: Error {
    case unknownOwner
    case setAsideFailed
}
