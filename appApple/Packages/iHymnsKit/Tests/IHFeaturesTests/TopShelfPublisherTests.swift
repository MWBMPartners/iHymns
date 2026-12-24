// TopShelfPublisherTests.swift
// IHFeaturesTests
//
// ELI5: Checks the app writes the banner's note only for the public-domain reader, never from account
// history, clears it when asked, and skips songs whose picture could not be drawn.
//
// DETAILED: H2 (#2344, D-045, rule #57). Temporary folder and a stub picture drawer: no Keychain, no
// network, no real group container (rule #60).
import Foundation
import Testing
import IHTopShelf
@testable import IHFeatures
@testable import IHModels

@MainActor
@Suite("Top Shelf publisher (H2, #2344)")
struct TopShelfPublisherTests {
    private func id(_ abbr: String, _ n: Int) -> SongID { SongID(songbookAbbreviation: abbr, number: n) }
    private func summary(_ abbr: String, _ n: Int, _ title: String) -> SongSummary {
        SongSummary(songId: id(abbr, n), title: title, songbookAbbreviation: abbr, number: n, songbookName: "\(abbr) Book")
    }
    private func shelves() -> TVHomeShelves {
        TVHomeShelves.make(
            catalogue: [summary("MP", 1, "Alpha"), summary("MP", 2, "Beta"), summary("HYM", 7, "Gamma")],
            projected: [RecentlyProjectedEntry(songId: id("MP", 1))],
            accountHistory: [], ownTV: false, isSignedIn: false, songOfTheDay: id("HYM", 7), songbooks: [])
    }
    private func tempStore() -> (TopShelfStore, URL) {
        let url = FileManager.default.temporaryDirectory.appendingPathComponent("tspub-\(UUID().uuidString)")
        try? FileManager.default.createDirectory(at: url, withIntermediateDirectories: true)
        return (TopShelfStore(folder: url), url)
    }

    @Test("Only the public-domain scope produces a note")
    func scopeRule() {
        let now = Date()
        #expect(TopShelfPublisher.makeSnapshot(shelves: shelves(), scope: .publicDomain, now: now) != nil)
        #expect(TopShelfPublisher.makeSnapshot(shelves: shelves(), scope: .licensed, now: now) == nil)
        #expect(TopShelfPublisher.makeSnapshot(shelves: shelves(), scope: nil, now: now) == nil)
    }

    @Test("The note carries today's song and what was shown on this TV, by id and title only")
    func contents() throws {
        let note = try #require(TopShelfPublisher.makeSnapshot(shelves: shelves(), scope: .publicDomain, now: Date()))
        #expect(note.songOfTheDay?.songId == "HYM-7")
        #expect(note.continueEntries.map(\.songId) == ["MP-1"])
        #expect(note.scope == "public-domain")
    }

    @Test("Publishing writes the note and pictures; a licensed reader clears them")
    func publishAndClear() {
        let (store, dir) = tempStore()
        defer { try? FileManager.default.removeItem(at: dir) }
        var scope: ContentScope? = .publicDomain
        let publisher = TopShelfPublisher(store: store, scope: { scope }, render: { _, _ in Data([9]) }, notify: {})
        publisher.publish(shelves: shelves())
        #expect(store.read()?.songOfTheDay?.songId == "HYM-7")
        #expect(store.pictureURL(named: "MP-1.png") != nil)
        scope = .licensed
        publisher.publish(shelves: shelves())
        #expect(store.read() == nil)
        #expect(store.pictureURL(named: "MP-1.png") == nil)
    }

    @Test("A song whose picture could not be drawn is left out; with none drawn the note is cleared")
    func missingPictures() {
        let (store, dir) = tempStore()
        defer { try? FileManager.default.removeItem(at: dir) }
        let publisher = TopShelfPublisher(store: store, scope: { .publicDomain },
                                          render: { tile, _ in tile.songId == self.id("MP", 1) ? Data([1]) : nil }, notify: {})
        publisher.publish(shelves: shelves())
        let note = store.read()
        #expect(note?.songOfTheDay == nil)
        #expect(note?.continueEntries.map(\.songId) == ["MP-1"])
        let none = TopShelfPublisher(store: store, scope: { .publicDomain }, render: { _, _ in nil }, notify: {})
        none.publish(shelves: shelves())
        #expect(store.read() == nil)
    }

    @Test("clearNow empties the note")
    func clearNow() throws {
        let (store, dir) = tempStore()
        defer { try? FileManager.default.removeItem(at: dir) }
        let note = try #require(TopShelfPublisher.makeSnapshot(shelves: shelves(), scope: .publicDomain, now: Date()))
        try store.write(note)
        TopShelfClearing.clearNow(store: store)
        #expect(store.read() == nil)
    }
}
