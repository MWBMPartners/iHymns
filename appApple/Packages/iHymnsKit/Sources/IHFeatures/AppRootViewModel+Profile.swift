// AppRootViewModel+Profile.swift
// IHFeatures
//
// ELI5: What the Edit profile, Change password and Profile picture screens call. None of them can sign this
// device out: they only change account details and then refresh who the app thinks you are.
//
// DETAILED: #2300 phase A3 (rules #54-#56, #35). Everything here goes through `apiClient`, because none of it
// changes a sign-in: the session controller (the one door that makes and ends this device's sign-in, rule #56)
// is never called, and the token is never read, saved or cleared. A password change on the server ends every
// OTHER device's sign-in and keeps the one that asked (`auth_change_password` calls `apiTokenRevokeAllForUser`
// with this sign-in's hash), so this device simply stays signed in; a failure leaves it signed in too.
// `auth_change_password` answers a wrong current password with a bare 401 (no reason word), the same status an
// ended sign-in gets; to tell them apart the app asks `auth_me` once, and only a second 401 means the sign-in
// has ended. Even then the app does not sign out here (the launch check owns that); it tells the person.
import Foundation
import IHAPI
import IHModels

/// Why a password change failed, when the status alone cannot say.
public enum ChangePasswordFailure: Error, Equatable {
    /// The current password typed was not right.
    case wrongCurrentPassword
    /// This device's own sign-in has ended, so nothing could be changed.
    case thisSignInEnded
}

extension AppRootViewModel {
    // MARK: Edit profile

    /// Saves the display name, and the email address when `email` is given (which then needs `proof`).
    /// On success the app's idea of who is signed in is replaced with what the server now holds.
    @discardableResult
    public func saveProfile(displayName: String, email: String?, proof: AccountProof?) async throws -> AuthUser {
        let session = syncMonitor.sessionNumber
        let user = try await apiClient.authUpdateProfile(displayName: displayName, email: email, proof: proof)
        if session == syncMonitor.sessionNumber { currentUser = Self.merged(user, keepingFrom: currentUser) }
        return user
    }

    /// Emails a 6-digit code to the account's CURRENT address, as proof for an email change. Returns false
    /// when the app does not know the current address (the person then uses their password).
    @discardableResult
    public func requestEmailProofCode() async throws -> Bool {
        guard let address = currentUser?.email, !address.isEmpty else { return false }
        _ = try await apiClient.authEmailLoginRequest(email: address)
        return true
    }

    // MARK: Change password

    /// Changes the password. This device stays signed in whatever happens.
    ///
    /// - Throws: `ChangePasswordFailure` for a bare 401, otherwise the API's own error (read it with
    ///   `AccountRefusal`).
    public func changePassword(current: String, new: String) async throws {
        let session = syncMonitor.sessionNumber
        do {
            try await apiClient.authChangePassword(currentPassword: current, newPassword: new)
        } catch APIError.unauthorized {
            // The follow-up question is only asked of the sign-in the first request was made under.
            guard session == syncMonitor.sessionNumber else { throw ChangePasswordFailure.thisSignInEnded }
            do {
                _ = try await apiClient.authMe()
                throw ChangePasswordFailure.wrongCurrentPassword
            } catch APIError.unauthorized {
                throw ChangePasswordFailure.thisSignInEnded
            }
        }
    }

    // MARK: Picture

    /// Chooses the picture source. `nil` means no choice, which shows initials.
    public func chooseAvatarService(_ service: String?) async throws {
        try await apiClient.authUpdateAvatarService(service)
        await refreshCurrentUser()
    }

    /// Sends one picture (already checked by `AvatarPhotoPreparer`).
    public func uploadAvatarPhoto(data: Data, mimeType: String) async throws {
        try await apiClient.avatarUpload(imageData: data, mimeType: mimeType)
        await refreshCurrentUser()
    }

    /// Removes my stored photo.
    public func removeAvatarPhoto() async throws {
        try await apiClient.avatarDelete()
        await refreshCurrentUser()
    }

    /// The full address of the person's stored photo, or nil when there is none. Only a path on this site's own
    /// `/avatar?id=` address is accepted, so a changed answer can never point the app at another host.
    public func avatarPhotoURL(for user: AuthUser) -> URL? {
        guard AvatarServiceList.effectiveKey(user.avatarService) == "upload",
              let path = user.avatarPhotoUrl, path.hasPrefix("/avatar?id=") else { return nil }
        return URL(string: path, relativeTo: apiClient.environment.baseURL)?.absoluteURL
    }

    /// Whether this server lets people change their account details from the app (it knows the account
    /// features). Saving may still be paused: see `savingToAccountsIsPaused`.
    public var offersProfileScreens: Bool { offersAccountScreens }

    /// True only when the server said saving to accounts is paused here.
    public var savingToAccountsIsPaused: Bool { appStatus?.accountWrites == false }

    private static func merged(_ user: AuthUser, keepingFrom old: AuthUser?) -> AuthUser {
        guard user.hasPassword == nil, let old else { return user }
        return AuthUser(
            id: user.id, username: user.username, displayName: user.displayName, role: user.role,
            avatarService: user.avatarService, email: user.email, emailVerified: user.emailVerified,
            avatarPhotoUrl: user.avatarPhotoUrl, hasPassword: old.hasPassword
        )
    }
}
