// AppRootViewModel+ProfileSync.swift
// IHFeatures
//
// ELI5: When the shared-settings sync runs: after sign-in and at launch, when
// the app comes back to the front, and a moment after a setting changes.
//
// DETAILED: PR 3b step I4 (#2180). The engine itself is `ProfileSyncEngine`;
// this file only decides WHEN to call it and whether it may run at all. A sync
// runs only when the person is signed in, the site has the new account sync
// switched on (`app_status.profileSync`, read at launch) and the answer has not
// been "not here" (a 409 `profile_sync_disabled` / `profile_sync_not_ready`,
// remembered by the coordinator), and a user id is known to key the person's
// notebook by. Anything else means "do nothing", which is exactly what the app
// did before this existed. `sceneBecameActive(_:)` replaces the single call
// `RootContainerView` used to make for a scene change (it still tells the live
// engines first), because that file is at the repo's 400-line budget and this
// is the one hook that fires when SwiftUI's `@AppStorage` settings (text size,
// show-chords) may have changed, which offer no write callback of their own.
import Foundation
import IHAPI
import IHModels

extension AppRootViewModel {
    /// Syncs the shared settings now, if allowed. Never throws and never blocks the screen.
    ///
    /// ELI5: "Catch up my settings with my account."
    public func syncProfileSettings() async { _ = await runProfileSettingsSync() }

    /// One settings run, returning how it ended (nil when it was not allowed to start). Sign-out uses the outcome to
    /// wait for a run that is already going.
    @discardableResult
    func runProfileSettingsSync() async -> ProfileSyncOutcome? {
        guard await isSignedInNow(), appStatus?.profileSync == true, let userId = currentUser?.id else { return nil }
        // D-065 rule B: the display settings go to this person before anything else, even when saving is paused.
        profileSync.takeOver(userId: userId)
        // #2300 A6: while saving is paused nothing is sent; the changes stay in the outbox and are counted.
        if writesPausedNow { await refreshSyncStatus(); return nil }
        let session = syncMonitor.sessionNumber
        let outcome = await profileSync.sync(userId: userId, apiClient: apiClient, stillCurrent: { [weak self] in
            self?.syncMonitor.sessionNumber == session
        })
        // The outcome of a send made for a person who is no longer signed in is not recorded.
        guard session == syncMonitor.sessionNumber else { return nil }
        switch outcome {
        case .done: await noteSyncSuccess()
        case .paused: syncMonitor.noteFailure(AccountPausedSignal.paused); await refreshSyncStatus()
        case .failed: syncMonitor.failure = .other; await refreshSyncStatus()
        case .off: await refreshSyncStatus()
        // A run that was already going may be for the person before: try again for this one, a moment later.
        case .busy: profileSync.schedule { [weak self] in await self?.syncProfileSettings() }; await refreshSyncStatus()
        }
        return outcome
    }

    /// Gives the device's display settings to the person now known, when they were someone else's. Does nothing unless
    /// the site has the account sync switched on and the person is known.
    func takeOverDeviceSettingsIfPersonChanged() {
        guard appStatus?.profileSync == true, let userId = currentUser?.id else { return }
        profileSync.takeOver(userId: userId)
    }

    /// Call when a shared setting changed on this device (or may have): syncs after a short pause.
    ///
    /// ELI5: "I changed a setting: send it in a moment."
    public func profileSettingsChanged() {
        guard sessionState.isSignedIn, appStatus?.profileSync == true else { return }
        profileSync.schedule { [weak self] in await self?.syncProfileSettings() }
    }

    /// The scene moved to or from the front: tells the live engines (as before), and when it
    /// came to the front, catches the shared settings up.
    public func sceneBecameActive(_ isActive: Bool) {
        setLiveScenePhaseActive(isActive)
        if isActive {
            profileSettingsChanged()
            // #2300 A6: ask again whether saving is paused (at most every five minutes) and recount what is waiting.
            Task { [weak self] in
                await self?.pollSavingStatusIfStale()
                // Returning to the front is one of the times the worker runs (rule R3).
                await self?.syncAccount()
                await self?.refreshSyncStatus()
            }
        }
    }
}

/// The one refusal the shared-settings engine reports as an outcome (`.paused`), as an error `SyncFailureKind` reads.
enum AccountPausedSignal {
    static var paused: Error { APIError.server(status: 409, message: AccountReason.accountWritesOffHere.rawValue) }
}
