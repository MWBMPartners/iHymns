// ProjectionViewModel+Room.swift
// IHFeatures
//
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: Remembers which projected songs came from a followed church service, so the TV does not note
// them in "recently shown" (#2607, D-264).
import Foundation
import IHModels

extension ProjectionViewModel {
    /// For a fetcher that never serves a followed service's room copy.
    public convenience init(
        notificationCenter: NotificationCenter = .default,
        fetchSongDetail: @escaping @Sendable (SongID) async throws -> SongDetail
    ) {
        self.init(notificationCenter: notificationCenter, fetchSongAnswer: { (try await fetchSongDetail($0), false) })
    }

    /// Whether the song on screen may be the room's copy.
    public var songIsFromRoom: Bool { song.map { roomSongIDs.contains($0.songId) } ?? false }

    /// Fetches one song and notes whether it may be the room's.
    func fetch(_ id: SongID) async throws -> SongDetail {
        let answer = try await fetchSongAnswer(id)
        if answer.fromRoom { roomSongIDs.insert(id) } else { roomSongIDs.remove(id) }
        return answer.song
    }
}
