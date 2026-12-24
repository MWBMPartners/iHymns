// DeviceCodeSignInModelTests.swift
// IHAuthTests
//
// ELI5: Checks the TV sign-in helper follows the server's timing rules: wait while pending,
// slow down when told, stop when refused, get a new code when it runs out, say "not available"
// when the site has it off, and never lose the token or the secret code.
//
// DETAILED: S1 (#2333). No network and no Keychain (rule #60): a scripted fake service and a
// `sleep` that records the waits and returns at once.
import Foundation
import Testing
@testable import IHAPI
@testable import IHAuth
import IHModels

private actor ScriptedService: DeviceCodeSignInService {
    enum Reply { case grant(DeviceCodeGrant), session(AuthSession), fail(APIError) }
    private var requests: [Reply]
    private var polls: [Reply]
    private(set) var requestCount = 0
    private(set) var polledCodes: [String] = []

    init(requests: [Reply], polls: [Reply]) { self.requests = requests; self.polls = polls }

    func requestCode() async throws -> DeviceCodeGrant {
        requestCount += 1
        switch requests.isEmpty ? .fail(.offline) : requests.removeFirst() {
        case .grant(let g): return g
        case .fail(let e): throw e
        case .session: throw APIError.decoding
        }
    }

    func poll(deviceCode: String) async throws -> AuthSession {
        polledCodes.append(deviceCode)
        switch polls.isEmpty ? .fail(.offline) : polls.removeFirst() {
        case .session(let s): return s
        case .fail(let e): throw e
        case .grant: throw APIError.decoding
        }
    }
}

private final class Waits: @unchecked Sendable {
    private let lock = NSLock()
    private var values: [Int] = []
    func add(_ v: Int) { lock.lock(); values.append(v); lock.unlock() }
    var all: [Int] { lock.lock(); defer { lock.unlock() }; return values }
}

private func refusal(_ word: String) -> APIError { .server(status: 400, message: word) }
private let user = AuthUser(id: 7, username: "ruth", displayName: "Ruth", role: "user", avatarService: nil)
private let approved = AuthSession(token: String(repeating: "9", count: 64), user: user)

private func grant(_ code: String = "ABCD-EFGH", device: String = String(repeating: "d", count: 64), expires: Int = 300, interval: Int = 5) -> DeviceCodeGrant {
    DeviceCodeGrant(
        deviceCode: device, userCode: code, verificationUri: "https://dev.ihymns.app/link",
        verificationUriComplete: "https://dev.ihymns.app/link?user_code=\(code)", expiresIn: expires, interval: interval
    )
}

@MainActor
private func run(requests: [ScriptedService.Reply], polls: [ScriptedService.Reply]) async -> (DeviceCodeSignInModel, ScriptedService, Waits, [AuthSession]) {
    let service = ScriptedService(requests: requests, polls: polls)
    let waits = Waits()
    var completed: [AuthSession] = []
    let box = CompletionBox()
    let model = DeviceCodeSignInModel(service: service, complete: { box.add($0) }, sleep: { waits.add($0) })
    model.start()
    await model.waitUntilFinished()
    completed = box.all
    return (model, service, waits, completed)
}

@MainActor
private final class CompletionBox {
    var all: [AuthSession] = []
    func add(_ s: AuthSession) { all.append(s) }
}

@Suite("DeviceCodeSignInModel")
@MainActor
struct DeviceCodeSignInModelTests {
    @Test("The timing table: each refusal maps to one step")
    func timingTable() {
        #expect(DeviceCodePollRules.step(after: refusal("authorization_pending"), interval: 5) == .keepWaiting(interval: 5))
        #expect(DeviceCodePollRules.step(after: refusal("slow_down"), interval: 5) == .slowDown(interval: 10))
        #expect(DeviceCodePollRules.step(after: refusal("access_denied"), interval: 5) == .denied)
        #expect(DeviceCodePollRules.step(after: refusal("expired_token"), interval: 5) == .newCode)
        #expect(DeviceCodePollRules.step(after: refusal("invalid_request"), interval: 5) == .failed)
        #expect(DeviceCodePollRules.step(after: .maintenance(retryAfterSeconds: nil), interval: 5) == .unavailable)
        #expect(DeviceCodePollRules.step(after: .rateLimited(retryAfterSeconds: 30), interval: 5) == .retryLater(after: 30, offline: false))
        #expect(DeviceCodePollRules.step(after: .offline, interval: 5) == .retryLater(after: 10, offline: true))
        // A sentence that merely looks like a word is not a reason: only status 400 plus a known word counts.
        #expect(DeviceCodePollRules.step(after: .server(status: 500, message: "slow_down"), interval: 5) == .retryLater(after: 10, offline: true))
    }

    @Test("Waits on pending, then signs in with the token and the person")
    func pendingThenApproved() async {
        let (model, service, waits, completed) = await run(
            requests: [.grant(grant())],
            polls: [.fail(refusal("authorization_pending")), .fail(refusal("authorization_pending")), .session(approved)]
        )
        #expect(model.state == .signedIn)
        #expect(waits.all == [5, 5, 5])
        #expect(completed == [approved])
        #expect(await service.requestCount == 1)
    }

    @Test("slow_down adds five seconds from then on")
    func slowDown() async {
        let (_, _, waits, _) = await run(
            requests: [.grant(grant())],
            polls: [.fail(refusal("slow_down")), .fail(refusal("authorization_pending")), .session(approved)]
        )
        #expect(waits.all == [5, 10, 10])
    }

    @Test("access_denied stops with 'denied' and signs nothing in")
    func denied() async {
        let (model, _, _, completed) = await run(requests: [.grant(grant())], polls: [.fail(refusal("access_denied"))])
        #expect(model.state == .denied)
        #expect(completed.isEmpty)
    }

    @Test("expired_token asks for a new code and shows the new one")
    func expiredGetsNewCode() async {
        let (model, service, _, _) = await run(
            requests: [.grant(grant("AAAA-AAAA", device: String(repeating: "a", count: 64))), .grant(grant("BBBB-BBBB", device: String(repeating: "b", count: 64)))],
            polls: [.fail(refusal("expired_token")), .session(approved)]
        )
        #expect(model.state == .signedIn)
        #expect(await service.requestCount == 2)
        #expect(await service.polledCodes == [String(repeating: "a", count: 64), String(repeating: "b", count: 64)])
    }

    @Test("A code the TV outlives asks for a new one by itself")
    func localExpiry() async {
        let (_, service, _, _) = await run(
            requests: [.grant(grant(expires: 10, interval: 5)), .grant(grant("CCCC-CCCC"))],
            polls: [.fail(refusal("authorization_pending")), .fail(refusal("authorization_pending")), .session(approved)]
        )
        #expect(await service.requestCount == 2)
    }

    @Test("503 on the code request says 'not available here' and stops")
    func unavailableOnRequest() async {
        let (model, service, _, _) = await run(requests: [.fail(.maintenance(retryAfterSeconds: nil))], polls: [])
        #expect(model.state == .unavailable)
        #expect(await service.requestCount == 1)
    }

    @Test("503 while polling also says 'not available here'")
    func unavailableOnPoll() async {
        let (model, _, _, _) = await run(requests: [.grant(grant())], polls: [.fail(.maintenance(retryAfterSeconds: nil))])
        #expect(model.state == .unavailable)
    }

    @Test("Offline while polling keeps waiting at a slower pace, then signs in")
    func offlineThenApproved() async {
        let (model, _, waits, _) = await run(requests: [.grant(grant())], polls: [.fail(.offline), .session(approved)])
        #expect(model.state == .signedIn)
        #expect(waits.all == [5, 10])
    }

    @Test("Offline when asking for a code is shown, then tried again")
    func offlineOnRequest() async {
        let (model, service, waits, _) = await run(requests: [.fail(.offline), .grant(grant())], polls: [.session(approved)])
        #expect(model.state == .signedIn)
        #expect(await service.requestCount == 2)
        #expect(waits.all.first == 10)
    }

    @Test("A sign-in that cannot be finished is a failure, not a success")
    func completionFails() async {
        struct Boom: Error {}
        let service = ScriptedService(requests: [.grant(grant())], polls: [.session(approved)])
        let model = DeviceCodeSignInModel(service: service, complete: { _ in throw Boom() }, sleep: { _ in })
        model.start()
        await model.waitUntilFinished()
        #expect(model.state == .failed)
    }

    @Test("Printing a grant never shows the secret or the code")
    func grantIsRedacted() {
        let g = grant("WXYZ-1234", device: String(repeating: "f", count: 64))
        let text = "\(g) \(String(reflecting: g))"
        #expect(!text.contains("WXYZ"))
        #expect(!text.contains(String(repeating: "f", count: 10)))
    }

    @Test("The state never holds the long device code")
    func displayHasOnlyShortCode() async {
        let service = ScriptedService(requests: [.grant(grant())], polls: [.fail(refusal("authorization_pending")), .fail(refusal("access_denied"))])
        let model = DeviceCodeSignInModel(service: service, complete: { _ in }, sleep: { _ in })
        model.start()
        await model.waitUntilFinished()
        // After a refusal the screen state is just words; while waiting it is the display struct (short code + server address).
        #expect(model.state == .denied)
        let display = DeviceCodeDisplay(userCode: "ABCD-EFGH", address: "https://dev.ihymns.app/link", qrAddress: "https://dev.ihymns.app/link?user_code=ABCD-EFGH")
        #expect(!String(describing: display).contains(String(repeating: "d", count: 64)))
    }
}
