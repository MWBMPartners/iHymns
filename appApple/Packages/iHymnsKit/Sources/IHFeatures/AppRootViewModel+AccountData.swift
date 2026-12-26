// AppRootViewModel+AccountData.swift
// IHFeatures
//
// ELI5: What the "Download my data" and "My requests" screens call. They only read the person's own data; none
// of it can sign this device out.
//
// DETAILED: #2300 phase A4 (rules #54-#56, #35). Everything goes through `apiClient`; the session controller
// and the token are never touched. The data download goes through `AccountExportFile.prepare`, which holds the
// bytes only while it writes them.
import Foundation
import IHAPI
import IHModels

extension AppRootViewModel {
    /// Whether this server offers the data download and the requests list (it knows the account features).
    /// An app newer than the server hides both.
    public var offersAccountData: Bool { offersAccountScreens }

    /// Downloads the person's data into a private temporary file. The caller MUST pass the result to
    /// `AccountExportFile.remove` when done (share finished or cancelled, saved, or the screen left).
    func prepareAccountExport() async throws -> PreparedAccountExport {
        let client = apiClient
        return try await AccountExportFile.prepare(fetch: { try await client.accountExport() })
    }

    /// The person's own song requests, newest first (the server's order).
    func loadMySongRequests() async throws -> [MySongRequest] {
        try await apiClient.mySongRequests()
    }

    /// Clears the "Updated" dot on these requests. A failure changes nothing the person can see, so it is dropped.
    func markSongRequestsSeen(ids: [Int]) async {
        guard !ids.isEmpty else { return }
        _ = try? await apiClient.mySongRequestsSeen(ids: ids)
    }
}
