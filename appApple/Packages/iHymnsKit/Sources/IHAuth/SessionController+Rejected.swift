// SessionController+Rejected.swift
// IHAuth
//
// ELI5: When the account answers a normal request with "this sign-in is no longer good" (HTTP 401), the app treats
// this device as signed out, the same way it does at launch. Nothing of the account is deleted here.
//
// DETAILED: #2300 plan section 4 ("finds their sign-in has expired"). It acts only when the sign-in that was rejected
// is still the current one, so a late answer for an earlier sign-in never ends a newer one. The order is the launch
// order: "signed out here" is saved first, then the own token is removed. The older apps' shared sign-in is only
// forgotten in memory and never touched or sent anywhere.
import Foundation
import IHLog

extension SessionController {
    /// Ends the current sign-in because the account rejected it. Does nothing unless `token` is still the current one.
    public func endRejectedSignIn(ifStill token: String) async {
        guard case .signedIn(let current) = state, current == token else { return }
        if usingLegacyToken {
            usingLegacyToken = false
            await apiClient.updateBearerToken(nil)
            setState(.signedOut)
            return
        }
        do {
            try await markSignedOutHere()
            do { try await tokenStore.delete() } catch { needsSavedSignInRemoval = true }
        } catch {
            // The mark could not be saved: the dead token stays (it is not synced), so the next launch gets the same
            // answer and ends it then.
        }
        await apiClient.updateBearerToken(nil)
        IHLog.auth.error("session: sign-in rejected (401) during a request, so this device is signed out")
        setState(.signedOut)
    }
}
