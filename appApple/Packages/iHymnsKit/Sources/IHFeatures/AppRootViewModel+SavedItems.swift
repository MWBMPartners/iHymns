// AppRootViewModel+SavedItems.swift
// IHFeatures
//
// ELI5: The one way favourites and set lists get onto the screen, and the one way an edit gets saved and sent.
// An edit is written to the device first; then the account worker is asked to send whatever is marked.
//
// DETAILED: #2300 plan sections 1 to 4 (step S6). `favorites` and `setlists` are set in exactly one place,
// `show(_:)`, which ignores a snapshot that is older than the one already shown or that belongs to someone other than
// the owner on screen. Every edit is a small function the store applies to the STORED item (rule R1), so quick edits
// in a row all land. Which owner an edit goes to comes from `refreshAccountState()`: no account means the device's own
// items, an open account means that account's items, and "connecting" means nothing can be edited. Nothing here
// sends a request by itself: `syncAccount()` hands the work to `AccountSyncWorker`.
import Foundation
import IHAPI
import IHAuth
import IHModels
import IHPersistence

extension SyncFailureKind {
    /// Reads a worker refusal (status plus reason word). A call that never reached the server counts as offline.
    init(refusal: AccountRefusal) {
        if refusal.isSavingPaused { self = .paused } else if refusal.status == 401 { self = .signedOut } else if refusal.status == nil { self = .offline } else { self = .other }
    }
}

extension AppRootViewModel {
    // MARK: - One way to the screen (R2)

    /// Puts a snapshot on the screen. An older snapshot, or one for an owner that is not on screen, is ignored.
    func show(_ snapshot: SavedItemsSnapshot) {
        let monitor = syncMonitor
        guard snapshot.owner == monitor.savedOwner, snapshot.number > monitor.savedNumber else { return }
        monitor.savedNumber = snapshot.number
        favorites = snapshot.favorites
        setlists = withoutHeldDeletes(snapshot.setlists)
        monitor.deviceOnlyCount = snapshot.deviceOnlyCount
    }

    // MARK: - Who is open (plan section 2.3)

    /// Works out which of the three states applies, opens the account when its number is known, and switches the
    /// screen to that owner's items when the owner changed.
    @discardableResult
    func refreshAccountState() async -> AccountSyncState {
        let monitor = syncMonitor
        // Unsent changes held for an earlier person are deleted once they are 30 days old (#2300 S8).
        _ = try? await offlineStore.expireHeldItems()
        var state = AccountSyncState.noAccount
        if case .signedIn(let token) = await sessionController.state {
            let mark = TokenFingerprint.sha256Hex(token)
            if case .open(let known) = monitor.accountState, known.signInMark == mark {
                state = monitor.accountState
            } else if let id = await sessionController.signedInUserId ?? currentUser?.id,
                      let opened = try? await offlineStore.openAccount(accountId: id, signInMark: mark) {
                state = .open(opened)
            } else {
                state = (try? await offlineStore.accountState(signInMark: mark)) ?? .connecting
            }
        }
        monitor.accountState = state
        monitor.isConnecting = state == .connecting
        if case .open(let account) = state {
            if monitor.workerOpenId != account.openId { monitor.worker = nil; monitor.workerOpenId = nil; monitor.notSavedSetlists = [] }
        } else {
            monitor.worker = nil
            monitor.workerOpenId = nil
            monitor.notSavedSetlists = []
        }
        let owner = state.editOwner
        if owner != monitor.savedOwner || !hasLoadedFavoritesFromCache && !hasLoadedSetlistsFromCache {
            monitor.savedOwner = owner
            monitor.savedNumber = 0
            if let owner, let snapshot = try? await offlineStore.savedItemsSnapshot(owner: owner) {
                show(snapshot)
            } else if owner == nil {
                favorites = []
                setlists = []
            }
        }
        return state
    }

    // MARK: - Edits (R1)

    /// Applies `transform` to the stored favourite of the open account and sends. A no-op unless an account is open.
    func applyFavoriteEdit(songId: SongID, _ transform: @escaping @Sendable (FavoriteSong?) -> SavedEdit<FavoriteSong>) async {
        guard case .open(let account) = await refreshAccountState() else { return }
        guard let snapshot = try? await offlineStore.editFavorite(owner: account.owner, songId: songId, transform) else { return }
        show(snapshot)
        await refreshSyncStatus()
        await syncAccount()
    }

    /// Applies `transform` to the stored set list. Goes to the open account, or to the device's own items when no one
    /// is signed in. Returns false when nothing can be edited (connecting) or the save failed.
    @discardableResult
    ///
    /// `expectingOwner` is for a delayed edit (a delete whose Undo time ran out): the owner is read here, after the
    /// refresh, and the edit is made only when it is still the owner the edit was meant for.
    func applySetlistEdit(_ setlistId: String, expectingOwner: SavedOwner? = nil, _ transform: @escaping @Sendable (Setlist?) -> SavedEdit<Setlist>) async -> Bool {
        guard let owner = await refreshAccountState().editOwner else { return false }
        if let expectingOwner, owner != expectingOwner { return false }
        guard let snapshot = try? await offlineStore.editSetlist(owner: owner, setlistId: setlistId, transform) else { return false }
        show(snapshot)
        await refreshSyncStatus()
        await syncAccount()
        return true
    }

    /// Whether the account refused this set list on the latest run, so the screen shows "Not saved".
    public func isNotSaved(setlistId: String) -> Bool { syncMonitor.notSavedSetlists.contains(setlistId) }

    /// Ids of the set lists hidden for their Undo time (not those whose delete is already being carried out).
    func heldForUndoSetlistIds() -> Set<String> {
        Set(pendingSetlistDeletes.filter { !$0.isCommitting }.map(\.id))
    }

    /// The token of the sign-in in place now, or nil when signed out.
    func currentSignInToken() async -> String? {
        if case .signedIn(let token) = await sessionController.state { return token }
        return nil
    }

    // MARK: - Sending (R3)

    /// Sends what is marked, then reads the account's lists. A no-op unless an account is open. While saving is paused
    /// on the site nothing is sent but the lists are still read.
    @discardableResult
    func syncAccount() async -> AccountSyncRunResult? {
        let monitor = syncMonitor
        let session = monitor.sessionNumber
        var state = await refreshAccountState()
        // A sign-in whose account number is not known yet: ask who is signed in (`auth_me`), then look again.
        if case .connecting = state {
            await refreshCurrentUser()
            guard session == monitor.sessionNumber else { return nil }
            state = await refreshAccountState()
        }
        guard case .open(let account) = state else { return nil }
        if monitor.worker == nil || monitor.workerOpenId != account.openId {
            let signIn = await apiClient.currentSignIn()
            guard session == monitor.sessionNumber else { return nil }
            // Another call may have made the worker while this one waited: look again, and make it with no wait between
            // the look and the making, so there is only ever one worker for an opened account.
            if monitor.worker == nil || monitor.workerOpenId != account.openId {
                monitor.worker = AccountSyncWorker(
                    store: offlineStore, transport: APIClientAccountTransport(client: apiClient, signIn: signIn),
                    onSnapshot: { [weak self] snapshot in await self?.show(snapshot) },
                    // A set list still inside its Undo time is hidden, so it is not sent either. One whose delete is
                    // being carried out (`isCommitting`) is no longer held, so its removal goes.
                    heldBack: { [weak self] in await self?.heldForUndoSetlistIds() ?? [] }
                )
                monitor.workerOpenId = account.openId
                monitor.workersMade += 1
            }
        }
        guard let worker = monitor.worker else { return nil }
        let runToken = await currentSignInToken()
        let result = await worker.run(account: account, sending: !writesPausedNow)
        guard session == monitor.sessionNumber else { return result }
        // The account no longer accepts this sign-in (HTTP 401): this device is signed out, and the account's items are
        // hidden and kept, as when a sign-in runs out (plan section 4).
        if case .failed(let refusal) = result.ending, refusal.status == 401, let runToken {
            await endRejectedSignIn(ifStill: runToken)
            return result
        }
        guard monitor.workerOpenId == account.openId else { return result }
        // A complete run has looked at every set list, so what it refused is the whole "Not saved" picture.
        if result.ending == .finished || result.ending == .paused { monitor.notSavedSetlists = Set(result.refusedLists.keys) }
        switch result.ending {
        case .finished: monitor.noteSuccess()
        case .paused: monitor.notePaused()
        case .failed(let refusal): monitor.failure = SyncFailureKind(refusal: refusal)
        case .signInChanged, .alreadyRunning: break
        }
        if let snapshot = result.snapshot { show(snapshot) }
        await refreshSyncStatus()
        return result
    }
}
