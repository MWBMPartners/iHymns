// AuthDeviceCodeEndpoints.swift
// IHAPI
//
// ELI5: The two recipe cards for "sign this TV in with a code": "give me a code to
// show" and "has anyone approved it yet?".
//
// DETAILED: S1 (#2333), plan `docs/plans/apple-tv-programme.md` section S1. Server side:
// `auth_device_code_request` and `auth_device_code_poll` in `api.php` (RFC 8628, the
// "type this code on your phone" flow). Both are POSTs with no sign-in, so they go
// through `performOnce` (never the retrying GET path: a retried poll could lose the one
// reply that carries the token). Both set `capturesRefusalReason`: the server answers a
// poll that is not ready with 400 and a flat machine `reason` word equal to the RFC
// `error` code, and the app branches on status plus that word, never on a sentence
// (rule #35). The long device code travels only in the poll body and is never logged.
import Foundation

extension Endpoint {
    /// `?action=auth_device_code_request`: ask the server for a pairing code. No body, no sign-in.
    static let authDeviceCodeRequest = Endpoint(
        action: "auth_device_code_request", httpMethod: "POST", capturesRefusalReason: true, optionalAuth: false
    )

    /// `?action=auth_device_code_poll`: ask whether the person has approved. `device` adds this
    /// install's id, platform, a generic name and the app version, so signing in again from the
    /// same TV replaces its earlier sign-in and the devices list says "Apple TV".
    static func authDeviceCodePoll(deviceCode: String, device: DeviceSignInDetails?) throws -> Endpoint {
        let body = try JSONEncoder().encode(DeviceCodePollRequestBody(deviceCode: deviceCode, device: device))
        return Endpoint(action: "auth_device_code_poll", httpMethod: "POST", httpBody: body, capturesRefusalReason: true, optionalAuth: false)
    }
}

/// The poll's JSON body. `device_code` is the RFC's key; the four device keys are the same ones
/// every other sign-in sends and are left out when `device` is `nil`.
private struct DeviceCodePollRequestBody: Encodable {
    let deviceCode: String
    let deviceInstallId: String?
    let platform: String?
    let deviceName: String?
    let appVersion: String?

    init(deviceCode: String, device: DeviceSignInDetails?) {
        self.deviceCode = deviceCode
        self.deviceInstallId = device?.installId
        self.platform = device?.platform
        self.deviceName = device?.deviceName
        self.appVersion = device?.appVersion
    }

    private enum CodingKeys: String, CodingKey {
        case deviceCode = "device_code"
        case deviceInstallId
        case platform
        case deviceName
        case appVersion
    }
}
