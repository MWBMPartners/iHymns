// ApproveTVSignInModelTests.swift
// IHFeaturesTests
//
// ELI5: Checks the phone's "approve this TV" helper: it never approves by itself, "Not now" says no
// to the server, a code that has stopped waiting or belongs to another site says so, and a signed-out
// phone is asked to sign in first.
//
// DETAILED: S2 (#2334). A scripted fake service; no network, no Keychain (rule #60).
import Foundation
import Testing
@testable import IHAPI
@testable import IHFeatures
import IHLive

@MainActor
private final class ScriptedApproval: TVSignInApprovalService {
    var name: String? = "Ruth"
    var lookupReply: Result<DeviceCodeLookup, APIError> = .success(.found(userCode: "WXYZ-1234", expiresIn: 240))
    var decideReply: Result<DeviceCodeDecisionResult, APIError> = .success(.done)
    private(set) var lookups: [String] = []
    private(set) var decisions: [(code: String, approve: Bool)] = []

    func signedInName() async -> String? { name }
    func lookup(userCode: String) async throws -> DeviceCodeLookup {
        lookups.append(userCode)
        return try lookupReply.get()
    }
    func decide(userCode: String, approve: Bool) async throws -> DeviceCodeDecisionResult {
        decisions.append((userCode, approve))
        return try decideReply.get()
    }
}

@MainActor
@Suite("ApproveTVSignInModel (S2, #2334)")
struct ApproveTVSignInModelTests {
    private let request = TVSignInRequest(userCode: "WXYZ-1234", tvName: "Church Hall TV")

    private func make(_ service: ScriptedApproval) -> ApproveTVSignInModel {
        ApproveTVSignInModel(request: request, service: service)
    }

    @Test("Starting looks the code up and waits: it never approves or denies by itself")
    func neverAutoApproves() async {
        let service = ScriptedApproval()
        let model = make(service)
        await model.begin()
        #expect(model.state == .ready(accountName: "Ruth", secondsLeft: 240))
        #expect(service.lookups == ["WXYZ-1234"])
        #expect(service.decisions.isEmpty)
    }

    @Test("Approve sends an approval for exactly that code")
    func approve() async {
        let service = ScriptedApproval()
        let model = make(service)
        await model.begin()
        await model.approve()
        #expect(model.state == .approved)
        #expect(service.decisions.count == 1)
        #expect(service.decisions[0].code == "WXYZ-1234" && service.decisions[0].approve)
    }

    @Test("Not now tells the server no")
    func deny() async {
        let service = ScriptedApproval()
        let model = make(service)
        await model.begin()
        await model.notNow()
        #expect(model.state == .declined)
        #expect(service.decisions.count == 1 && !service.decisions[0].approve)
    }

    @Test("Approve and Not now do nothing before the code was found")
    func noDecisionBeforeReady() async {
        let service = ScriptedApproval()
        let model = make(service)
        await model.approve()
        await model.notNow()
        #expect(service.decisions.isEmpty)
        #expect(model.state == .checking)
    }

    @Test("A code with no time left reads as stopped waiting")
    func expiredAtLookup() async {
        let service = ScriptedApproval()
        service.lookupReply = .success(.found(userCode: "WXYZ-1234", expiresIn: 0))
        let model = make(service)
        await model.begin()
        #expect(model.state == .expired)
    }

    @Test("A code that stops waiting before the tap reads as stopped waiting")
    func expiredAtDecision() async {
        let service = ScriptedApproval()
        service.decideReply = .success(.notActive)
        let model = make(service)
        await model.begin()
        await model.approve()
        #expect(model.state == .expired)
    }

    @Test("A code this site does not know (another channel or version) is not found")
    func channelMismatch() async {
        let service = ScriptedApproval()
        service.lookupReply = .success(.notFound)
        let model = make(service)
        await model.begin()
        #expect(model.state == .notFound)
        #expect(ApproveTVSignInText.notFound.contains("different versions of iHymns"))
        await model.approve()
        #expect(service.decisions.isEmpty)
    }

    @Test("A signed-out phone is asked to sign in first and looks nothing up")
    func signedOut() async {
        let service = ScriptedApproval()
        service.name = nil
        let model = make(service)
        await model.begin()
        #expect(model.state == .signedOut)
        #expect(service.lookups.isEmpty && service.decisions.isEmpty)
        service.name = "Ruth"
        await model.begin()
        #expect(model.state == .ready(accountName: "Ruth", secondsLeft: 240))
    }

    @Test("A refused sign-in, no connection and too many tries each read their own way")
    func failures() async {
        #expect(ApproveTVSignInModel.state(for: .unauthorized) == .signedOut)
        #expect(ApproveTVSignInModel.state(for: .offline) == .offline)
        #expect(ApproveTVSignInModel.state(for: .rateLimited(retryAfterSeconds: 60)) == .rateLimited)
        #expect(ApproveTVSignInModel.state(for: .decoding) == .failed)
        let service = ScriptedApproval()
        service.decideReply = .failure(.offline)
        let model = make(service)
        await model.begin()
        await model.approve()
        #expect(model.state == .offline)
    }

    @Test("The question names the TV and the account and asks to check the code")
    func words() {
        #expect(ApproveTVSignInText.question(tvName: "Church Hall TV", accountName: "Ruth") == "Sign in Church Hall TV as Ruth?")
        #expect(ApproveTVSignInText.check(code: "WXYZ-1234") == "Check the TV shows WXYZ-1234.")
    }

    @Test("A repeat of the same code keeps the open sheet; a new code replaces it; a bad one is ignored")
    func pendingRequest() {
        let first = RemoteControlCoordinator.pendingSignIn(after: "WXYZ-1234", current: nil, tvName: "TV")
        #expect(first?.userCode == "WXYZ-1234")
        let same = RemoteControlCoordinator.pendingSignIn(after: "WXYZ-1234", current: first, tvName: "TV")
        #expect(same?.id == first?.id)
        let next = RemoteControlCoordinator.pendingSignIn(after: "ABCD-5678", current: first, tvName: "TV")
        #expect(next?.userCode == "ABCD-5678")
        #expect(RemoteControlCoordinator.pendingSignIn(after: "bad", current: first, tvName: "TV")?.userCode == "WXYZ-1234")
        #expect(RemoteControlCoordinator.pendingSignIn(after: "bad", current: nil, tvName: "TV") == nil)
    }

    @Test("The TV's button names the one trusted phone, else asks generally, else is hidden")
    func askButton() {
        #expect(TVRemoteControlCoordinator.askPhoneButtonTitle(trustedPhoneNames: []) == nil)
        #expect(TVRemoteControlCoordinator.askPhoneButtonTitle(trustedPhoneNames: ["Ruth’s iPhone"]) == "Ask Ruth’s iPhone")
        #expect(TVRemoteControlCoordinator.askPhoneButtonTitle(trustedPhoneNames: [nil]) == "Ask a paired phone")
        #expect(TVRemoteControlCoordinator.askPhoneButtonTitle(trustedPhoneNames: ["A", "B"]) == "Ask a paired phone")
    }
}
