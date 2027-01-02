// AppRootViewModel+RoomSaving.swift
// IHFeatures
//
// ELI5: While somebody who may not see every song follows a church's live service, nothing is written to
// the device. Nothing already there is deleted either (#2607, D-264).
//
// DETAILED: One question, asked before every write. A followed service shows the licensed room's songs,
// so the answer depends on the PERSON's own reader type (`app_status` never carries the room key), or the
// word remembered from before. No word counts as not licensed. The API client is asked whether it holds
// the key, not `liveState`: the TV's follower engine does not change `liveState`.
import Foundation
import IHAPI
import IHModels

/// Thrown by the two doors to the store (saved songs and their files) while nothing may be saved.
struct NotSavedInService: LocalizedError {
    var errorDescription: String? { AppRootViewModel.notSavedInServiceMessage }
}

extension AppRootViewModel {
    nonisolated static let notSavedInServiceMessage =
        "Songs can't be saved on this device while you follow a service. Songs you saved earlier are still here."

    nonisolated static let filesNotSavedInServiceMessage =
        "The song's words were saved, but not its files, because you are now following a service."

    /// For a song asked for again after a service, which the person's own account is then refused.
    nonisolated static let songNotOnAccountMessage = "This song isn't available on your account."

    /// Whether something may be written to the device. `fromRoom` is for a song fetched with the room
    /// key: it stays the room's after the service ends.
    func mayKeepSongs(fromRoom: Bool = false) async -> Bool {
        if (appStatus?.contentScope ?? contentScopeMemory.load()) == .licensed { return true }
        if fromRoom { return false }
        return await !apiClient.isInRoom
    }

    /// `songDetail(id:)`, plus whether the answer may be the room's.
    func songDetailAnswer(id: SongID) async throws -> (song: SongDetail, fromRoom: Bool) {
        try await apiClient.songDetailAnswer(id: id)
    }
}
