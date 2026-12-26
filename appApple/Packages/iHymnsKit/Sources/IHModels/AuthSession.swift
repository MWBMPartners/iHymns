// AuthSession.swift
// IHModels
//
// ELI5: What the server hands back the moment you sign in successfully —
// the login pass itself (the "token"), plus who you are.
//
// DETAILED: Mirrors `AuthResponse` in `appWeb/public_html/api-docs.yaml`
// and the literal `sendJson([...])` call in `api.php`'s `case 'auth_login'`
// handler (#1398): `{"token": "<64-hex>", "user": {"id", "username",
// "display_name", "role", "avatar_service"}}`. This is ALSO the exact shape
// strategy §1.6's future `auth_apple` (Sign in with Apple) endpoint is
// designed to return ("mint a standard 30-day tblApiTokens token — response
// identical to auth_login") — so this one DTO already covers that Phase-1
// addition too; no second "SIWA session" type will be needed.
import Foundation

/// The response body of a successful `auth_login` call (and, later,
/// `auth_apple`): a 30-day bearer token plus the signed-in user's public
/// profile.
///
/// ELI5: "Here's your login pass, and here's who you are."
public struct AuthSession: Sendable, Hashable, Codable {
    /// 64-character hex bearer token, valid 30 days from issuance — the
    /// exact value `IHAuth.SessionController` persists to the Keychain and
    /// `APIClient.updateBearerToken(_:)` attaches to every subsequent
    /// authenticated request.
    public let token: String

    /// The signed-in user's public profile, as returned inline with the
    /// token (no separate `auth_me` round-trip needed right after login).
    public let user: AuthUser

    /// #2300 W10: true when this sign-in just cancelled a waiting 30-day deletion, so the app can say
    /// "Your deletion was cancelled". Absent from the answer almost always, which reads as false.
    public let deletionCancelled: Bool

    public init(token: String, user: AuthUser, deletionCancelled: Bool = false) {
        self.token = token
        self.user = user
        self.deletionCancelled = deletionCancelled
    }

    private enum CodingKeys: String, CodingKey {
        case token
        case user
        case deletionCancelled = "deletion_cancelled"
    }

    public init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        token = try c.decode(String.self, forKey: .token)
        user = try c.decode(AuthUser.self, forKey: .user)
        deletionCancelled = try c.decodeIfPresent(Bool.self, forKey: .deletionCancelled) ?? false
    }

    public func encode(to encoder: Encoder) throws {
        var c = encoder.container(keyedBy: CodingKeys.self)
        try c.encode(token, forKey: .token)
        try c.encode(user, forKey: .user)
        if deletionCancelled { try c.encode(true, forKey: .deletionCancelled) }
    }
}

/// The signed-in user's public profile, as embedded in `AuthSession`.
///
/// ELI5: Your account's public name tag — who you are, and what you're
/// allowed to do.
///
/// DETAILED: A deliberately SMALLER shape than `api-docs.yaml`'s full
/// `User`/`UserWithEmail` schemas — this file models only the fields
/// `auth_login`'s handler actually emits today (`id`/`username`/
/// `display_name`/`role`/`avatar_service`, the last being the #616 avatar-
/// service field the YAML doc doesn't list at all). A richer profile DTO
/// (email, preferences, ...) is a separate Phase-1 concern fed by
/// `?action=auth_me`, not this login-response shape.
public struct AuthUser: Sendable, Hashable, Codable, Identifiable {
    public let id: Int
    public let username: String
    public let displayName: String

    /// `"user" | "editor" | "admin" | "global_admin"` — open `String`
    /// (never an `enum`) for the same reason every other open-vocabulary
    /// field in this package is a `String`: a new server-side role must
    /// never sink decoding of an otherwise-valid login response.
    public let role: String

    /// The user's chosen avatar provider (#616), or `nil` when unset/on a
    /// pre-#616 deployment that doesn't emit the key at all.
    public let avatarService: String?

    /// #2300 W2: the account's email address. Sent by `auth_update_profile` and, where the server
    /// includes it, `auth_me`; `nil` when absent.
    public let email: String?

    /// False until the link sent to the current address has been opened; `nil` when the server did not say.
    public let emailVerified: Bool?

    /// #2300 A3: the address of the stored profile picture (a path on the site), present only while the
    /// choice is "upload" and a photo exists. An "upload" choice with no address means the photo was taken
    /// down (by an administrator) or never finished, and the person shows as their initials.
    public let avatarPhotoUrl: String?

    /// #2300 A3: whether the account has a password at all (`auth_me` sends it). `nil` when the server did
    /// not say. An account made only through Apple has none, so the "password" proof is not offered.
    public let hasPassword: Bool?

    public init(
        id: Int, username: String, displayName: String, role: String, avatarService: String? = nil,
        email: String? = nil, emailVerified: Bool? = nil, avatarPhotoUrl: String? = nil, hasPassword: Bool? = nil
    ) {
        self.avatarPhotoUrl = avatarPhotoUrl
        self.hasPassword = hasPassword
        self.email = email
        self.emailVerified = emailVerified
        self.id = id
        self.username = username
        self.displayName = displayName
        self.role = role
        self.avatarService = avatarService
    }

    private enum CodingKeys: String, CodingKey {
        case id
        case username
        case displayName = "display_name"
        case role
        case avatarService = "avatar_service"
        case email
        case emailVerified = "email_verified"
        case avatarPhotoUrl = "avatar_photo_url"
        case hasPassword = "has_password"
    }
}
