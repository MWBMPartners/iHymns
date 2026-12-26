// AppRootViewModel+SyncStatus.swift
// IHFeatures
//
// ELI5: Answers "has what I changed reached my account?" for the status line and the paused banner, and lets a
// person press Retry or Check Again.
//
// DETAILED: #2300 phase A6 (the web's W5). There is NO second queue here. Waiting changes are the ones the app already
// keeps: set-list and favourite operations in the offline store, deletes still inside their Undo time, and the
// shared-settings outbox. `countUnsentChanges()` counts those and nothing else, and sign-out's `prepareSignOut()` uses
// the very same function, so a queue sign-out asks about is a queue the line counts (rule #54, rule #35).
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

    /// True while NOTHING may be sent about saved items: saving is paused, or the "add this device's items?" question is
    /// still open. A change made now is kept on the device in the same queue as being offline.
    public var sendsAreHeld: Bool { writesPausedNow || syncMonitor.decisionOpen || syncMonitor.isAnswering }

    /// What the status line and banner should show right now.
    public func syncLine(now: Date = Date()) -> SyncLine {
        SyncStatusRules.derive(
            signedIn: sessionState.isSignedIn, failure: syncMonitor.failure, writesPaused: writesPausedNow,
            waiting: syncMonitor.waiting, lastSuccessAt: syncMonitor.lastSuccessAt, now: now
        )
    }

    /// How many changes have not reached the account, by kind. A queue that cannot be read sets `couldNotCount`
    /// (unknown is never zero). Sends nothing and changes nothing.
    ///
    /// ELI5: "Count what is still waiting, without sending anything."
    public func countUnsentChanges() async -> UnsentChanges {
        var couldNotCount = false
        let favourites: Int
        do { favourites = try await offlineStore.pendingFavoriteOps().count } catch { favourites = 0; couldNotCount = true }
        let setlistOps: Int
        do { setlistOps = try await offlineStore.pendingSetlistOps().count } catch { setlistOps = 0; couldNotCount = true }
        let settings = currentUser.map { profileSync.pendingCount(userId: $0.id) } ?? 0
        return UnsentChanges(
            favourites: favourites, setlists: setlistOps + pendingSetlistDeletes.count, settings: settings, couldNotCount: couldNotCount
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

    /// When who is signed in could not be read at sign-in, reads it again (which also makes the decision that was waiting).
    func resolveUnknownOwner() async {
        if syncMonitor.ownerUnknown { await refreshCurrentUser() }
    }

    /// Asks the site whether saving is paused. A failed read changes nothing (an unknown is not a pause).
    public func pollSavingStatus() async {
        let seq = syncMonitor.refusalSeq
        syncMonitor.lastStatusReadAt = Date()
        guard let status = try? await apiClient.appStatus() else { return }
        appStatus = status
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
        // Who is signed in was not known at sign-in: read it again, which also makes the pending decision.
        await resolveUnknownOwner()
        if syncMonitor.ownerUnknown { await noteSyncFailure(APIErrorPlaceholder.unknownOwner) }
        guard !sendsAreHeld else { await refreshSyncStatus(); return }
        await flushPendingFavoriteOps()
        await flushPendingSetlistOps()
        await syncProfileSettings()
        await refreshSyncStatus()
    }
}
