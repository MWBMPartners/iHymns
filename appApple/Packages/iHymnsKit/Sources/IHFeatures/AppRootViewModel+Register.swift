// AppRootViewModel+Register.swift
// IHFeatures
//
// ELI5: What the "Create account" and "Forgot password" screens call, and the
// question "does this server know how to do these?".
//
// DETAILED: #2300 phase A2. Registration goes through the one session
// controller (rule #56) and then runs the same after-sign-in sync every other
// sign-in runs. Forgot password changes no sign-in state, so it is a plain
// pass-through to the API (like `requestEmailLoginCode`). An app newer than
// the server hides both screens until the server says it knows the account
// features (`AppStatus.knowsAccountFeatures`, plan Part 4 risks).
import Foundation
import IHAPI
import IHModels

extension AppRootViewModel {
    /// True when this server knows the account features, so "Create account" and "Forgot password" make
    /// sense here. False while the status has not loaded, or on an older server.
    public var offersAccountScreens: Bool { appStatus?.knowsAccountFeatures == true }

    /// Makes an account, signs this device in, and syncs.
    public func register(
        username: String, password: String, displayName: String?, email: String, captchaToken: String? = nil
    ) async throws {
        try await holdingDecision {
            try await sessionController.register(
                username: username, password: password, displayName: displayName, email: email, captchaToken: captchaToken
            )
        }
        await syncAfterSignIn(interactive: true)
    }

    /// Asks the server to email a reset link. The server always answers alike; the screen shows its own
    /// fixed words and never the server's.
    public func requestPasswordResetLink(usernameOrEmail: String, captchaToken: String? = nil) async throws {
        _ = try await apiClient.authForgotPassword(usernameOrEmail: usernameOrEmail, captchaToken: captchaToken)
    }
}
