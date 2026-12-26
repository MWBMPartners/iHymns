// AccountReason.swift
// IHAPI
//
// ELI5: When the server says "no" to an account request it gives a short
// code word (the "reason"). This file lists those words once, and turns a
// failed call into "which status, which word" so screens can react to the
// word and never to the server's sentence.
//
// DETAILED: #2300 phase A1, rule #35 (HTTP status plus machine `reason` word),
// rule #56. The raw values equal the server's words in `api.php` and
// `api-docs.yaml` (checked by `tests/test-apple-account-api-contract.js`).
// Only account-action endpoints set `Endpoint.capturesAuthReasons`, so only
// they carry a word on 401, 429 and 503. A refusal with no word arrives as the
// ordinary `APIError` case and `AccountRefusal.reason` is nil.
import Foundation

/// Every reason word an account action can answer with.
public enum AccountReason: String, Sendable, CaseIterable {
    // Sign-up and sign-in
    case emailRequired = "email_required"
    case captchaRequired = "captcha_required"
    // Profile and password
    case reauthRequired = "reauth_required"
    case wrongPassword = "wrong_password"
    case wrongEmailCode = "wrong_email_code"
    case emailInUse = "email_in_use"
    case invalidEmail = "invalid_email"
    case lastSignInMethod = "last_sign_in_method"
    case rateLimited = "rate_limited"
    // Saving paused on this site
    case accountWritesOffHere = "account_writes_off_here"
    // Deleting the account
    case recentAccountHelp = "recent_account_help"
    case graceUnavailable = "grace_unavailable"
    case invalidWhen = "invalid_when"
    case tryAgain = "try_again"
    // Picture
    case noPhoto = "no_photo"
    case photoMissing = "photo_missing"
    case photoEmpty = "photo_empty"
    case photoTooLarge = "photo_too_large"
    case photoDimensions = "photo_dimensions"
    case photoType = "photo_type"
    case photoInvalid = "photo_invalid"
    case photoUnavailable = "photo_unavailable"
    // Data download
    case accountExportUnavailable = "account_export_unavailable"
    // Set lists
    case versionNotFound = "version_not_found"
    case setlistGone = "setlist_gone"
    case versionsUnavailable = "versions_unavailable"
    case deletedNotFound = "deleted_not_found"
    case setlistLive = "setlist_live"
    // History
    case invalidSongId = "invalid_song_id"
    case invalidRequest = "invalid_request"
    case historyUnavailable = "history_unavailable"
    case historyPauseUnavailable = "history_pause_unavailable"
    // Public profile
    case handleTooShort = "handle_too_short"
    case handleTooLong = "handle_too_long"
    case handleInvalid = "handle_invalid"
    case handleReserved = "handle_reserved"
    case handleRequired = "handle_required"
    case handleTaken = "handle_taken"
    case handleIsUsername = "handle_is_username"
    case notAvailable = "not_available"
    case notFound = "not_found"
}

/// A failed account call, as "which status, which word".
///
/// ELI5: What went wrong, in a form a screen can act on.
public struct AccountRefusal: Sendable, Equatable {
    /// The HTTP status. `nil` when the call never reached the server.
    public let status: Int?
    /// The reason word, when the server sent a word the app knows. `nil` for no word or an unknown one.
    public let reason: AccountReason?
    /// The raw word, kept so an unknown word is still visible to logs and tests (never shown to people).
    public let rawReason: String?

    public init(status: Int?, reason: AccountReason?, rawReason: String? = nil) {
        self.status = status
        self.reason = reason
        self.rawReason = rawReason ?? reason?.rawValue
    }

    /// Reads a thrown error. Anything that is not an `APIError` has no status.
    public init(_ error: Error) {
        guard let api = error as? APIError else {
            self.init(status: nil, reason: nil)
            return
        }
        switch api {
        case .server(let status, let message):
            self.init(status: status, reason: message.flatMap(AccountReason.init(rawValue:)), rawReason: message)
        case .unauthorized:
            self.init(status: 401, reason: nil)
        case .rateLimited:
            self.init(status: 429, reason: nil)
        case .accountLocked:
            self.init(status: 423, reason: nil)
        case .maintenance:
            self.init(status: 503, reason: nil)
        case .captchaRequired:
            self.init(status: 403, reason: .captchaRequired)
        case .offline, .decoding, .notSignedIn:
            self.init(status: nil, reason: nil)
        }
    }

    /// True when this is exactly `status` carrying `reason`.
    public func matches(_ status: Int, _ reason: AccountReason) -> Bool {
        self.status == status && self.reason == reason
    }

    /// Saving to accounts is paused on this site. Keep the change on the device and show the paused banner.
    public var isSavingPaused: Bool { matches(409, .accountWritesOffHere) }
}
