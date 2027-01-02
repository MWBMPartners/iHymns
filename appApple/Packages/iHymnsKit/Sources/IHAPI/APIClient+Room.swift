// APIClient+Room.swift
// IHAPI
//
// ELI5: What the client knows about being in a live service's "room" (#2607, D-264): whether it holds
// the room key, and whether a song it just fetched came from the room.
//
// DETAILED: Only a few reads send the key (`Endpoint.sendsRoomToken`), and they go through
// `roomSession`, which keeps no web cache: a room answer can hold the words of songs the person may
// not see by themselves, so nothing may leave it on disk.
import Foundation
import IHModels

extension APIClient {
    /// The session for requests that carry the room key: the same settings, without a web cache.
    /// https://developer.apple.com/documentation/foundation/urlsessionconfiguration/urlcache
    static func makeRoomSession(from session: URLSession) -> URLSession {
        let configuration = session.configuration
        configuration.urlCache = nil
        return URLSession(configuration: configuration)
    }

    /// Whether the room key is held. Both the phone's and the TV's follower engines set it here.
    public var isInRoom: Bool { servicePresenceToken != nil }

    /// `songDetail(id:)`, plus whether the answer may be the room's: the key was held at the start, or
    /// was set or cleared while the request ran.
    public func songDetailAnswer(id: SongID) async throws -> (song: SongDetail, fromRoom: Bool) {
        let held = isInRoom
        let changesBefore = roomChanges
        let data = try await performIdempotentGET(.songDetail(id: id, include: Self.songDetailIncludeBlocks))
        return (try Self.decodeSongDetail(from: data), held || changesBefore != roomChanges)
    }
}
