// APIClient+SignIn.swift
// IHAPI
//
// ELI5: The small things the client remembers about who was asking (#2607, D-261).
import Foundation

extension APIClient {
    /// How many times one read is asked again because the sign-in changed while it was in flight.
    static let maxReaderChanges = 3

    /// The sign-in saved on the device is in place (or there is none), so reads that say who is
    /// asking may go. Reads made before this would have asked as nobody (#2607).
    public func markSignInKnown() {
        signInKnown = true
        let waiting = signInWaiters
        signInWaiters = []
        waiting.forEach { $0.resume() }
    }

    func waitUntilSignInKnown() async {
        guard !signInKnown else { return }
        await withCheckedContinuation { signInWaiters.append($0) }
    }

    /// Holds a read that only accepts a sign-in. One that needs a sign-in is never held.
    func holdIfSignInUnknown(_ endpoint: Endpoint) async {
        if endpoint.optionalAuth, !endpoint.requiresAuth, endpoint.waitsForSignIn { await waitUntilSignInKnown() }
    }

    /// Notes `licensed` from the `X-iHymns-Content-Scope` answer header. Only `licensed` is believed:
    /// the header says `public-domain` after a failed check too (D-177). Only for a request that
    /// carried a sign-in that is still the one in place, and no Service Mode room token (the only
    /// cookie the app sends): with that, the answer is about the room, not the person.
    func noteContentScopeHeader(_ response: HTTPURLResponse, to request: URLRequest, sentAs token: String?) {
        guard let token, token == bearerToken, request.value(forHTTPHeaderField: "Cookie") == nil else { return }
        if response.value(forHTTPHeaderField: "X-iHymns-Content-Scope") == "licensed" { heardLicensed = true }
    }

    /// Whether any such answer arrived since the last call, and forgets it.
    public func takeHeardLicensed() -> Bool {
        defer { heardLicensed = false }
        return heardLicensed
    }
}
