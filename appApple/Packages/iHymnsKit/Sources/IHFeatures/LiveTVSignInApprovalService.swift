// LiveTVSignInApprovalService.swift
// IHFeatures
//
// ELI5: The real connection behind the phone's "approve this TV" sheet: it uses the phone's own
// account sign-in, nothing else.
//
// DETAILED: S2 (#2334). `signedInName()` is `nil` when this phone is signed out. The calls go
// through `AppRootViewModel.apiClient`, which attaches this phone's own bearer token; no token
// is read, copied or sent anywhere else by this file.
import Foundation
import IHAPI

@MainActor
struct LiveTVSignInApprovalService: TVSignInApprovalService {
    let rootViewModel: AppRootViewModel

    func signedInName() async -> String? {
        guard await rootViewModel.isSignedInNow() else { return nil }
        if rootViewModel.currentUser == nil { await rootViewModel.refreshCurrentUser() }
        return rootViewModel.currentUser?.displayName ?? "your account"
    }

    func lookup(userCode: String) async throws -> DeviceCodeLookup {
        try await rootViewModel.apiClient.authDeviceCodeLookup(userCode: userCode)
    }

    func decide(userCode: String, approve: Bool) async throws -> DeviceCodeDecisionResult {
        try await rootViewModel.apiClient.authDeviceCodeDecide(userCode: userCode, approve: approve)
    }
}
