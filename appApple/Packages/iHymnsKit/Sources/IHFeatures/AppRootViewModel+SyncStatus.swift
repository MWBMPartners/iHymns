// AppRootViewModel+SyncStatus.swift
// IHFeatures
//
// ELI5: Answers "has what I changed reached my account?" for the status line and the paused banner, and lets a
// person press Retry or Check Again.
//
// DETAILED: #2300 phase A6 (the web's W5), rebuilt in step S6. There is NO second queue here. A waiting change is a
// saved item whose mark is not empty (favourites and set lists of the open account, a delete included), plus
// the shared-settings outbox. `countUnsentChanges()` counts those and nothing else, and sign-out's
// `prepareSignOut()` uses the very same function, so a queue sign-out asks about is a queue the line counts
// (rule #54, rule #35).
//
// Saving is paused when `app_status.accountWrites == false` (the site-wide brake) or a write was refused with 409 plus
// the reason word `account_writes_off_here`. While paused NOTHING is sent: every send path checks `writesPausedNow`,
// keeps the change on the device (the same queue as being offline) and asks again later. Pausing never deletes or
// replaces anything. Failures are read by status plus reason word through `SyncFailureKind` (never the server's
// sentence). An unknown is never a pause: a missing flag means no banner.
import Foundation
import IHAPI
import IHModels

extension AppRootViewModel {
    /// True while the site has paused saving to accounts, from the last `app_status` read or a refused write.
    public var writesPausedNow: Bool { syncMonitor.refused || appStatus?.accountWrites == false }

    /// What the status line and banner should show right now.
    public func syncLine(now: Date = Date()) -> SyncLine {
        SyncStatusRules.derive(
            signedIn: sessionState.isSignedIn, connecting: syncMonitor.isConnecting, failure: syncMonitor.failure, writesPaused: writesPausedNow,
            waiting: syncMonitor.waiting, lastSuccessAt: syncMonitor.lastSuccessAt, now: now
        )
    }

    /// How many changes have not reached the account, by kind. A queue that cannot be read sets `couldNotCount`
    /// (unknown is never zero). Sends nothing and changes nothing.
    ///
    /// ELI5: "Count what is still waiting, without sending anything."
    public func countUnsentChanges() async -> UnsentChanges {
        var couldNotCount = false
        var favourites = 0
        var lists = 0
        switch await refreshAccountState() {
        case .open(let account):
            do { favourites = try await offlineStore.savedFavoriteRows(owner: account.owner).filter(\.isMarked).count } catch { couldNotCount = true }
            do { lists = try await offlineStore.savedSetlistRows(owner: account.owner).filter(\.isMarked).count } catch { couldNotCount = true }
        case .connecting:
            // The account number is not known yet, so every unsent item that is not held for an earlier person counts.
            do {
                let unsent = try await offlineStore.unsentCountOfUnheldAccounts()
                favourites = unsent.favorites
                lists = unsent.setlists
            } catch { couldNotCount = true }
        case .noAccount:
            break
        }
        // Settings are counted by comparing the device with the notebook of whoever holds them (else the person known), so a
        // change not yet queued still counts. Where the site does not sync settings only what is already queued counts.
        let settings = profileSync.pendingCount(userId: currentUser?.id, scanDevice: appStatus?.profileSync != false)
        return UnsentChanges(
            favourites: favourites, setlists: lists, settings: settings, couldNotCount: couldNotCount
        )
    }

    /// Counts again and stores the number for the line. Safe to call as often as needed.
    public func refreshSyncStatus() async {
        guard sessionState.isSignedIn else { syncMonitor.waiting = 0; return }
        syncMonitor.waiting = await countUnsentChanges().total
    }

    /// A send reached the account and the account took it.
    func noteSyncSuccess() async {
        syncMonitor.noteSuccess()
        await refreshSyncStatus()
    }

    /// A send did not work. `error` is read by status plus reason word.
    func noteSyncFailure(_ error: Error) async {
        syncMonitor.noteFailure(error)
        await refreshSyncStatus()
    }

    /// Starts watching the connection: each time it comes back, what is waiting is sent. Safe to call more than once.
    /// A no-op when there is no monitor.
    public func startWatchingConnection() {
        connectivityMonitor?.start { [weak self] in
            Task { @MainActor in
                guard let self else { return }
                // A launch with no network never read the status: read it now that there is one.
                if self.hasFinishedSessionRestore, self.appStatus == nil { await self.loadAppStatus() }
                guard self.sessionState.isSignedIn else { return }
                await self.syncAccount()
                await self.syncProfileSettings()
            }
        }
    }

    /// Asks the site whether saving is paused. A failed read changes nothing (an unknown is not a pause).
    public func pollSavingStatus() async {
        let seq = syncMonitor.refusalSeq
        syncMonitor.lastStatusReadAt = Date()
        guard let status = await loadAppStatus() else { return }
        syncMonitor.noteSavingAllowed(status.accountWrites, seqAtStart: seq)
        await refreshSyncStatus()
    }

    /// Asks again at most every five minutes (called when the app comes to the front).
    func pollSavingStatusIfStale() async {
        guard sessionState.isSignedIn else { return }
        if let last = syncMonitor.lastStatusReadAt, Date().timeIntervalSince(last) < 300 { return }
        await pollSavingStatus()
    }

    /// The Retry and Check Again buttons: ask the site, then (only if saving is allowed) send what is waiting.
    ///
    /// ELI5: "Try again now."
    public func retrySync() async {
        guard !syncMonitor.isRetrying, sessionState.isSignedIn else { return }
        syncMonitor.isRetrying = true
        defer { syncMonitor.isRetrying = false }
        syncMonitor.failure = nil
        await pollSavingStatus()
        // A sign-in whose account number was not known is looked at again here (it may be known by now).
        if case .connecting = await refreshAccountState() { await refreshCurrentUser() }
        // Saving paused: the worker still reads the account's lists, but sends nothing.
        await syncAccount()
        await syncProfileSettings()
        await refreshSyncStatus()
    }
}
