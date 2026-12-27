// AppRootViewModel+Rejected.swift
// IHFeatures
//
// ELI5: When the account says "this sign-in is no longer good" (HTTP 401) to any request, this device is signed out
// the same way a normal sign-out does it, except the account's own items are only hidden and kept.
//
// DETAILED: #2300 plan section 4. One function for every place that sees a 401 (the sync worker and the
// "who is signed in" lookup). It ends the sign-in only if it is still the one that was rejected, starts a new session
// number (so late answers are ignored), cancels every Undo timer and clears the waiting deletes (a name shown there
// belongs to the earlier person), forgets the identity, goes back to the no-account screen, and clears the licensed
// readers' saved songs through the same path a normal sign-out uses.
import Foundation
import IHAuth

extension AppRootViewModel {
    func endRejectedSignIn(ifStill token: String) async {
        let session = syncMonitor.sessionNumber
        guard await currentSignInToken() == token else { return }
        await sessionController.endRejectedSignIn(ifStill: token)
        guard session == syncMonitor.sessionNumber, await currentSignInToken() == nil else { return }
        syncMonitor.startNewSession()
        // The person leaves the display settings by this route too, before anyone else can be taken for them.
        profileSync.leave(userId: currentUser?.id)
        currentUser = nil
        syncMonitor.closeQuestion()
        await refreshAccountState()
        await clearContentScopeAtSignOut()
    }
}
