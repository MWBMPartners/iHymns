// AccountFormsTests.swift
// IHFeaturesTests
//
// ELI5: Checks the Create account and Forgot password logic: the on-device rules, the words shown for each
// refusal, and that making an account signs this device in through the session controller.
//
// DETAILED: #2300 phase A2. Same harness shape as `AppRootViewModelDeviceSignInTests` (faked transport,
// in-memory safes only; no Keychain, rule #60). Run only through
// `bash appApple/Scripts/swift-test-isolated.sh --filter AccountFormsTests`.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Account forms (A2)", .serialized)
struct AccountFormsTests {

    // MARK: rules

    @Test("username rules match the server's: 3 or more of a-z 0-9 _ - . after lower-casing")
    func usernameRules() {
        #expect(AccountFormRules.usernameProblem("Jane.Doe") == nil)
        #expect(AccountFormRules.usernameProblem("  ab ") != nil)
        #expect(AccountFormRules.usernameProblem("jane doe") != nil)
        #expect(AccountFormRules.usernameProblem("jané") != nil)
        #expect(AccountFormRules.normalisedUsername("  Jane ") == "jane")
    }

    @Test("password needs 8 to 128 characters")
    func passwordRules() {
        #expect(AccountFormRules.passwordProblem("1234567") != nil)
        #expect(AccountFormRules.passwordProblem("12345678") == nil)
        #expect(AccountFormRules.passwordProblem(String(repeating: "a", count: 128)) == nil)
        #expect(AccountFormRules.passwordProblem(String(repeating: "a", count: 129)) != nil)
    }

    @Test("email is required and must look like an address")
    func emailRules() {
        #expect(AccountFormRules.emailProblem("") != nil)
        #expect(AccountFormRules.emailProblem("jane") != nil)
        #expect(AccountFormRules.emailProblem("jane@x") != nil)
        #expect(AccountFormRules.emailProblem("jane@x.co") == nil)
        #expect(AccountFormRules.createAccountProblem(username: "jane", email: "", password: "12345678")?.contains("email") == true)
    }

    // MARK: messages (status plus reason word, never the sentence)

    @Test("sign-up refusals are worded from the status and reason word")
    func createAccountMessages() {
        let required = AccountFormMessages.createAccount(AccountRefusal(status: 400, reason: .emailRequired))
        #expect(required.contains("email address"))
        #expect(AccountFormMessages.createAccount(AccountRefusal(status: 403, reason: .captchaRequired)).contains("verification"))
        #expect(AccountFormMessages.createAccount(AccountRefusal(status: 403, reason: nil)).contains("switched off"))
        #expect(AccountFormMessages.createAccount(AccountRefusal(status: 409, reason: nil)).contains("already in use"))
        #expect(AccountFormMessages.createAccount(AccountRefusal(status: nil, reason: nil)).contains("offline"))
        #expect(AccountFormMessages.createAccount(AccountRefusal(status: 429, reason: nil)).contains("Too many"))
        #expect(AccountFormMessages.createAccount(AccountRefusal(status: 503, reason: nil)).contains("temporarily"))
    }

    @Test("a server sentence never reaches the screen")
    func serverSentenceIgnored() {
        let error = APIError.server(status: 400, message: "Please give an email address, so we can help if you forget your password.")
        let words = AccountFormMessages.createAccount(AccountRefusal(error))
        // The message is not a known reason word, so it is read as "400, no word".
        #expect(words == "Please check your username, email address and password, then try again.")
    }

    @Test("forgot password words")
    func forgotMessages() {
        #expect(AccountFormMessages.forgotPassword(AccountRefusal(status: 429, reason: nil)).contains("Too many"))
        #expect(AccountFormMessages.forgotPassword(AccountRefusal(status: 403, reason: .captchaRequired)).contains("verification"))
        #expect(AccountFormMessages.forgotPasswordAnswer.contains("a link is on its way"))
        #expect(AccountFormMessages.forgotPasswordExplanation.contains("web browser"))
    }

    // MARK: sign-in after joining (the one session controller)

    private actor MemoryStore: TokenStoring {
        private var value: String?
        init(_ value: String? = nil) { self.value = value }
        func save(_ token: String) async throws { value = token }
        func load() async throws -> String? { value }
        func delete() async throws { value = nil }
        func current() -> String? { value }
    }

    private struct NoLegacyToken: LegacyTokenReading {
        func load() async throws -> String? { nil }
    }

    private struct FixedIdentity: DeviceIdentityProviding {
        func installId() async throws -> String { "install-1234-abcd" }
    }

    private static func response(status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    private static func action(of request: URLRequest) -> String {
        (request.url?.query ?? "").split(separator: "&").first { $0.hasPrefix("action=") }.map { String($0.dropFirst("action=".count)) } ?? ""
    }

    private static let tokenHex = String(repeating: "ab", count: 32)

    @MainActor
    private func makeViewModel(store: MemoryStore) throws -> AppRootViewModel {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
        let support = DeviceSignInSupport(
            enrolKeyStore: MemoryStore(), legacyReader: NoLegacyToken(), deviceIdentity: FixedIdentity(),
            signInState: DeviceSignInState(store: MemoryStore())
        )
        let controller = SessionController(tokenStore: store, apiClient: apiClient, deviceSignIn: support)
        return AppRootViewModel(
            sessionController: controller, apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            setlistSyncStateStore: SetlistSyncStateStore(defaults: UserDefaults(suiteName: "ih-a2-\(UUID().uuidString)") ?? .standard)
        )
    }

    @Test("register sends this device's details, signs in through the controller and saves the token")
    func registerSignsIn() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let store = MemoryStore()
            let viewModel = try await makeViewModel(store: store)
            nonisolated(unsafe) var registerBody: [String: Any] = [:]
            MockURLProtocol.requestHandler = { request in
                switch Self.action(of: request) {
                case "auth_register":
                    if let body = request.httpBody ?? request.httpBodyStream.flatMap({ stream -> Data? in
                        stream.open(); defer { stream.close() }
                        var data = Data(); var buffer = [UInt8](repeating: 0, count: 1024)
                        while stream.hasBytesAvailable { let n = stream.read(&buffer, maxLength: 1024); if n <= 0 { break }; data.append(buffer, count: n) }
                        return data
                    }) {
                        registerBody = (try? JSONSerialization.jsonObject(with: body)) as? [String: Any] ?? [:]
                    }
                    return (Self.response(status: 201), Data(#"{"token":"\#(Self.tokenHex)","user":{"id":9,"username":"jane","display_name":"Jane","email":"j@x.co","role":"user"}}"#.utf8))
                case "auth_me":
                    return (Self.response(status: 200), Data(#"{"user":{"id":9,"username":"jane","display_name":"Jane","role":"user"}}"#.utf8))
                default:
                    return (Self.response(status: 200), Data("{}".utf8))
                }
            }
            try await viewModel.register(username: "jane", password: "12345678", displayName: "Jane", email: "j@x.co")

            #expect(await viewModel.sessionController.state.isSignedIn)
            #expect(await store.current() == Self.tokenHex)
            #expect(registerBody["email"] as? String == "j@x.co")
            #expect(registerBody["deviceInstallId"] as? String == "install-1234-abcd")
        }
    }

    @Test("a refused sign-up signs nobody in and saves nothing")
    func registerRefused() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let store = MemoryStore()
            let viewModel = try await makeViewModel(store: store)
            MockURLProtocol.requestHandler = { _ in
                (Self.response(status: 400), Data(#"{"error":"x","reason":"email_required"}"#.utf8))
            }
            do {
                try await viewModel.register(username: "jane", password: "12345678", displayName: nil, email: "j@x.co")
                Issue.record("expected a refusal")
            } catch {
                #expect(AccountRefusal(error).matches(400, .emailRequired))
            }
            #expect(await viewModel.sessionController.state == .signedOut)
            #expect(await store.current() == nil)
        }
    }
}
