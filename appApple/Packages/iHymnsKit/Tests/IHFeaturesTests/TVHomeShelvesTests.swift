// TVHomeShelvesTests.swift
// IHFeaturesTests
//
// ELI5: Checks which tiles the TV Home shows. The important ones: Continue is only what was shown on
// THIS TV unless "This is my own TV" is on; a song the server did not allow never gets a tile and never
// has its title read from anywhere else; empty shelves stay empty.
//
// DETAILED: H1 (#2343, D-045, rule #57). Pure logic, no network and no Keychain (rule #60).
import Foundation
import Testing
@testable import IHDesign
@testable import IHFeatures
@testable import IHModels

@Suite("TV Home shelves (H1, #2343)")
struct TVHomeShelvesTests {

    private func id(_ abbr: String, _ n: Int) -> SongID { SongID(songbookAbbreviation: abbr, number: n) }

    private func summary(_ abbr: String, _ n: Int, _ title: String) -> SongSummary {
        SongSummary(songId: id(abbr, n), title: title, songbookAbbreviation: abbr, number: n, songbookName: "\(abbr) Book")
    }

    private func viewed(_ abbr: String, _ n: Int, _ title: String) -> RecentlyViewedSong {
        RecentlyViewedSong(songId: id(abbr, n), title: title, songbookAbbreviation: abbr, number: n)
    }

    private func book(_ abbr: String, colour: String?) throws -> Songbook {
        let json = #"{"id":"\#(abbr)","name":"\#(abbr) Book","songCount":9,"colour":\#(colour.map { "\"\($0)\"" } ?? "null"),"isOfficial":true,"series":[],"compilers":[],"alternativeNames":[],"links":[],"languages":[]}"#
        return try JSONDecoder().decode(Songbook.self, from: Data(json.utf8))
    }

    private var catalogue: [SongSummary] {
        [summary("MP", 1, "Alpha"), summary("MP", 2, "Beta"), summary("HYM", 7, "Gamma")]
    }

    @Test("Continue shows only what was shown on this TV by default, even when signed in with history")
    func continueIsThisTVOnlyByDefault() {
        let shelves = TVHomeShelves.make(
            catalogue: catalogue,
            projected: [RecentlyProjectedEntry(songId: id("MP", 1))],
            accountHistory: [viewed("HYM", 7, "Gamma")],
            ownTV: false, isSignedIn: true, songOfTheDay: nil, songbooks: [])
        #expect(shelves.continueSongs.map(\.songId) == [id("MP", 1)])
    }

    @Test("The own-TV switch widens Continue with the account's history, only when signed in")
    func ownTVWidens() {
        func make(ownTV: Bool, signedIn: Bool) -> [SongID] {
            TVHomeShelves.make(
                catalogue: catalogue, projected: [RecentlyProjectedEntry(songId: id("MP", 1))],
                accountHistory: [viewed("HYM", 7, "Gamma"), viewed("MP", 1, "Alpha")],
                ownTV: ownTV, isSignedIn: signedIn, songOfTheDay: nil, songbooks: []).continueSongs.map(\.songId)
        }
        #expect(make(ownTV: true, signedIn: true) == [id("MP", 1), id("HYM", 7)])
        #expect(make(ownTV: true, signedIn: false) == [id("MP", 1)])
        #expect(make(ownTV: false, signedIn: true) == [id("MP", 1)])
    }

    @Test("A song missing from the filtered catalogue never appears, and its stored title is never used")
    func hiddenSongsNeverAppear() {
        let shelves = TVHomeShelves.make(
            catalogue: [summary("MP", 1, "Alpha")],
            projected: [RecentlyProjectedEntry(songId: id("GATED", 5)), RecentlyProjectedEntry(songId: id("MP", 1))],
            accountHistory: [viewed("GATED", 9, "Secret Title")],
            ownTV: true, isSignedIn: true, songOfTheDay: id("GATED", 3), songbooks: [])
        let allTitles = (shelves.continueSongs + shelves.recentlyProjected + [shelves.songOfTheDay].compactMap { $0 }).map(\.title)
        #expect(allTitles == ["Alpha"])
        #expect(shelves.songOfTheDay == nil)
        #expect(!shelves.books.contains { $0.abbreviation == "GATED" })
    }

    @Test("A signed-out TV with an empty catalogue shows nothing at all")
    func emptyCatalogueShowsNothing() {
        let shelves = TVHomeShelves.make(
            catalogue: [], projected: [RecentlyProjectedEntry(songId: id("MP", 1))],
            accountHistory: [viewed("MP", 1, "Alpha")], ownTV: true, isSignedIn: false, songOfTheDay: id("MP", 1), songbooks: [])
        #expect(shelves.isEmpty)
    }

    @Test("Recently projected is the rest of this TV's list, without repeating Continue")
    func recentlyProjectedExcludesContinue() {
        let shelves = TVHomeShelves.make(
            catalogue: catalogue,
            projected: [RecentlyProjectedEntry(songId: id("MP", 2)), RecentlyProjectedEntry(songId: id("MP", 1)),
                        RecentlyProjectedEntry(songId: id("HYM", 7))],
            accountHistory: [], ownTV: false, isSignedIn: false, songOfTheDay: nil, songbooks: [])
        #expect(shelves.continueSongs.map(\.songId) == [id("MP", 2)])
        #expect(shelves.recentlyProjected.map(\.songId) == [id("MP", 1), id("HYM", 7)])
    }

    @Test("Nothing shown yet is reported so the hint can appear, and empty shelves stay empty")
    func nothingShownYet() {
        let shelves = TVHomeShelves.make(catalogue: catalogue, projected: [], accountHistory: [], ownTV: false,
                                         isSignedIn: false, songOfTheDay: nil, songbooks: [])
        #expect(shelves.hasNothingShownYet)
        #expect(shelves.continueSongs.isEmpty && shelves.recentlyProjected.isEmpty && shelves.songOfTheDay == nil)
        #expect(!shelves.books.isEmpty)
    }

    @Test("Songbook tiles: only books with songs in the filtered catalogue; colour kept; fallback from the catalogue")
    func songbookTiles() throws {
        let withList = TVHomeShelves.make(
            catalogue: catalogue, projected: [], accountHistory: [], ownTV: false, isSignedIn: false, songOfTheDay: nil,
            songbooks: [try book("MP", colour: "#264a26"), try book("EMPTY", colour: "#ffffff")])
        #expect(withList.books.map(\.abbreviation) == ["MP", "HYM"])
        #expect(withList.books.first?.colourHex == "#264a26")
        #expect(withList.books.first?.songCount == 2)
        let withoutList = TVHomeShelves.make(catalogue: catalogue, projected: [], accountHistory: [], ownTV: false,
                                             isSignedIn: false, songOfTheDay: nil, songbooks: [])
        #expect(withoutList.books.map(\.abbreviation) == ["HYM", "MP"])
    }

    @Test("Continue never exceeds its limit")
    func continueLimit() {
        let many = (1...20).map { summary("MP", $0, "S\($0)") }
        let history = (2...20).map { viewed("MP", $0, "S\($0)") }
        let shelves = TVHomeShelves.make(catalogue: many, projected: [RecentlyProjectedEntry(songId: id("MP", 1))],
                                         accountHistory: history, ownTV: true, isSignedIn: true, songOfTheDay: nil, songbooks: [])
        #expect(shelves.continueSongs.count == TVHomeShelves.continueLimit)
    }

    @Test("Tile label and spoken label")
    func labels() {
        let tile = TVSongTile(summary("MP", 12, "Alpha"))
        #expect(tile.numberLabel == "MP 12")
        #expect(tile.spokenLabel == "Alpha, MP Book number 12")
    }

    @Test("Songbook tile text colour is the readable one; bad colours fall back")
    func tileStyle() {
        #expect(IHSongbookTileStyle.make(hex: "#ffffff").backgroundLuminance > 0.9)
        #expect(IHSongbookTileStyle.make(hex: "#000000").backgroundLuminance < 0.01)
        #expect(IHSongbookTileStyle.make(hex: "nonsense").backgroundLuminance == IHSongbookTileStyle.make(hex: nil).backgroundLuminance)
        #expect(IHSongbookTileStyle.parse("#264a26") != nil)
        #expect(IHSongbookTileStyle.parse("#26") == nil)
    }
}
