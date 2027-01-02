// AuthEndpoints.swift
// IHAPI
//
// ELI5: The recipe cards for "sign in," "sign out," "who am I," and "email
// me a login code" — the `Auth` group of the typed endpoint catalogue
// strategy §1.5 promises alongside `Catalog` (see `CatalogEndpoints.swift`).
//
// DETAILED: The first two POST endpoints this catalogue needed (#1398) were
// `auth_login`/`auth_logout` — every #1397 catalogue read was a bodyless
// GET. This file (native login/account UI task, completing #1398's noted
// gap) adds three more, all verified against the LIVE
// `appWeb/public_html/api.php` handlers (not just `api-docs.yaml`, which
// agrees) on 2026-07-07:
//   - `auth_me` (GET, `requiresAuth: true`) — `case 'auth_me'`, used both by
//     `SessionController.restoreFromStorage()` (validating a Keychain token
//     is still live before trusting it) and `AppRootViewModel`'s signed-in
//     identity display (`AccountView`).
//   - `auth_email_login_request` (POST, no auth) — `case
//     'auth_email_login_request'`, sends a magic link + 6-digit code to an
//     email address. Always 200s (even for an unknown email, to prevent
//     enumeration — `api.php`'s own comment).
//   - `auth_email_login_verify` (POST, no auth) — `case
//     'auth_email_login_verify'`, exchanges EITHER a magic-link token OR an
//     email+code pair for a bearer token, same `AuthResponse` shape as
//     `auth_login`. This client only ever sends the email+code form (see
//     `Endpoint.authEmailLoginVerify(email:code:)`'s own doc comment for
//     why the magic-link token form, while modelled here for completeness,
//     has no UI entry point yet).
//
// #1477 UPDATE — in-app account deletion (App Review §5.1.1(v)) adds
// `account_delete` (POST, `requiresAuth: true`) — `case 'account_delete'`,
// verified against the LIVE handler on 2026-07-10. The re-auth barrier it
// enforces accepts EITHER a `password` OR an `email_code` in the JSON body
// (a SIWA `identityToken`+`nonce` form and a degenerate-account-only
// `confirm: "DELETE"` form also exist server-side but are deliberately NOT
// modelled here — this app has no Sign in with Apple entry point yet, and
// `confirm` only ever applies to an account with no password, no email, and
// no Apple link, which cannot exist through any signup path this client
// drives). `AccountDeleteReauth` below models exactly the two forms the
// client sends.
import Foundation
import IHModels

extension Endpoint {
    /// `?action=auth_login` — POST username/password, returns a 30-day
    /// bearer token + the signed-in user's public profile (`AuthSession`).
    ///
    /// - Parameter captchaToken: The solved CAPTCHA token, when the `login`
    ///   form is gated (#947/#340 native scaffold,
    ///   `.claude/captcha-native-and-outage-plan.md` §2.3-4) — `nil` on
    ///   every dormant/ungated install, the default, so every EXISTING call
    ///   site keeps compiling and (per `Encodable`'s `encodeIfPresent` for
    ///   `Optional` stored properties, `AuthLoginRequestBody`'s own doc
    ///   comment below) sends a request body BYTE-IDENTICAL to before this
    ///   parameter existed.
    /// - Parameter device: This install's details (install id, `"apple"`, a
    ///   generic device name, the app version), added in PR 3b (I2b, #2180)
    ///   so the server can give this device its own sign-in row. `nil` by
    ///   default: the four keys are then left out and the body is
    ///   byte-identical to before.
    /// - Throws: Only if `JSONEncoder` itself somehow fails encoding two
    ///   plain `String` fields (practically unreachable — no dates, no
    ///   non-conforming floats — but `Endpoint`'s factory surfaces `throws`
    ///   rather than force-trying, matching this package's general "no
    ///   silent force-unwraps of anything except developer-authored
    ///   literals" posture).
    static func authLogin(
        username: String,
        password: String,
        captchaToken: String? = nil,
        device: DeviceSignInDetails? = nil
    ) throws -> Endpoint {
        let body = try JSONEncoder().encode(
            AuthLoginRequestBody(username: username, password: password, captchaToken: captchaToken, device: device)
        )
        return Endpoint(action: "auth_login", httpMethod: "POST", httpBody: body, optionalAuth: false)
    }

    /// `?action=auth_logout` — revokes the CURRENTLY-ATTACHED bearer token
    /// server-side. `requiresAuth: true` is what makes `APIClient` attach
    /// that token as the `Authorization` header in the first place; the
    /// server identifies (and deletes) the exact `tblApiTokens` row from it.
    static let authLogout = Endpoint(action: "auth_logout", requiresAuth: true, httpMethod: "POST")

    /// `?action=auth_me` — the currently-authenticated user's profile.
    /// `requiresAuth: true`; a bad/expired/revoked token 401s.
    ///
    /// ELI5: "Who am I signed in as, right now?"
    static let authMe = Endpoint(action: "auth_me", requiresAuth: true)

    /// `?action=auth_email_login_request` — POST an email address; the
    /// server sends a magic link + 6-digit code (always 200s, to prevent
    /// email enumeration — see this file's header). No auth required (the
    /// whole point is signing in without one yet).
    ///
    /// - Parameter captchaToken: The solved CAPTCHA token, when the
    ///   `email_login` form is gated — see `authLogin(username:password:captchaToken:)`'s
    ///   matching doc comment above for the full "nil default, byte-identical
    ///   body when omitted" contract. NEVER plumbed onto
    ///   `authEmailLoginVerify` below — that endpoint is not a
    ///   `captchaFormKeys()` entry (the code was already spent requesting
    ///   it), so no `captchaToken` parameter exists on either of its two
    ///   overloads.
    /// - Throws: Only if `JSONEncoder` fails (see `authLogin` above).
    static func authEmailLoginRequest(email: String, captchaToken: String? = nil) throws -> Endpoint {
        let body = try JSONEncoder().encode(AuthEmailLoginRequestBody(email: email, captchaToken: captchaToken))
        return Endpoint(action: "auth_email_login_request", httpMethod: "POST", httpBody: body, optionalAuth: false)
    }

    /// `?action=auth_email_login_verify` (email + 6-digit code mode) —
    /// exchanges the code emailed by `authEmailLoginRequest(email:)` for a
    /// bearer token, same `AuthResponse` shape `auth_login` returns. No auth
    /// required. `device`: see `authLogin`'s matching parameter (PR 3b, I2b).
    ///
    /// - Throws: Only if `JSONEncoder` fails (see `authLogin` above).
    static func authEmailLoginVerify(email: String, code: String, device: DeviceSignInDetails? = nil) throws -> Endpoint {
        let body = try JSONEncoder().encode(AuthEmailLoginVerifyRequestBody(email: email, code: code, token: nil, device: device))
        return Endpoint(action: "auth_email_login_verify", httpMethod: "POST", httpBody: body, optionalAuth: false)
    }

    /// `?action=auth_email_login_verify` (magic-link token mode) — modelled
    /// here for completeness/future use, but **not wired to any UI yet**:
    /// consuming a magic-link tap requires this app to actually receive the
    /// `https://ihymns.app/login?token=…` Universal Link and hand it to this
    /// call, which needs strategy §1.7's `DeepLinkRouter`/Associated Domains
    /// wiring — real, but genuinely out of scope for this task (no deep-link
    /// handler exists anywhere in `IHAppSupport`/the app shells yet, and
    /// faking a "paste your magic link token" text field would be exactly
    /// the kind of faked surface this task's brief says not to build). The
    /// email+code path above (`authEmailLoginVerify(email:code:)`) is fully
    /// wired and IS `LoginView`'s "sign in with email code" option.
    ///
    /// - Throws: Only if `JSONEncoder` fails (see `authLogin` above).
    static func authEmailLoginVerify(token: String) throws -> Endpoint {
        let body = try JSONEncoder().encode(AuthEmailLoginVerifyRequestBody(email: nil, code: nil, token: token, device: nil))
        return Endpoint(action: "auth_email_login_verify", httpMethod: "POST", httpBody: body, optionalAuth: false)
    }

    /// `?action=account_delete` — POSTs one re-authentication credential
    /// (`reauth`) and, once the server verifies it, permanently deletes the
    /// CURRENTLY-authenticated account. `requiresAuth: true` (the bearer
    /// token identifies WHICH account; `reauth` is the SECOND, independent
    /// proof this file's header explains).
    ///
    /// - Throws: Only if `JSONEncoder` fails (see `authLogin` above).
    static func accountDelete(reauth: AccountDeleteReauth) throws -> Endpoint {
        let body = try JSONEncoder().encode(AccountDeleteRequestBody(reauth: reauth))
        return Endpoint(action: "account_delete", requiresAuth: true, httpMethod: "POST", httpBody: body)
    }
}

/// Which re-authentication credential a `?action=account_delete` call
/// carries — the client sends EXACTLY ONE of these two forms (this file's
/// header explains why the server's other two accepted forms, SIWA and the
/// degenerate-account `confirm`, are out of scope for this app today).
///
/// ELI5: "Prove it's really you" — either with your password, or with a
/// one-time code emailed to you.
public enum AccountDeleteReauth: Sendable, Equatable {
    case password(String)
    case emailCode(String)
}

/// The exact wire shape `account_delete`'s JSON body expects — one of
/// `{password}` or `{email_code}`, mirroring `AuthEmailLoginVerifyRequestBody`
/// above's "absent key, never a literal `null`" convention (`api.php`'s
/// `_accountDeleteReauth` reads each key with `?? null`, so an omitted key
/// and an explicit `null` are handled identically server-side, but omitting
/// it is the established convention in this file).
private struct AccountDeleteRequestBody: Encodable {
    let password: String?
    let emailCode: String?

    init(reauth: AccountDeleteReauth) {
        switch reauth {
        case .password(let value):
            self.password = value
            self.emailCode = nil
        case .emailCode(let value):
            self.password = nil
            self.emailCode = value
        }
    }

    private enum CodingKeys: String, CodingKey {
        case password
        case emailCode = "email_code"
    }
}

/// The exact wire shape `auth_login`'s JSON body expects — a private
/// implementation detail of `Endpoint.authLogin(username:password:captchaToken:)`
/// above, never constructed anywhere else. `captchaToken` maps to
/// `captcha_token` — `IHYMNS_CAPTCHA_BODY_KEY` (`includes/captcha.php:81`),
/// the SAME body key `js/modules/captcha-widget.js`'s `CAPTCHA_BODY_KEY`
/// mirrors client-side. `Optional` + `JSONEncoder`'s default
/// `encodeIfPresent` behaviour means a `nil` token is OMITTED from the JSON
/// entirely (never encoded as a literal `null`) — the established
/// "absent key, never a literal null" convention this file's header
/// documents for `AuthEmailLoginVerifyRequestBody` below, applied here too.
private struct AuthLoginRequestBody: Encodable {
    let username: String
    let password: String
    let captchaToken: String?
    // The four device keys (PR 3b, I2b): all `nil` when no `device` was given,
    // so they are then left out of the JSON entirely.
    let deviceInstallId: String?
    let platform: String?
    let deviceName: String?
    let appVersion: String?

    init(username: String, password: String, captchaToken: String?, device: DeviceSignInDetails?) {
        self.username = username
        self.password = password
        self.captchaToken = captchaToken
        self.deviceInstallId = device?.installId
        self.platform = device?.platform
        self.deviceName = device?.deviceName
        self.appVersion = device?.appVersion
    }

    private enum CodingKeys: String, CodingKey {
        case username
        case password
        case captchaToken = "captcha_token"
        case deviceInstallId
        case platform
        case deviceName
        case appVersion
    }
}

/// The exact wire shape `auth_email_login_request`'s JSON body expects
/// (`{"email": "…", "captcha_token": "…"}` when gated). `captchaToken`:
/// same `captcha_token` key + `nil`-omits-the-key contract as
/// `AuthLoginRequestBody` above.
private struct AuthEmailLoginRequestBody: Encodable {
    let email: String
    let captchaToken: String?

    private enum CodingKeys: String, CodingKey {
        case email
        case captchaToken = "captcha_token"
    }
}

/// The exact wire shape `auth_email_login_verify`'s JSON body expects — one
/// of `{token}` or `{email, code}`, per that endpoint's two verification
/// modes (this file's header). `Optional` fields simply encode as an absent
/// key (`JSONEncoder`'s default), never a literal `null`, matching
/// `api.php`'s own `trim($body['token'] ?? '')`-style "absent key is fine"
/// reads.
private struct AuthEmailLoginVerifyRequestBody: Encodable {
    let email: String?
    let code: String?
    let token: String?
    // The four device keys (PR 3b, I2b): left out when no `device` was given.
    let deviceInstallId: String?
    let platform: String?
    let deviceName: String?
    let appVersion: String?

    init(email: String?, code: String?, token: String?, device: DeviceSignInDetails?) {
        self.email = email
        self.code = code
        self.token = token
        self.deviceInstallId = device?.installId
        self.platform = device?.platform
        self.deviceName = device?.deviceName
        self.appVersion = device?.appVersion
    }
}
