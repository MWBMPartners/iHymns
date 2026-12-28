// OfflineStore+ContentScope.swift
//
// ELI5: Forget every cached song-list entry. Used when the kind of reader changes (#2280), so
// titles the old kind of reader was allowed to see do not stay on the device. The next
// catalogue load fills it again with only what the server serves the new reader.
import Foundation
import GRDB

extension OfflineStore {
    /// Deletes every row of the cached song summaries (the offline mirror of `songs_index`).
    public func removeAllSongSummaries() async throws {
        _ = try await dbQueue.write { database in
            try CachedSongSummary.deleteAll(database)
        }
    }
}
