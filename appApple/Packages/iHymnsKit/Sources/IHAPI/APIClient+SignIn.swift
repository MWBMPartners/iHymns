// APIClient+SignIn.swift
// IHAPI
//
// ELI5: The small things the client remembers about who was asking (#2607, D-261).
import Foundation

extension APIClient {
    /// How many times one read is asked again because the sign-in changed while it was in flight.
    static let maxReaderChanges = 3

    /// Notes `licensed` from the `X-iHymns-Content-Scope` answer header. Only `licensed` is believed:
    /// the header says `public-domain` after a failed check too (D-177). Only for a request that
    /// carried a sign-in that is still the one in place.
    func noteContentScopeHeader(_ response: HTTPURLResponse, sentAs token: String?) {
        guard let token, token == bearerToken else { return }
        if response.value(forHTTPHeaderField: "X-iHymns-Content-Scope") == "licensed" { heardLicensed = true }
    }

    /// Whether any such answer arrived since the last call, and forgets it.
    public func takeHeardLicensed() -> Bool {
        defer { heardLicensed = false }
        return heardLicensed
    }
}
