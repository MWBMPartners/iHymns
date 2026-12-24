// DeviceCodeSignInModel.swift
// IHAuth
//
// ELI5: The "sign this TV in with your phone" helper. It asks the server for a short code,
// shows it, then keeps asking "has it been approved yet?" at the pace the server sets. When
// someone approves it on their phone, the TV is signed in.
//
// DETAILED: S1 (#2333), plan `docs/plans/apple-tv-programme.md` section S1. Follows RFC 8628's
// polling rules exactly as `api.php` answers them (each refusal is a 400 with a flat `reason`
// word, judged by status plus word, never a sentence, rule #35):
//   - `authorization_pending`: keep waiting at the same pace.
//   - `slow_down`: wait five seconds longer between polls from now on.
//   - `access_denied`: stop; the person said no.
//   - `expired_token`: the code ran out; ask for a new one.
//   - 503 (`APIError.maintenance`): TV sign-in is not switched on here; stop and say so.
//   - offline or rate limited: wait and try again, never giving up on its own.
// The long device code lives in a local variable of the running task, never in a stored
// property, a log line or anything shown. The web address shown comes from the server's
// answer, never a typed one, so the channel (alpha, beta, live) is always right. The token
// is handed to `complete`, which the app wires to the ordinary `SessionController` sign-in.
import Foundation
import IHAPI
import IHModels
import Observation

/// What the model needs from the server. `LiveDeviceCodeService` is the real one; tests use a script.
public protocol DeviceCodeSignInService: Sendable {
    func requestCode() async throws -> DeviceCodeGrant
    func poll(deviceCode: String) async throws -> AuthSession
}

/// What to do after one poll came back as a refusal. PURE, so the timing table is a plain test.
public enum DeviceCodeStep: Equatable, Sendable {
    /// Still waiting for the person; poll again after `interval` seconds.
    case keepWaiting(interval: Int)
    /// The server asked for a slower pace; poll again after `interval` seconds.
    case slowDown(interval: Int)
    /// The person said no. Stop.
    case denied
    /// The code ran out. Ask for a new one.
    case newCode
    /// TV sign-in is not switched on at this site. Stop.
    case unavailable
    /// Could not reach the server (or it asked us to ease off). Try again after `after` seconds.
    case retryLater(after: Int, offline: Bool)
    /// The server did not understand us. Stop and say it did not work.
    case failed
}

/// The polling rules.
public enum DeviceCodePollRules {
    /// RFC 8628 section 3.5: a `slow_down` adds five seconds to the interval.
    public static let slowDownIncrease = 5
    /// How long to wait before asking again when the server cannot be reached.
    public static let offlineRetrySeconds = 10

    /// The next step after `error`, given the pace in use.
    public static func step(after error: APIError, interval: Int) -> DeviceCodeStep {
        if let refusal = DeviceCodePollRefusal(error) {
            switch refusal {
            case .authorizationPending: return .keepWaiting(interval: interval)
            case .slowDown: return .slowDown(interval: interval + slowDownIncrease)
            case .accessDenied: return .denied
            case .expiredToken: return .newCode
            case .invalidRequest: return .failed
            }
        }
        switch error {
        case .maintenance: return .unavailable
        case .rateLimited(let retryAfter): return .retryLater(after: max(interval, retryAfter ?? interval * 2), offline: false)
        case .offline: return .retryLater(after: max(interval, offlineRetrySeconds), offline: true)
        default: return .retryLater(after: max(interval, offlineRetrySeconds), offline: true)
        }
    }
}

/// What the sign-in screen needs to draw one waiting code.
public struct DeviceCodeDisplay: Sendable, Equatable {
    /// The short code, like `ABCD-EFGH`.
    public let userCode: String
    /// The web address to go to, exactly as the server gave it.
    public let address: String
    /// What the QR picture holds (the address with the code filled in).
    public let qrAddress: String
}

/// Where the sign-in is.
public enum DeviceCodeSignInState: Sendable, Equatable {
    case idle
    case starting
    case waiting(DeviceCodeDisplay)
    /// Approved on the phone; finishing the sign-in on this TV.
    case approved
    case signedIn
    case denied
    /// Not switched on at this site.
    case unavailable
    /// Cannot reach the server; trying again.
    case offline
    case failed
}

/// Runs one TV sign-in attempt at a time.
@MainActor
@Observable
public final class DeviceCodeSignInModel {
    public private(set) var state: DeviceCodeSignInState = .idle

    @ObservationIgnored private let service: any DeviceCodeSignInService
    @ObservationIgnored private let complete: @MainActor (AuthSession) async throws -> Void
    @ObservationIgnored private let sleep: @Sendable (Int) async throws -> Void
    @ObservationIgnored private var task: Task<Void, Never>?

    /// - Parameters:
    ///   - complete: Hands the approved sign-in to the app's one sign-in path (`SessionController`).
    ///   - sleep: Waits that many seconds; tests pass one that returns at once.
    public init(
        service: any DeviceCodeSignInService,
        complete: @escaping @MainActor (AuthSession) async throws -> Void,
        sleep: @escaping @Sendable (Int) async throws -> Void = { seconds in
            try await Task.sleep(for: .seconds(seconds))
        }
    ) {
        self.service = service
        self.complete = complete
        self.sleep = sleep
    }

    /// Starts (or restarts) a sign-in attempt.
    public func start() {
        task?.cancel()
        state = .starting
        task = Task { [weak self] in await self?.run() }
    }

    /// Stops waiting and forgets the code. Safe to call at any time.
    public func cancel() {
        task?.cancel()
        task = nil
        if case .signedIn = state { return }
        state = .idle
    }

    /// Waits for the running attempt to finish (tests, and callers that must know).
    public func waitUntilFinished() async {
        await task?.value
    }

    private func run() async {
        while !Task.isCancelled {
            state = .starting
            let grant: DeviceCodeGrant
            do {
                grant = try await service.requestCode()
            } catch let error as APIError {
                if await handleRequestFailure(error) { continue }
                return
            } catch {
                state = .failed
                return
            }
            let display = DeviceCodeDisplay(
                userCode: grant.userCode, address: grant.verificationUri,
                qrAddress: grant.verificationUriComplete ?? grant.verificationUri
            )
            state = .waiting(display)
            switch await poll(grant) {
            case .newCode: continue
            case .finished: return
            }
        }
    }

    /// `true` when the loop should ask for a code again; `false` when the attempt is over.
    private func handleRequestFailure(_ error: APIError) async -> Bool {
        switch DeviceCodePollRules.step(after: error, interval: DeviceCodePollRules.offlineRetrySeconds) {
        case .unavailable:
            state = .unavailable
            return false
        case .retryLater(let after, let offline):
            state = offline ? .offline : .starting
            do { try await sleep(after) } catch { return false }
            return !Task.isCancelled
        default:
            state = .failed
            return false
        }
    }

    private enum PollEnd { case newCode, finished }

    private func poll(_ grant: DeviceCodeGrant) async -> PollEnd {
        var interval = grant.interval
        var elapsed = 0
        while !Task.isCancelled {
            do { try await sleep(interval) } catch { return .finished }
            elapsed += interval
            // The server judges the real expiry; this only stops a TV that lost track of time.
            if elapsed > grant.expiresIn { return .newCode }
            do {
                let session = try await service.poll(deviceCode: grant.deviceCode)
                state = .approved
                do {
                    try await complete(session)
                    state = .signedIn
                } catch {
                    state = .failed
                }
                return .finished
            } catch let error as APIError {
                switch DeviceCodePollRules.step(after: error, interval: interval) {
                case .keepWaiting(let next), .slowDown(let next):
                    interval = next
                case .denied:
                    state = .denied
                    return .finished
                case .newCode:
                    return .newCode
                case .unavailable:
                    state = .unavailable
                    return .finished
                case .retryLater(let after, let offline):
                    // The code stays on screen while we wait; only the pace changes.
                    _ = offline
                    interval = after
                case .failed:
                    state = .failed
                    return .finished
                }
            } catch {
                state = .failed
                return .finished
            }
        }
        return .finished
    }
}
