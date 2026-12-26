// AppRootViewModel+AccountDeletion.swift
// IHFeatures
//
// ELI5: What the "Delete Account" screen calls. It first sends anything still waiting and asks about the rest, then asks
// the server to delete now or in 30 days, and, once the server says yes, forgets everything this device holds for the
// account. It also shows the "welcome back" message after a sign-in that cancelled a waiting deletion.
//
// DETAILED: #2300 phase A7 (the web's W10, D-035, D-049). Deleting is as final as signing out for this device, so it goes
// through the SAME unsent-changes question as sign-out (`ensureNothingUnsent`, rule #54): with the account sync on, what
// is waiting is sent first and, if anything is left, `SignOutBlockedByUnsentChanges` is thrown before anything is asked
// of the server. `discardUnsent: true` is the person's explicit "Delete anyway". The 30-day choice is sent (as `when`)
// only for `.grace`, and the screen offers it only where `app_status` says `accountDeletion` is true, so an app older than
// the server, or newer than it, keeps the older "Delete now" (no `when`). Proof is the password or the emailed code; the
// app has no Sign in with Apple, so there is no Apple proof (listed as an owner question in the handoff).
// The older `deleteAccount(reauth:)` in `AppRootViewModel+Auth.swift` is kept for its existing tests; the screen uses this one.
import Foundation
import IHAPI
import IHModels

extension AppRootViewModel {
    /// Is "Delete in 30 days" offered on this site right now?
    public var offersThirtyDayDeletion: Bool { AccountDeletionRules.offersThirtyDay(appStatus) }

    /// Deletes the account now, or asks for the 30-day deletion.
    ///
    /// - Returns: What the server did (`deleted`, or `scheduled` with the UTC due time).
    /// - Throws: `SignOutBlockedByUnsentChanges` (nothing was asked of the server, the person is still signed in), or the
    ///   API's own error (read it with `AccountRefusal`); every failure leaves this device signed in and its data untouched.
    public func deleteAccount(proof: AccountProof, when: AccountDeleteWhen, discardUnsent: Bool = false) async throws -> AccountDeletionResult {
        try await ensureNothingUnsent(discardUnsent: discardUnsent)
        // Noted before the request: signing out below closes the account's record, and the number is needed afterwards.
        let accountId = (try? await offlineStore.openAccount())?.accountId ?? currentUser?.id
        let result = try await sessionController.deleteAccount(proof: proof, when: when)
        await resetLocalUserState()
        // Only a real deletion removes the account's rows and record from this device. A 30-day deletion can still be
        // cancelled by signing in again, so its record stays.
        if result.deleted, let accountId {
            try? await offlineStore.forgetAccount(accountId: accountId)
            await forgetLegacyNotesIfOldTablesGone()
        }
        return result
    }

    /// After a hand sign-in: if the server said it cancelled a waiting deletion, show the welcome-back message once.
    func noteWelcomeBackIfDeletionCancelled() async {
        if await sessionController.takeSignInCancelledDeletion() { syncMonitor.deletionCancelledNotice = true }
    }

    /// The person has seen the welcome-back message.
    public func dismissDeletionCancelledNotice() { syncMonitor.deletionCancelledNotice = false }
}
