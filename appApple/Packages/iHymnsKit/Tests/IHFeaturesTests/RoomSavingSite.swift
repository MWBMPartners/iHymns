// RoomSavingSite.swift
// IHFeaturesTests
//
// ELI5: The pretend site and Spotlight for `AppRootViewModelRoomSavingTests`.
import Foundation
import Testing
import IHAPITestSupport
import IHTestFixtures
@testable import IHAPI
@testable import IHAppSupport
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

actor RoomSpotlightSpy: SpotlightIndexing {
    private(set) var titles: [String] = []
    func indexEntries(_ entries: [SpotlightIndexEntry], inDomain domain: String) async throws {
        titles += entries.map(\.title)
    }
    func deleteDomain(_ domain: String) async throws {}
}

/// The pretend site. A request with the room's cookie is answered for the licensed room.
final class RoomSite: @unchecked Sendable {
    private let lock = NSCondition()
    private var _refusesPerson = false
    private var _held = ""
    private var _waiting = 0
    private var _details: [(id: String, room: Bool)] = []
    private var _views = 0

    private func read<T>(_ value: () -> T) -> T { lock.lock(); defer { lock.unlock() }; return value() }
    var refusesPerson: Bool { get { read { _refusesPerson } } set { read { _refusesPerson = newValue } } }
    var details: [(id: String, room: Bool)] { read { _details } }
    var views: Int { read { _views } }
    var isHolding: Bool { read { _waiting > 0 } }
    /// Holds the answer for this song until `release()`.
    func hold(_ id: String) { read { _held = id } }
    func release() { lock.lock(); _held = ""; lock.broadcast(); lock.unlock() }

    private func pauseIfHeld(_ id: String) {
        lock.lock()
        defer { lock.unlock() }
        guard _held == id else { return }
        _waiting += 1
        let limit = Date().addingTimeInterval(5)
        while _held == id { if !lock.wait(until: limit) { break } }
        _waiting -= 1
    }

    private func detail(id: String, title: String) throws -> Data {
        guard var json = try JSONSerialization.jsonObject(with: ContractFixtures.songDetail()) as? [String: Any],
              var song = json["song"] as? [String: Any] else { throw URLError(.cannotParseResponse) }
        song["id"] = id
        song["title"] = title
        song["media"] = [[
            "id": 42, "kind": "audio", "fileName": "a.mp3", "mimeType": "audio/mpeg", "sizeBytes": 100,
            "annotation": "", "sortOrder": 0, "streamUrl": "/song-media/42",
        ]]
        json["song"] = song
        return try JSONSerialization.data(withJSONObject: json)
    }

    func answer(_ request: URLRequest) throws -> (HTTPURLResponse, Data) {
        let parts = request.url.flatMap { URLComponents(url: $0, resolvingAgainstBaseURL: false) }
        func query(_ name: String) -> String { parts?.queryItems?.first { $0.name == name }?.value ?? "" }
        let room = request.value(forHTTPHeaderField: "Cookie") != nil
        // swiftlint:disable:next force_unwrapping
        let url = request.url!
        func reply(_ code: Int, _ body: Data) -> (HTTPURLResponse, Data) {
            // swiftlint:disable:next force_unwrapping
            (HTTPURLResponse(url: url, statusCode: code, httpVersion: nil, headerFields: nil)!, body)
        }
        func song(_ id: String) -> String {
            #"{"id":"\#(id)","number":1,"title":"Song \#(id)","songbook":"MP","songbookName":"Mission Praise","#
                + #""language":"en","hasAudio":false,"hasSheetMusic":false,"publicId":"R9X4YSM83M"}"#
        }
        switch query("action") {
        case "song_detail":
            let id = query("id")
            read { _details.append((id, room)) }
            pauseIfHeld(id)
            if !room, refusesPerson { return reply(404, Data()) }
            return reply(200, try detail(id: id, title: room ? "Room copy" : "Own copy"))
        case "songs_index":
            var songs = [song("MP-0031")]
            if room { songs.append(song("MP-9999")) }
            return reply(200, Data(#"{"songs":[\#(songs.joined(separator: ","))]}"#.utf8))
        case "song_view":
            read { _views += 1 }
            return reply(200, Data("{}".utf8))
        default:
            return reply(503, Data())
        }
    }
}
