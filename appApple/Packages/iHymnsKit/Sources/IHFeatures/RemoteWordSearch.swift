// RemoteWordSearch.swift
// IHFeatures
//
// ELI5: Searching a song by words ("how sweet the sound") from the phone remote. Titles and numbers
// still search the phone's own list at once. The words search asks the server after a short typing
// pause, and only songs the phone's own list also holds are shown.
//
// DETAILED: R2 (#2346). The server's `search` action already filters for the signed-in reader, and
// the catalogue is filtered too; `merge` shows a server hit ONLY when the catalogue holds that song,
// so a song this reader may not see can never appear even by a server slip (rule #57). Nothing from
// this file goes over the TV link: the search runs between the phone and the server.
import Foundation
import IHModels

enum RemoteWordSearch {
    /// Fewest typed characters before the server is asked.
    static let minimumCharacters = 3
    /// How long typing must pause before the server is asked.
    static let pause: Duration = .milliseconds(450)
    /// Most results asked for.
    static let limit = 30

    static func shouldAskServer(_ query: String) -> Bool {
        query.trimmingCharacters(in: .whitespacesAndNewlines).count >= minimumCharacters
    }

    /// Server hits that the catalogue also holds, in the server's order, without any the local list already shows.
    static func merge(local: [SongSummary], server: [SongSummary], catalogue: [SongSummary]) -> [SongSummary] {
        let allowed = Set(catalogue.map(\.songId))
        let already = Set(local.map(\.songId))
        return server.filter { allowed.contains($0.songId) && !already.contains($0.songId) }
    }
}

extension AppRootViewModel {
    /// The server's word search (titles and lyrics). Callers must filter with `RemoteWordSearch.merge`.
    func searchSongsByWords(_ query: String) async throws -> [SongSummary] {
        try await apiClient.search(query: query, limit: RemoteWordSearch.limit, includeLyrics: true)
    }
}
