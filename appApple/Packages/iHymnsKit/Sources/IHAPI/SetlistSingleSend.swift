// SetlistSingleSend.swift
// IHAPI
//
// ELI5: The one way the app builds a request that sends or removes a single set list.
//
// DETAILED: #2300 plan rule R4. A single-list request is always a merge, so it never removes a list merely
// because it was not mentioned. `deleted` is always present (empty, or the one id being removed), and `since` is
// always present: the list's own `accountUpdatedAt`, or the fixed date `2000-01-01 00:00:00` when the account has
// never confirmed it. The server's clash protection is therefore always on. `ageSeconds` is never below 0.
import Foundation
import IHModels

extension Endpoint {
    /// Sent as `since` for a list the account has never confirmed.
    public static let setlistNeverConfirmedSince = "2000-01-01 00:00:00"

    /// Sends one set list as a merge.
    public static func setlistSend(_ setlist: Setlist, accountUpdatedAt: String, ageSeconds: Int) throws -> Endpoint {
        try setlistsSync(
            mode: .merge, setlists: [setlist], since: sinceValue(accountUpdatedAt), deleted: [],
            ages: [setlist.id: max(0, ageSeconds)]
        )
    }

    /// Removes one set list, as a merge that names it in `deleted`.
    public static func setlistRemoval(id: String, accountUpdatedAt: String) throws -> Endpoint {
        try setlistsSync(mode: .merge, setlists: [], since: sinceValue(accountUpdatedAt), deleted: [id])
    }

    private static func sinceValue(_ accountUpdatedAt: String) -> String {
        accountUpdatedAt.isEmpty ? setlistNeverConfirmedSince : accountUpdatedAt
    }
}

extension APIClient {
    /// Sends one set list (see `Endpoint.setlistSend`).
    public func sendSetlist(
        _ setlist: Setlist, accountUpdatedAt: String, ageSeconds: Int, signedInAs: SignIn? = nil
    ) async throws -> SetlistSyncResult {
        let endpoint = try Endpoint.setlistSend(setlist, accountUpdatedAt: accountUpdatedAt, ageSeconds: ageSeconds)
        return try Self.decodeSetlistSyncResult(from: try await performOnce(endpoint, signedInAs: signedInAs))
    }

    /// Removes one set list (see `Endpoint.setlistRemoval`).
    public func removeSetlist(id: String, accountUpdatedAt: String, signedInAs: SignIn? = nil) async throws -> SetlistSyncResult {
        let endpoint = try Endpoint.setlistRemoval(id: id, accountUpdatedAt: accountUpdatedAt)
        return try Self.decodeSetlistSyncResult(from: try await performOnce(endpoint, signedInAs: signedInAs))
    }
}
