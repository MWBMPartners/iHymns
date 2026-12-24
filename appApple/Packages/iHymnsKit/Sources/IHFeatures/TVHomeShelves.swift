// TVHomeShelves.swift
// IHFeatures
//
// ELI5: Works out which tiles the TV Home shows. It is plain logic with no screen and no network, so
// it can be tested. The one rule that matters: a tile exists only for a song that is in the list the
// server already filtered for this reader. A song that is not in that list is never drawn, and its
// title is never read from anywhere else.
//
// DETAILED: H1 (#2343, D-045, rules #57 and #35). Inputs are the filtered catalogue, the songs shown on
// this TV (ids only), the signed-in account's recently viewed songs, the "This is my own TV" switch
// and whether anyone is signed in.
//  - Continue: the song most recently shown on this TV. If the switch is on AND someone is signed in,
//    the account's recently viewed songs follow it. With the switch off (the default) account history is
//    never used, because a hall TV is seen by the whole room.
//  - Recently projected: the rest of what was shown on this TV, up to 19 more.
//  - Songbooks: books that have at least one song in the filtered catalogue (so an empty or hidden book
//    never shows), coloured with the book's own colour when the server sent one.
import Foundation
import IHModels

struct TVSongTile: Hashable, Identifiable, Sendable {
    let songId: SongID
    let title: String
    let songbookAbbreviation: String
    let songbookName: String
    let number: Int?
    var id: SongID { songId }

    init(_ summary: SongSummary) {
        songId = summary.songId
        title = summary.title
        songbookAbbreviation = summary.songbookAbbreviation
        songbookName = summary.songbookName
        number = summary.number
    }

    var numberLabel: String { number.map { "\(songbookAbbreviation) \($0)" } ?? songbookAbbreviation }
    var spokenLabel: String {
        let place = number.map { "\(songbookName) number \($0)" } ?? songbookName
        return "\(title), \(place)"
    }
}

struct TVBookTile: Hashable, Identifiable, Sendable {
    let abbreviation: String
    let name: String
    let colourHex: String?
    let songCount: Int
    var id: String { abbreviation }
    var spokenLabel: String { "\(name), \(songCount) \(songCount == 1 ? "song" : "songs")" }
}

enum TVHomeState: Equatable, Sendable {
    case loading
    case offline(String)
    case ready
}

struct TVHomeShelves: Sendable {
    var continueSongs: [TVSongTile] = []
    var songOfTheDay: TVSongTile?
    var books: [TVBookTile] = []
    var recentlyProjected: [TVSongTile] = []

    static let continueLimit = 8

    var isEmpty: Bool { continueSongs.isEmpty && songOfTheDay == nil && books.isEmpty && recentlyProjected.isEmpty }
    /// Nothing has been shown on this TV yet (so the "pick a song below" hint helps).
    var hasNothingShownYet: Bool { continueSongs.isEmpty && recentlyProjected.isEmpty }

    static func make(
        catalogue: [SongSummary],
        projected: [RecentlyProjectedEntry],
        accountHistory: [RecentlyViewedSong],
        ownTV: Bool,
        isSignedIn: Bool,
        songOfTheDay: SongID?,
        songbooks: [Songbook]
    ) -> TVHomeShelves {
        var byId: [SongID: SongSummary] = [:]
        for summary in catalogue { byId[summary.songId] = summary }
        func tile(_ id: SongID) -> TVSongTile? { byId[id].map(TVSongTile.init) }

        var shelves = TVHomeShelves()

        var continueTiles: [TVSongTile] = []
        let projectedTiles = projected.compactMap { tile($0.songId) }
        if let latest = projectedTiles.first { continueTiles.append(latest) }
        if ownTV, isSignedIn {
            for viewed in accountHistory {
                guard continueTiles.count < continueLimit, let t = tile(viewed.songId),
                      !continueTiles.contains(where: { $0.songId == t.songId }) else { continue }
                continueTiles.append(t)
            }
        }
        shelves.continueSongs = continueTiles
        let inContinue = Set(continueTiles.map(\.songId))
        shelves.recentlyProjected = projectedTiles.filter { !inContinue.contains($0.songId) }
        shelves.songOfTheDay = songOfTheDay.flatMap(tile)

        var counts: [String: Int] = [:]
        var firstName: [String: String] = [:]
        for summary in catalogue {
            counts[summary.songbookAbbreviation, default: 0] += 1
            if firstName[summary.songbookAbbreviation] == nil { firstName[summary.songbookAbbreviation] = summary.songbookName }
        }
        var ordered: [TVBookTile] = []
        var seen = Set<String>()
        for book in songbooks {
            guard let count = counts[book.id], seen.insert(book.id).inserted else { continue }
            ordered.append(TVBookTile(abbreviation: book.id, name: book.name, colourHex: book.colour, songCount: count))
        }
        // Books the songbook list did not mention (or when it failed to load): still shown, from the catalogue.
        for abbreviation in counts.keys.sorted() where !seen.contains(abbreviation) {
            ordered.append(TVBookTile(abbreviation: abbreviation, name: firstName[abbreviation] ?? abbreviation,
                                      colourHex: nil, songCount: counts[abbreviation] ?? 0))
        }
        shelves.books = ordered
        return shelves
    }
}
