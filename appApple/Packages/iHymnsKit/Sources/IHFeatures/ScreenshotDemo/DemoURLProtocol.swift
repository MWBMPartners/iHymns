// DemoURLProtocol.swift
// IHFeatures / ScreenshotDemo
//
// ELI5: A pretend server that lives inside the app. When the app asks for
// songbooks or songs it answers from `DemoContent`, never from the internet.
//
// DETAILED: `URLProtocol` is Apple's hook for answering requests yourself:
// https://developer.apple.com/documentation/foundation/urlprotocol
// Only compiled in Debug builds (issue #2275); see `DemoContent.swift`.
#if DEBUG
import Foundation

final class DemoURLProtocol: URLProtocol, @unchecked Sendable {
    override class func canInit(with request: URLRequest) -> Bool { true }
    override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
    override func stopLoading() {}

    override func startLoading() {
        let url = request.url ?? URL(string: "https://demo.invalid/")!
        let items = URLComponents(url: url, resolvingAgainstBaseURL: false)?.queryItems ?? []
        func value(_ name: String) -> String? { items.first { $0.name == name }?.value }
        let (status, object) = Self.respond(action: value("action") ?? "", value: value)
        let data = (try? JSONSerialization.data(withJSONObject: object)) ?? Data("{}".utf8)
        let response = HTTPURLResponse(
            url: url, statusCode: status, httpVersion: "HTTP/1.1",
            headerFields: ["Content-Type": "application/json"]
        )!
        client?.urlProtocol(self, didReceive: response, cacheStoragePolicy: .notAllowed)
        client?.urlProtocol(self, didLoad: data)
        client?.urlProtocolDidFinishLoading(self)
    }

    static func makeSession() -> URLSession {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [DemoURLProtocol.self]
        return URLSession(configuration: configuration)
    }

    private static func summary(_ book: DemoContent.Book, _ song: DemoContent.Song) -> [String: Any] {
        let id = DemoContent.songID(book, song)
        return [
            "id": id, "number": song.number, "title": song.title, "songbook": book.id,
            "songbookName": book.name, "language": "en", "hasAudio": false,
            "hasSheetMusic": false, "publicId": DemoContent.publicID(id)
        ]
    }

    private static func allSongs() -> [(DemoContent.Book, DemoContent.Song)] {
        DemoContent.books.flatMap { book in book.songs.map { (book, $0) } }
    }

    private static func detail(id: String) -> [String: Any]? {
        guard let (book, song) = allSongs().first(where: { DemoContent.songID($0.0, $0.1) == id.uppercased() }) else { return nil }
        var lineId = 1000
        let components: [[String: Any]] = song.parts.map { part in
            let ids = part.2.map { _ -> Int in lineId += 1; return lineId }
            return ["type": part.0, "number": part.1, "lines": part.2, "chords": NSNull(), "language": NSNull(), "lineIds": ids]
        }
        var body = summary(book, song)
        let extra: [String: Any] = [
            "copyright": "", "subtitle": "", "disambiguation": "", "firstPublishedYear": song.year,
            "copyrightYears": "", "copyrightHolder": "", "tuneName": "", "ccli": "", "iswc": "",
            "verified": true, "lyricsPublicDomain": true, "musicPublicDomain": true,
            "originCity": "", "originCityId": NSNull(), "arrangement": NSNull(),
            "writers": [song.writer], "composers": [], "arrangers": [], "adaptors": [],
            "translators": [], "artists": [], "tags": [], "alternativeTitles": [], "links": [],
            "works": [], "media": [], "externalIds": [], "components": components
        ]
        body.merge(extra) { _, new in new }
        return ["song": body]
    }

    private static func songbookJSON(_ book: DemoContent.Book) -> [String: Any] {
        [
            "id": book.id, "name": book.name, "songCount": book.songs.count, "colour": book.colour,
            "isOfficial": true, "publisher": NSNull(), "publicationYear": NSNull(), "copyright": NSNull(),
            "affiliation": NSNull(), "displayAbbr": NSNull(), "language": "en", "websiteUrl": NSNull(),
            "internetArchiveUrl": NSNull(), "wikipediaUrl": NSNull(), "wikidataId": NSNull(),
            "oclcNumber": NSNull(), "ocnNumber": NSNull(), "lcpNumber": NSNull(), "isbn": NSNull(),
            "arkId": NSNull(), "isniId": NSNull(), "viafId": NSNull(), "lccn": NSNull(), "lcClass": NSNull(),
            "parent": NSNull(), "series": [], "compilers": [], "alternativeNames": [], "links": [],
            "languages": ["en"]
        ]
    }

    private static func respond(action: String, value: (String) -> String?) -> (Int, Any) {
        switch action {
        case "songbooks":
            return (200, ["songbooks": DemoContent.books.map(songbookJSON)])
        case "songs_index":
            return (200, ["songs": allSongs().map { summary($0.0, $0.1) }])
        case "song_detail":
            if let found = detail(id: value("id") ?? value("song") ?? "") { return (200, found) }
            return (404, ["error": "Not found"])
        case "song_of_the_day":
            let pair = allSongs()[2]
            let base = summary(pair.0, pair.1)
            let small = base.filter { ["id", "number", "title", "songbook", "songbookName"].contains($0.key) }
                .merging(["verified": true]) { a, _ in a }
            return (200, ["song": small, "themeLabel": "Song of the Day", "firstLine": pair.1.parts[0].2[0]])
        case "search":
            let query = (value("q") ?? "").lowercased()
            let hits = allSongs().filter { query.isEmpty || $0.1.title.lowercased().contains(query) || $0.1.parts.contains { $0.2.joined(separator: " ").lowercased().contains(query) } }
            return (200, ["results": hits.map { summary($0.0, $0.1) }])
        case "related_songs":
            // Debug-only switch so the UI tests can see the reading spread's companion page (#2283).
            if ProcessInfo.processInfo.arguments.contains("-IHYMNS_DEMO_COMPANION") {
                return (200, ["related": [["id": "HYM-0002", "number": 2, "title": "Holy, Holy, Holy!", "songbook": "HYM", "reason": "Same period"]]])
            }
            return (200, ["related": []])
        case "song_links":
            if ProcessInfo.processInfo.arguments.contains("-IHYMNS_DEMO_COMPANION") {
                return (200, ["groupId": 1, "songs": [[
                    "id": "HYM-0003", "title": "Näher, mein Gott, zu dir", "number": 3, "songbook": "HYM",
                    "songbookName": "Classic Hymns", "language": "de", "note": NSNull(), "verified": true
                ]]])
            }
            return (200, ["groupId": 0, "songs": []])
        case "app_status":
            return (200, [String: Any]())
        default:
            return (404, ["error": "Not available in demo"])
        }
    }
}
#endif
