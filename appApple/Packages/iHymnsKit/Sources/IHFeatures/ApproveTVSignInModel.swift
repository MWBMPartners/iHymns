// ApproveTVSignInModel.swift
// IHFeatures
//
// ELI5: The phone's "Sign in <TV> as <you>?" helper. It checks the code the TV showed is real
// and still waiting, then waits for the person to tap Approve or Not now. It never approves by
// itself.
//
// DETAILED: S2 (#2334), plan `docs/plans/apple-tv-programme.md` section S2, decision D-044.
//  - The TV sent only its short on-screen code (`IHRPMessage.signInRequest`). The phone looks it
//    up (`auth_device_code_link_lookup`) with its OWN sign-in and, on a tap, calls
//    `auth_device_code_approve` or `auth_device_code_deny` the same way. The TV's own token is
//    made by the server and reaches the TV through its poll: no token travels here.
//  - Approval happens ONLY inside `approve()`, which the sheet calls only from a button's
//    action. Nothing in `begin()`, a timer or a state change approves (guard:
//    `tests/test-apple-remote-protocol.js`).
//  - "Not now" answers `auth_device_code_deny`, so the TV stops waiting and says so at once.
//    Swiping the sheet away does NOT deny: the code simply runs out on the TV's own screen.
//  - Phone signed out: `.signedOut` (the sheet offers sign-in first, then `begin()` runs again).
//  - Code not found: `.notFound`, worded as a different-versions/different-site problem (the
//    server answers every "no such waiting code" the same way, so that is all it can say).
// The short code is never written to a log.
import Foundation
import IHAPI
import Observation

/// The TV's request, as the phone holds it.
public struct TVSignInRequest: Identifiable, Equatable, Sendable {
    public let id = UUID()
    public let userCode: String
    public let tvName: String

    public init(userCode: String, tvName: String) {
        self.userCode = userCode
        self.tvName = tvName
    }

    public static func == (lhs: TVSignInRequest, rhs: TVSignInRequest) -> Bool {
        lhs.userCode == rhs.userCode && lhs.tvName == rhs.tvName
    }
}

/// What the helper needs from the phone and the server. The live one uses the app's own sign-in;
/// tests pass a script.
@MainActor
public protocol TVSignInApprovalService {
    /// The signed-in person's display name, or `nil` when this phone is signed out.
    func signedInName() async -> String?
    func lookup(userCode: String) async throws -> DeviceCodeLookup
    func decide(userCode: String, approve: Bool) async throws -> DeviceCodeDecisionResult
}

/// Where the approval is.
public enum ApproveTVSignInState: Equatable, Sendable {
    case checking
    /// This phone is signed out; sign in first.
    case signedOut
    /// Real and waiting; show the question.
    case ready(accountName: String, secondsLeft: Int)
    case working
    case approved
    case declined
    /// No waiting code like that on this site.
    case notFound
    /// The code stopped waiting before the tap (answered elsewhere, or timed out).
    case expired
    case offline
    case rateLimited
    case failed
}

@MainActor
@Observable
public final class ApproveTVSignInModel {
    public let request: TVSignInRequest
    public private(set) var state: ApproveTVSignInState = .checking

    @ObservationIgnored private let service: any TVSignInApprovalService
    @ObservationIgnored private var accountName = ""

    public init(request: TVSignInRequest, service: any TVSignInApprovalService) {
        self.request = request
        self.service = service
    }

    /// Checks the sign-in and the code. Safe to run again (after the person signs in, or "Try again").
    public func begin() async {
        state = .checking
        guard let name = await service.signedInName() else {
            state = .signedOut
            return
        }
        accountName = name
        do {
            switch try await service.lookup(userCode: request.userCode) {
            case .found(_, let expiresIn):
                state = expiresIn > 0 ? .ready(accountName: name, secondsLeft: expiresIn) : .expired
            case .notFound:
                state = .notFound
            }
        } catch let error as APIError {
            state = Self.state(for: error)
        } catch {
            state = .failed
        }
    }

    /// The Approve button's action, and nothing else calls this. Only works from `.ready`.
    public func approve() async { await decide(approve: true) }

    /// The "Not now" button's action: tells the server no, so the TV stops waiting. Only from `.ready`.
    public func notNow() async { await decide(approve: false) }

    private func decide(approve: Bool) async {
        guard case .ready = state else { return }
        state = .working
        do {
            switch try await service.decide(userCode: request.userCode, approve: approve) {
            case .done: state = approve ? .approved : .declined
            case .notActive: state = .expired
            }
        } catch let error as APIError {
            state = Self.state(for: error)
        } catch {
            state = .failed
        }
    }

    /// How a failed call reads. A 401 means this phone's sign-in ran out: ask to sign in again.
    nonisolated static func state(for error: APIError) -> ApproveTVSignInState {
        switch error {
        case .unauthorized: return .signedOut
        case .offline: return .offline
        case .rateLimited: return .rateLimited
        default: return .failed
        }
    }
}

/// The words on the sheet, in one place so they are plain tests.
public enum ApproveTVSignInText {
    public static func question(tvName: String, accountName: String) -> String {
        "Sign in \(tvName) as \(accountName)?"
    }
    public static func check(code: String) -> String {
        "Check the TV shows \(code)."
    }
    public static let notFound = "This phone and TV may be using different versions of iHymns. Check both are up to date, then ask the TV for a new code."
    public static let expired = "That code has stopped waiting. Ask the TV for a new one."
    public static let signedOut = "Sign in to iHymns on this phone first. Then you can approve the TV."
    public static let offline = "This phone can't reach iHymns right now. Check the connection and try again."
    public static let rateLimited = "Too many tries. Wait a few minutes, then try again."
    public static let failed = "That didn't work. Try again."
    public static let approved = "Done. The TV will sign in in a few seconds."
    public static let declined = "Okay. The TV was told no."
    public static let accountNote = "Anyone using the TV can open the songs your account allows."
}
