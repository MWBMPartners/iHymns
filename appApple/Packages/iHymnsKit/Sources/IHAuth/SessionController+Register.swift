// SessionController+Register.swift
// IHAuth
//
// ELI5: Making a new account also signs this device in. It goes through the
// same door as every other sign-in, so the device gets its own sign-in and
// "signed out here" is cleared properly.
//
// DETAILED: #2300 phase A2, rule #56. `auth_register` answers with a token,
// like `auth_login`. We send this install's details along (as `signIn` does),
// so the server gives the new sign-in to THIS device, then hand the token to
// the one private `signIn(token:userId:)` that saves it, clears "signed out
// here" and publishes the state. No screen ever holds a token itself.
import Foundation
import IHAPI

extension SessionController {
    /// Makes an account and signs this device in.
    ///
    /// - Throws: Whatever `APIClient.authRegister` throws (wrap in `AccountRefusal` for status and
    ///   reason word), or a `SessionControllerError` if the new sign-in could not be saved here.
    public func register(
        username: String, password: String, displayName: String?, email: String?, captchaToken: String? = nil
    ) async throws {
        let device = await currentDeviceDetails()
        let session = try await apiClient.authRegister(
            username: username, password: password, displayName: displayName, email: email,
            captchaToken: captchaToken, device: device
        )
        try await signIn(token: session.token, userId: session.user.id)
    }
}
