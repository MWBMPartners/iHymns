// AuthDeviceCodeApproveEndpoints.swift
// IHAPI
//
// ELI5: The phone's three calls for "approve a TV's sign-in": "is this code real and still
// waiting?", "yes, sign it in" and "no".
//
// DETAILED: S2 (#2334), plan `docs/plans/apple-tv-programme.md` section S2. Server side:
// `auth_device_code_link_lookup` (GET, signed in), `auth_device_code_approve` and
// `auth_device_code_deny` (POST, signed in) in `api.php`. All three use the PHONE'S OWN
// sign-in (`requiresAuth`); the TV's token is made by the server and reaches the TV through
// its poll, so no token ever travels through this file or over the phone-to-TV link.
// A look-up that finds nothing answers 200 with `ok:false` ("opaque": no such code, already
// answered and expired all read the same); approve and deny answer 404 for the same cases.
// The three share one rate-limit budget on the server (10 tries in 10 minutes per account).
import Foundation

/// What the look-up found.
public enum DeviceCodeLookup: Sendable, Equatable {
    /// The code is real and waiting; `expiresIn` seconds are left.
    case found(userCode: String, expiresIn: Int)
    /// No waiting code with that value on this site (wrong site/channel, expired or answered).
    case notFound
}

/// What an approve or deny did.
public enum DeviceCodeDecisionResult: Sendable, Equatable {
    case done
    /// The code is no longer waiting (answered, expired, or never existed here).
    case notActive
}

extension Endpoint {
    /// `?action=auth_device_code_link_lookup&user_code=...`: is this code waiting? Needs sign-in.
    static func authDeviceCodeLinkLookup(userCode: String) -> Endpoint {
        Endpoint(
            action: "auth_device_code_link_lookup",
            queryItems: [(name: "user_code", value: userCode)],
            requiresAuth: true, capturesRefusalReason: true
        )
    }

    /// `?action=auth_device_code_approve` (or `_deny`): answers the code with the caller's own sign-in.
    static func authDeviceCodeDecision(userCode: String, approve: Bool) throws -> Endpoint {
        let body = try JSONEncoder().encode(DeviceCodeDecisionBody(userCode: userCode))
        return Endpoint(
            action: approve ? "auth_device_code_approve" : "auth_device_code_deny",
            requiresAuth: true, httpMethod: "POST", httpBody: body, capturesRefusalReason: true
        )
    }
}

private struct DeviceCodeDecisionBody: Encodable {
    let userCode: String
    private enum CodingKeys: String, CodingKey { case userCode = "user_code" }
}

extension APIClient {
    /// Asks whether `userCode` is a real, waiting TV sign-in code on this site.
    public func authDeviceCodeLookup(userCode: String) async throws -> DeviceCodeLookup {
        let data = try await performOnce(.authDeviceCodeLinkLookup(userCode: userCode))
        return try Self.decodeDeviceCodeLookup(from: data)
    }

    /// Approves (`approve: true`) or denies the code with the phone's own sign-in. A POST: never retried.
    public func authDeviceCodeDecide(userCode: String, approve: Bool) async throws -> DeviceCodeDecisionResult {
        do {
            _ = try await performOnce(try Endpoint.authDeviceCodeDecision(userCode: userCode, approve: approve))
            return .done
        } catch let error as APIError {
            if case .server(let status, _) = error, status == 404 { return .notActive }
            throw error
        }
    }

    /// Reads the look-up answer: `{ok:true,userCode,expiresIn}` or `{ok:false,error:"not_found"}`.
    nonisolated public static func decodeDeviceCodeLookup(from data: Data) throws -> DeviceCodeLookup {
        struct Envelope: Decodable {
            let ok: Bool
            let userCode: String?
            let expiresIn: Int?
        }
        guard let e = try? JSONDecoder().decode(Envelope.self, from: data) else { throw APIError.decoding }
        guard e.ok else { return .notFound }
        guard let code = e.userCode, !code.isEmpty else { throw APIError.decoding }
        return .found(userCode: code, expiresIn: max(0, e.expiresIn ?? 0))
    }
}
