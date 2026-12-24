// LiveDeviceCodeService.swift
// IHAuth
//
// ELI5: The real connection for TV sign-in: it asks the server and adds this TV's name tag
// (install id, "Apple TV", app version) to each "approved yet?" question.
//
// DETAILED: S1 (#2333). The install id comes from the same place every other sign-in gets it
// (`SessionController.currentDeviceDetails()`), so signing in again from this TV replaces its
// earlier sign-in only. It is `nil` in plain mode, in which case the extra fields are left out.
import Foundation
import IHAPI
import IHModels

/// `DeviceCodeSignInService` backed by the real `APIClient`.
public struct LiveDeviceCodeService: DeviceCodeSignInService {
    private let apiClient: APIClient
    private let sessionController: SessionController

    public init(apiClient: APIClient, sessionController: SessionController) {
        self.apiClient = apiClient
        self.sessionController = sessionController
    }

    public func requestCode() async throws -> DeviceCodeGrant {
        try await apiClient.authDeviceCodeRequest()
    }

    public func poll(deviceCode: String) async throws -> AuthSession {
        let device = await sessionController.currentDeviceDetails()
        return try await apiClient.authDeviceCodePoll(deviceCode: deviceCode, device: device)
    }
}

extension SessionController {
    /// Signs in with a finished sign-in answer (a username and a token), through the SAME path every
    /// manual sign-in takes: the token is saved to this device's own not-synced store, "signed out
    /// here" is cleared, and the app is told. Never touches the older apps' shared item.
    public func signIn(session: AuthSession) async throws {
        try await signIn(token: session.token, userId: session.user.id)
    }
}
