// AppRootViewModel+SongPool.swift
// IHFeatures
//
// ELI5: "Which songs can be picked from right now?" The number pad, the shuffle button and Siri all
// ask here, so they always agree.
//
// DETAILED: #2580 (plan docs/plans/apple-number-shuffle-tabs.md, sections 3 and 4). The list is the
// one the server already filtered for this reader (rule #57): the loaded list, otherwise the copy
// stored on the device. Nothing here asks the server to choose a song. Saved songs are named so the
// screens can tell which ones still open with no connection.
import IHModels

/// The songs a number or shuffle can choose from, and how usable they are right now.
public struct SongPool: Equatable, Sendable {
    public let songs: [SongSummary]
    /// The catalogue could not be fetched, so only saved songs can be opened.
    public let isOffline: Bool
    /// Songs whose words are saved on this device.
    public let savedSongIDs: Set<SongID>

    public init(songs: [SongSummary], isOffline: Bool = false, savedSongIDs: Set<SongID> = []) {
        self.songs = songs
        self.isOffline = isOffline
        self.savedSongIDs = savedSongIDs
    }

    /// Whether the words of `id` can be opened now.
    public func canOpen(_ id: SongID) -> Bool { !isOffline || savedSongIDs.contains(id) }
}

extension AppRootViewModel {
    /// The pool as it is now. Never asks the network and never throws.
    public func songPool() async -> SongPool {
        var offline = false
        var songs: [SongSummary] = []
        switch catalogueLoadState {
        case .loaded(let loaded):
            songs = loaded
        case .error:
            offline = true
            songs = (try? await offlineStore.allSongSummaries()) ?? []
        case .idle, .loading:
            songs = (try? await offlineStore.allSongSummaries()) ?? []
        }
        let saved = (try? await offlineStore.allSavedSongs()) ?? []
        return SongPool(songs: songs, isOffline: offline, savedSongIDs: Set(saved.map(\.songId)))
    }
}
