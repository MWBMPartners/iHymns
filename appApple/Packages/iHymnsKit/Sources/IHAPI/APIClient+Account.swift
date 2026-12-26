// APIClient+Account.swift
// IHAPI
//
// ELI5: The "ask the server" methods for the account actions, plus the
// readers that turn each answer into a small Swift value.
//
// DETAILED: #2300 phase A1. Pair of `AccountEndpoints.swift`. A failed call
// throws `APIError`; wrap it in `AccountRefusal(error)` to get the status and
// the machine reason word (rule #35). Model types and calls only: the screens
// arrive in phases A2 to A7. A screen must check `AppStatus` first and hide
// anything the server does not offer.
import Foundation
import IHModels

extension APIClient {
    // MARK: Sign-up and password

    /// Makes an account and signs in. `email` is required by the server for a person's own sign-up.
    public func authRegister(
        username: String, password: String, displayName: String? = nil, email: String?,
        captchaToken: String? = nil, device: DeviceSignInDetails? = nil
    ) async throws -> AuthSession {
        let endpoint = try Endpoint.authRegister(
            username: username, password: password, displayName: displayName, email: email,
            captchaToken: captchaToken, device: device
        )
        return try Self.decodeAuthSession(from: try await performOnce(endpoint))
    }

    /// Emails a reset link. The same words come back whether or not the account exists; returns that message.
    public func authForgotPassword(usernameOrEmail: String, captchaToken: String? = nil) async throws -> String {
        let data = try await performOnce(try Endpoint.authForgotPassword(usernameOrEmail: usernameOrEmail, captchaToken: captchaToken))
        return Self.decodeMessage(from: data)
    }

    /// Changes the password. The server ends every other sign-in and keeps this one.
    public func authChangePassword(currentPassword: String, newPassword: String) async throws {
        _ = try await performOnce(try Endpoint.authChangePassword(currentPassword: currentPassword, newPassword: newPassword))
    }

    // MARK: Profile and picture

    /// Saves the display name, and the email address when `email` is given (which then needs `proof`).
    public func authUpdateProfile(displayName: String, email: String? = nil, proof: AccountProof? = nil) async throws -> AuthUser {
        let data = try await performOnce(try Endpoint.authUpdateProfile(displayName: displayName, email: email, proof: proof))
        return try Self.decodeProfileUpdate(from: data)
    }

    /// Chooses the picture source. `nil` means no choice, which shows initials.
    public func authUpdateAvatarService(_ service: String?) async throws {
        _ = try await performOnce(try Endpoint.authUpdateAvatarService(service))
    }

    /// Sends one picture (JPEG, PNG or WebP, up to 5 MB). Returns the picture choice the server now holds.
    @discardableResult
    public func avatarUpload(imageData: Data, mimeType: String) async throws -> String? {
        let data = try await performOnce(Endpoint.avatarUpload(imageData: imageData, mimeType: mimeType))
        return Self.decodeAvatarService(from: data)
    }

    /// Removes my stored photo. Returns the picture choice the server now holds.
    @discardableResult
    public func avatarDelete() async throws -> String? {
        Self.decodeAvatarService(from: try await performOnce(.avatarDelete))
    }

    // MARK: My data and deleting the account

    /// Downloads everything the site holds about me as the raw JSON file. The caller writes it to a
    /// temporary file for the share sheet or a save panel, and removes that file afterwards (phase A4).
    public func accountExport() async throws -> Data {
        try await performOnce(.accountExport)
    }

    /// Deletes the account now, or schedules the 30-day deletion. Offer `.grace` only when
    /// `AppStatus.accountDeletion` is true.
    public func accountDelete(proof: AccountProof, when: AccountDeleteWhen) async throws -> AccountDeletionResult {
        let data = try await performOnce(try Endpoint.accountDelete(proof: proof, when: when))
        return try Self.decodeAccountDeletion(from: data)
    }

    // MARK: Devices

    public func devicesList() async throws -> DevicesList {
        try Self.decodeDevicesList(from: try await performIdempotentGET(.devicesList))
    }

    public func deviceSignout(id: String) async throws {
        _ = try await performOnce(try Endpoint.deviceSignout(id: id))
    }

    /// Names a device. An empty name clears it. Returns the name the server kept (`nil` when cleared).
    @discardableResult
    public func deviceRename(id: String, name: String) async throws -> String? {
        let data = try await performOnce(try Endpoint.deviceRename(id: id, name: name))
        return Self.decodeDeviceName(from: data)
    }

    // MARK: My song requests

    public func mySongRequests() async throws -> [MySongRequest] {
        try Self.decodeMySongRequests(from: try await performIdempotentGET(.mySongRequests))
    }

    /// Clears the "Updated" dot. No ids means all of mine. Returns how many were marked.
    @discardableResult
    public func mySongRequestsSeen(ids: [Int] = []) async throws -> Int {
        let data = try await performOnce(try Endpoint.mySongRequestsSeen(ids: ids))
        return Self.decodeMarkedCount(from: data)
    }

    // MARK: Set lists: recently deleted and earlier versions

    public func setlistsDeleted() async throws -> DeletedSetlistsResult {
        try Self.decodeDeletedSetlists(from: try await performIdempotentGET(.setlistsDeleted))
    }

    /// Makes a NEW list (new id) from a deleted one.
    public func setlistRestore(setlistId: String) async throws -> RestoredSetlist {
        try Self.decodeRestoredSetlist(from: try await performOnce(try Endpoint.setlistRestore(setlistId: setlistId)))
    }

    /// Throws away every kept copy of one deleted list.
    @discardableResult
    public func setlistDeleteForever(setlistId: String) async throws -> Int {
        let data = try await performOnce(try Endpoint.setlistDeleteForever(setlistId: setlistId))
        return Self.decodeRemovedCount(from: data)
    }

    public func setlistVersions(setlistId: String) async throws -> SetlistVersionsResult {
        try Self.decodeSetlistVersions(from: try await performIdempotentGET(.setlistVersions(setlistId: setlistId)))
    }

    /// Puts an earlier copy back. The server saves the current copy first, so this can itself be undone.
    public func setlistVersionRestore(setlistId: String, versionId: Int) async throws {
        _ = try await performOnce(try Endpoint.setlistVersionRestore(setlistId: setlistId, versionId: versionId))
    }

    // MARK: History

    /// Takes one song off my viewing history on every device. Returns how many views were unlinked.
    @discardableResult
    public func songHistoryRemove(songId: SongID) async throws -> Int {
        let data = try await performOnce(try Endpoint.songHistoryRemove(songId: songId))
        return Self.decodeRemovedCount(from: data)
    }

    /// Takes my name off every past view on every device. Returns how many views were unlinked.
    @discardableResult
    public func songHistoryClear() async throws -> Int {
        let data = try await performOnce(.songHistoryClear)
        return Self.decodeClearedCount(from: data)
    }

    /// Pauses or resumes my viewing history. Returns the state the server holds.
    @discardableResult
    public func songHistoryPause(paused: Bool) async throws -> Bool {
        let data = try await performOnce(try Endpoint.songHistoryPause(paused: paused))
        return Self.decodePaused(from: data) ?? paused
    }

    // MARK: Public profile

    public func publicProfile(handle: String) async throws -> PublicProfile {
        try Self.decodePublicProfile(from: try await performIdempotentGET(.publicProfile(handle: handle)))
    }

    public func publicProfileSettings() async throws -> PublicProfileSettings {
        try Self.decodePublicProfileSettings(from: try await performIdempotentGET(.publicProfileSettings))
    }

    public func publicProfileUpdate(_ update: PublicProfileUpdate) async throws -> PublicProfileSettings {
        let data = try await performOnce(try Endpoint.publicProfileUpdate(update))
        return try Self.decodePublicProfileState(from: data)
    }
}
