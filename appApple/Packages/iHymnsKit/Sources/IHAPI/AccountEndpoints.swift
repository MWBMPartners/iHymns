// AccountEndpoints.swift
// IHAPI
//
// ELI5: The recipe cards for the account calls the website already has and
// the app does not yet: sign up, forgot password, change my details, my
// picture, my devices, deleting my account, and so on.
//
// DETAILED: #2300 phase A1 (plan Part 4). Request shapes are taken from
// `api-docs.yaml` and `api.php` (read 2026-12-25). Every one sets
// `capturesAuthReasons` so a refusal arrives as status PLUS machine `reason`
// word (rule #35) even on 401, 429 and 503 (`AccountReason`,
// `AccountRefusal`). Calls that change a person's saved data are refused with
// 409 `account_writes_off_here` while an admin has paused saving; callers keep
// the change on the device and show the paused banner.
// The app never opens the website for any of this (D-036).
import Foundation
import IHModels

extension Endpoint {
    // MARK: Sign-up and password

    /// `auth_register`: make an account. `email` is required by the server for a person's own sign-up
    /// (`email_required` otherwise). The device details ride along so the new sign-in belongs to this device.
    static func authRegister(
        username: String,
        password: String,
        displayName: String?,
        email: String?,
        captchaToken: String? = nil,
        device: DeviceSignInDetails? = nil
    ) throws -> Endpoint {
        let body = try JSONEncoder().encode(
            RegisterBody(
                username: username, password: password, displayName: displayName, email: email,
                captchaToken: captchaToken, device: device
            )
        )
        return Endpoint(action: "auth_register", httpMethod: "POST", httpBody: body, optionalAuth: false, capturesAuthReasons: true)
    }

    /// `auth_forgot_password`: email a reset link. Always answers 200 with the same words so nobody can
    /// find out whether an account exists.
    static func authForgotPassword(usernameOrEmail: String, captchaToken: String? = nil) throws -> Endpoint {
        let body = try JSONEncoder().encode(ForgotPasswordBody(username: usernameOrEmail, captchaToken: captchaToken))
        return Endpoint(action: "auth_forgot_password", httpMethod: "POST", httpBody: body, optionalAuth: false, capturesAuthReasons: true)
    }

    /// `auth_change_password`. The server ends every OTHER sign-in and keeps this one.
    static func authChangePassword(currentPassword: String, newPassword: String) throws -> Endpoint {
        let body = try JSONEncoder().encode(ChangePasswordBody(currentPassword: currentPassword, newPassword: newPassword))
        return Endpoint(action: "auth_change_password", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    // MARK: Profile and picture

    /// `auth_update_profile`: display name always; `email` only to change the address, which then needs
    /// ONE proof (`password`, or an Apple proof, or an emailed code).
    static func authUpdateProfile(
        displayName: String,
        email: String? = nil,
        proof: AccountProof? = nil
    ) throws -> Endpoint {
        let body = try JSONEncoder().encode(UpdateProfileBody(displayName: displayName, email: email, proof: proof))
        return Endpoint(action: "auth_update_profile", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    /// `auth_update_avatar_service`. `nil` means "no choice" (initials).
    static func authUpdateAvatarService(_ service: String?) throws -> Endpoint {
        let body = try JSONEncoder().encode(AvatarServiceBody(avatarService: service))
        return Endpoint(action: "auth_update_avatar_service", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    /// `avatar_upload`: one picture (JPEG, PNG or WebP, up to 5 MB) in a multipart field named `photo`.
    static func avatarUpload(imageData: Data, mimeType: String, boundary: String = "ihymns-" + UUID().uuidString) -> Endpoint {
        let ext = mimeType == "image/png" ? "png" : (mimeType == "image/webp" ? "webp" : "jpg")
        var body = Data()
        body.append(Data("--\(boundary)\r\n".utf8))
        body.append(Data("Content-Disposition: form-data; name=\"photo\"; filename=\"photo.\(ext)\"\r\n".utf8))
        body.append(Data("Content-Type: \(mimeType)\r\n\r\n".utf8))
        body.append(imageData)
        body.append(Data("\r\n--\(boundary)--\r\n".utf8))
        return Endpoint(
            action: "avatar_upload", requiresAuth: true, httpMethod: "POST", httpBody: body,
            capturesAuthReasons: true, contentType: "multipart/form-data; boundary=\(boundary)"
        )
    }

    /// `avatar_delete`: remove my stored photo.
    static let avatarDelete = Endpoint(action: "avatar_delete", requiresAuth: true, httpMethod: "POST", capturesAuthReasons: true)

    // MARK: My data and deleting the account

    /// `account_export`: everything the site holds about me, as one JSON file. Not the usual envelope.
    static let accountExport = Endpoint(action: "account_export", requiresAuth: true, httpMethod: "POST", capturesAuthReasons: true)

    /// `account_delete` with `when`. `.now` leaves `when` out (the server reads that as now). Exactly one
    /// proof is needed. A `confirm: "DELETE"` is sent by the screen once the person has typed the word.
    static func accountDelete(proof: AccountProof, when: AccountDeleteWhen, confirm: Bool = true) throws -> Endpoint {
        let body = try JSONEncoder().encode(AccountDeleteWhenBody(proof: proof, when: when == .grace ? when.rawValue : nil, confirm: confirm ? "DELETE" : nil))
        return Endpoint(action: "account_delete", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    // MARK: Devices

    static let devicesList = Endpoint(action: "devices_list", requiresAuth: true, capturesAuthReasons: true)

    static func deviceSignout(id: String) throws -> Endpoint {
        let body = try JSONEncoder().encode(DeviceIdBody(id: id, name: nil))
        return Endpoint(action: "device_signout", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    /// `device_rename`. An empty name clears the custom name.
    static func deviceRename(id: String, name: String) throws -> Endpoint {
        let body = try JSONEncoder().encode(DeviceIdBody(id: id, name: name))
        return Endpoint(action: "device_rename", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    // MARK: My song requests

    static let mySongRequests = Endpoint(action: "my_song_requests", requiresAuth: true, capturesAuthReasons: true)

    /// `my_song_requests_seen`. No ids means all of mine.
    static func mySongRequestsSeen(ids: [Int] = []) throws -> Endpoint {
        let body = try JSONEncoder().encode(SeenBody(ids: ids.isEmpty ? nil : Array(ids.prefix(200))))
        return Endpoint(action: "my_song_requests_seen", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    // MARK: Set lists: recently deleted and earlier versions

    static let setlistsDeleted = Endpoint(action: "setlists_deleted", requiresAuth: true, capturesAuthReasons: true)

    static func setlistRestore(setlistId: String) throws -> Endpoint {
        let body = try JSONEncoder().encode(SetlistIdBody(setlistId: setlistId))
        return Endpoint(action: "setlist_restore", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    static func setlistDeleteForever(setlistId: String) throws -> Endpoint {
        let body = try JSONEncoder().encode(SetlistIdBody(setlistId: setlistId))
        return Endpoint(action: "setlist_delete_forever", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    static func setlistVersions(setlistId: String) -> Endpoint {
        Endpoint(action: "setlist_versions", queryItems: [(name: "setlistId", value: setlistId)], requiresAuth: true, capturesAuthReasons: true)
    }

    static func setlistVersionRestore(setlistId: String, versionId: Int) throws -> Endpoint {
        let body = try JSONEncoder().encode(VersionRestoreBody(setlistId: setlistId, versionId: versionId))
        return Endpoint(action: "setlist_version_restore", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    // MARK: History

    static func songHistoryRemove(songId: SongID) throws -> Endpoint {
        let body = try JSONEncoder().encode(SongHistoryRemoveBody(songId: songId.rawValue))
        return Endpoint(action: "song_history_remove", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    /// `song_history_clear`: take my name off every past view (the views stay as anonymous counts).
    static let songHistoryClear = Endpoint(action: "song_history_clear", requiresAuth: true, httpMethod: "POST", capturesAuthReasons: true)

    static func songHistoryPause(paused: Bool) throws -> Endpoint {
        let body = try JSONEncoder().encode(PauseBody(paused: paused))
        return Endpoint(action: "song_history_pause", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }

    // MARK: Public profile

    /// `public_profile` with a handle: anybody may read it, signed in or not.
    static func publicProfile(handle: String) -> Endpoint {
        Endpoint(action: "public_profile", queryItems: [(name: "handle", value: handle)], optionalAuth: true, capturesAuthReasons: true)
    }

    /// `public_profile` without a handle: my own settings.
    static let publicProfileSettings = Endpoint(action: "public_profile", requiresAuth: true, capturesAuthReasons: true)

    static func publicProfileUpdate(_ update: PublicProfileUpdate) throws -> Endpoint {
        let body = try JSONEncoder().encode(update)
        return Endpoint(action: "public_profile_update", requiresAuth: true, httpMethod: "POST", httpBody: body, capturesAuthReasons: true)
    }
}

/// Which proof of identity goes with a sensitive change. The server wants exactly one.
public enum AccountProof: Sendable, Equatable {
    case password(String)
    case emailCode(String)
    /// A fresh Sign in with Apple proof for accounts linked to Apple.
    case apple(identityToken: String, nonce: String, authorizationCode: String?)
}

/// What to change on my public page. Every key is optional; a key left out is left alone.
public struct PublicProfileUpdate: Sendable, Equatable, Encodable {
    public var handle: String?
    public var isPublic: Bool?
    public var acceptUsername: Bool?
    public var shareIds: [String]?

    public init(handle: String? = nil, isPublic: Bool? = nil, acceptUsername: Bool? = nil, shareIds: [String]? = nil) {
        self.handle = handle
        self.isPublic = isPublic
        self.acceptUsername = acceptUsername
        self.shareIds = shareIds
    }
}

// MARK: - Request bodies

private struct RegisterBody: Encodable {
    let username: String
    let password: String
    let displayName: String?
    let email: String?
    let captchaToken: String?
    let deviceInstallId: String?
    let platform: String?
    let deviceName: String?
    let appVersion: String?

    init(username: String, password: String, displayName: String?, email: String?, captchaToken: String?, device: DeviceSignInDetails?) {
        self.username = username
        self.password = password
        self.displayName = displayName
        self.email = email
        self.captchaToken = captchaToken
        self.deviceInstallId = device?.installId
        self.platform = device?.platform
        self.deviceName = device?.deviceName
        self.appVersion = device?.appVersion
    }

    private enum CodingKeys: String, CodingKey {
        case username, password, email, platform, deviceName, appVersion, deviceInstallId
        case displayName = "display_name"
        case captchaToken = "captcha_token"
    }
}

private struct ForgotPasswordBody: Encodable {
    let username: String
    let captchaToken: String?
    private enum CodingKeys: String, CodingKey { case username; case captchaToken = "captcha_token" }
}

private struct ChangePasswordBody: Encodable {
    let currentPassword: String
    let newPassword: String
    private enum CodingKeys: String, CodingKey {
        case currentPassword = "current_password"
        case newPassword = "new_password"
    }
}

private struct UpdateProfileBody: Encodable {
    let displayName: String
    let email: String?
    let password: String?
    let identityToken: String?
    let nonce: String?
    let authorizationCode: String?
    let emailCode: String?

    init(displayName: String, email: String?, proof: AccountProof?) {
        self.displayName = displayName
        self.email = email
        switch proof {
        case .password(let value)?:
            password = value; identityToken = nil; nonce = nil; authorizationCode = nil; emailCode = nil
        case .emailCode(let value)?:
            password = nil; identityToken = nil; nonce = nil; authorizationCode = nil; emailCode = value
        case .apple(let token, let nonce, let code)?:
            password = nil; identityToken = token; self.nonce = nonce; authorizationCode = code; emailCode = nil
        case nil:
            password = nil; identityToken = nil; nonce = nil; authorizationCode = nil; emailCode = nil
        }
    }

    private enum CodingKeys: String, CodingKey {
        case email, password, identityToken, nonce, authorizationCode
        case displayName = "display_name"
        case emailCode = "email_code"
    }
}

private struct AvatarServiceBody: Encodable {
    let avatarService: String?
    private enum CodingKeys: String, CodingKey { case avatarService = "avatar_service" }

    /// `null` is meaningful here (no choice), so it is written out rather than left out.
    func encode(to encoder: Encoder) throws {
        var c = encoder.container(keyedBy: CodingKeys.self)
        if let avatarService { try c.encode(avatarService, forKey: .avatarService) } else { try c.encodeNil(forKey: .avatarService) }
    }
}

private struct AccountDeleteWhenBody: Encodable {
    let password: String?
    let identityToken: String?
    let nonce: String?
    let authorizationCode: String?
    let emailCode: String?
    let confirm: String?
    let when: String?

    init(proof: AccountProof, when: String?, confirm: String?) {
        self.when = when
        self.confirm = confirm
        switch proof {
        case .password(let value):
            password = value; identityToken = nil; nonce = nil; authorizationCode = nil; emailCode = nil
        case .emailCode(let value):
            password = nil; identityToken = nil; nonce = nil; authorizationCode = nil; emailCode = value
        case .apple(let token, let nonce, let code):
            password = nil; identityToken = token; self.nonce = nonce; authorizationCode = code; emailCode = nil
        }
    }

    private enum CodingKeys: String, CodingKey {
        case password, identityToken, nonce, authorizationCode, confirm, when
        case emailCode = "email_code"
    }
}

private struct DeviceIdBody: Encodable {
    let id: String
    let name: String?
}

private struct SeenBody: Encodable { let ids: [Int]? }

private struct SetlistIdBody: Encodable { let setlistId: String }

private struct VersionRestoreBody: Encodable {
    let setlistId: String
    let versionId: Int
}

private struct SongHistoryRemoveBody: Encodable {
    let songId: String
    private enum CodingKeys: String, CodingKey { case songId = "song_id" }
}

private struct PauseBody: Encodable { let paused: Bool }
