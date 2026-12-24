// AuthDeviceCodeDecoding.swift
// IHAPI
//
// ELI5: Turns the server's answers to "give me a code" and "is it approved?" into Swift values.
//
// DETAILED: S1 (#2333). Decoders follow `AuthDecoding.swift`: a `nonisolated static` function per
// shape, testable with no network. The poll's refusals come back as `APIError.server(status: 400,
// message: <reason word>)`; `DeviceCodePollRefusal` names the words the server uses. A 503 (not
// switched on at this site) classifies as `.maintenance`, which the sign-in model shows as
// "not available here".
import Foundation
import IHModels

/// What the server hands out to start a TV sign-in.
///
/// ELI5: A short code to show, the web address to type it at, and a secret to poll with.
public struct DeviceCodeGrant: Sendable, Equatable, CustomStringConvertible, CustomDebugStringConvertible {
    /// The secret the TV polls with. Kept in memory only: never shown, stored or logged.
    public let deviceCode: String
    /// The short code a person types or sees on the TV, like `ABCD-EFGH`.
    public let userCode: String
    /// The web address the SERVER says to use (so the channel is always right).
    public let verificationUri: String
    /// The same address with the code filled in; this is what the QR picture holds.
    public let verificationUriComplete: String?
    /// Seconds until the codes stop working.
    public let expiresIn: Int
    /// The least number of seconds between polls.
    public let interval: Int

    public init(
        deviceCode: String, userCode: String, verificationUri: String,
        verificationUriComplete: String?, expiresIn: Int, interval: Int
    ) {
        self.deviceCode = deviceCode
        self.userCode = userCode
        self.verificationUri = verificationUri
        self.verificationUriComplete = verificationUriComplete
        self.expiresIn = expiresIn
        self.interval = interval
    }

    // Printing this value, in a log line or the debugger, must never reveal the secret or the code.
    public var description: String { "DeviceCodeGrant(redacted)" }
    public var debugDescription: String { description }
}

/// The reason words the server puts on a poll that is not ready (each is also the RFC 8628 `error` code).
public enum DeviceCodePollRefusal: String, Sendable {
    case authorizationPending = "authorization_pending"
    case slowDown = "slow_down"
    case accessDenied = "access_denied"
    case expiredToken = "expired_token"
    case invalidRequest = "invalid_request"

    /// The word on an error, if it is one of ours. Judged by status 400 plus the word, never a sentence.
    public init?(_ error: APIError) {
        guard case .server(let status, let message) = error, status == 400, let message,
              let known = DeviceCodePollRefusal(rawValue: message) else { return nil }
        self = known
    }
}

extension APIClient {
    /// Asks for a code to show. Throws `.maintenance` when the site has not switched TV sign-in on
    /// (503), `.rateLimited` after too many tries, or `.offline`.
    public func authDeviceCodeRequest() async throws -> DeviceCodeGrant {
        let data = try await performOnce(.authDeviceCodeRequest)
        return try Self.decodeDeviceCodeGrant(from: data)
    }

    /// Asks whether the code was approved. On approval returns the new sign-in. Otherwise throws
    /// `APIError.server(status: 400, message: <reason word>)` (see `DeviceCodePollRefusal`),
    /// `.maintenance` (503), `.rateLimited` or `.offline`.
    public func authDeviceCodePoll(deviceCode: String, device: DeviceSignInDetails?) async throws -> AuthSession {
        let data = try await performOnce(try Endpoint.authDeviceCodePoll(deviceCode: deviceCode, device: device))
        return try Self.decodeAuthSession(from: data)
    }

    /// Decodes a code request answer. The three strings must be non-empty.
    nonisolated public static func decodeDeviceCodeGrant(from data: Data) throws -> DeviceCodeGrant {
        struct Envelope: Decodable {
            let deviceCode: String
            let userCode: String
            let verificationUri: String
            let verificationUriComplete: String?
            let expiresIn: Int?
            let interval: Int?
            private enum CodingKeys: String, CodingKey {
                case deviceCode = "device_code"
                case userCode = "user_code"
                case verificationUri = "verification_uri"
                case verificationUriComplete = "verification_uri_complete"
                case expiresIn = "expires_in"
                case interval
            }
        }
        do {
            let e = try JSONDecoder().decode(Envelope.self, from: data)
            guard !e.deviceCode.isEmpty, !e.userCode.isEmpty, !e.verificationUri.isEmpty else { throw APIError.decoding }
            return DeviceCodeGrant(
                deviceCode: e.deviceCode, userCode: e.userCode, verificationUri: e.verificationUri,
                verificationUriComplete: e.verificationUriComplete,
                expiresIn: max(1, e.expiresIn ?? 300), interval: max(1, e.interval ?? 5)
            )
        } catch {
            throw APIError.decoding
        }
    }
}
