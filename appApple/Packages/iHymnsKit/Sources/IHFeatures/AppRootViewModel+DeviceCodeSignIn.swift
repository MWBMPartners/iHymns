// AppRootViewModel+DeviceCodeSignIn.swift
// IHFeatures
//
// ELI5: Connects the TV's "sign in with a code" helper to the app's ONE sign-in path, so the
// approved sign-in is saved and used exactly like a password sign-in, then the TV catches up
// with what this account may see.
//
// DETAILED: S1 (#2333). The token goes only through `SessionController.signIn(session:)` (the
// manual sign-in rules: saved to this device's own not-synced store, "signed out here" cleared,
// never the synced key on tvOS, never the older apps' shared item), then `syncAfterSignIn()`,
// which re-reads the content scope and posts `.ihContentScopeDidReset` so a song that was
// blocked can be tried again.
import Foundation
import IHAuth
import IHModels

extension AppRootViewModel {
    /// A fresh helper for one TV sign-in screen.
    public func makeDeviceCodeSignInModel() -> DeviceCodeSignInModel {
        DeviceCodeSignInModel(
            service: LiveDeviceCodeService(apiClient: apiClient, sessionController: sessionController),
            complete: { [weak self] session in
                try await self?.completeDeviceCodeSignIn(session)
            }
        )
    }

    /// Hands the approved sign-in to the one sign-in path, then catches up.
    func completeDeviceCodeSignIn(_ session: AuthSession) async throws {
        try await holdingDecision { try await sessionController.signIn(session: session) }
        await syncAfterSignIn(interactive: true)
    }
}
