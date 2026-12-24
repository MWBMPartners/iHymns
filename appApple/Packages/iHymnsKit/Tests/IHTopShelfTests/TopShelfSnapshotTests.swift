// TopShelfSnapshotTests.swift
// IHTopShelfTests
//
// ELI5: Checks the note the TV banner reads: it survives being saved and read back; it is ignored when
// it is for the wrong kind of reader, too old, or damaged; Song of the Day only counts on its own day.
//
// DETAILED: H2 (#2344, D-045). Pure file work in a temporary folder: no Keychain, no network (rule #60).
import Foundation
import Testing
import IHAppSupport
import IHModels
@testable import IHTopShelf

@Suite("Top Shelf note (H2, #2344)")
struct TopShelfSnapshotTests {
    private let calendar: Calendar = {
        var c = Calendar(identifier: .gregorian)
        c.timeZone = TimeZone(identifier: "UTC")!
        return c
    }()
    private let noon = Date(timeIntervalSince1970: 1_798_113_600) // 2026-12-24 12:00 UTC

    private func entry(_ id: String) -> TopShelfSnapshot.Entry {
        .init(songId: id, title: "Title \(id)", caption: id, picture: "\(id).png")
    }

    private func note(scope: String = "public-domain", at: Date? = nil, sotdDay: String? = "2026-12-24", version: Int = 1) -> TopShelfSnapshot {
        TopShelfSnapshot(scope: scope, writtenAt: at ?? noon, songOfTheDay: entry("MP-1"), songOfTheDayDay: sotdDay,
                         continueEntries: [entry("MP-2")], version: version)
    }

    private func tempStore() -> (TopShelfStore, URL) {
        let url = FileManager.default.temporaryDirectory.appendingPathComponent("topshelf-\(UUID().uuidString)")
        try? FileManager.default.createDirectory(at: url, withIntermediateDirectories: true)
        return (TopShelfStore(folder: url), url)
    }

    @Test("A note survives being written and read back")
    func roundTrip() throws {
        let (store, dir) = tempStore()
        defer { try? FileManager.default.removeItem(at: dir) }
        try store.write(note())
        #expect(store.read() == note())
    }

    @Test("A usable note gives today's song and the continue list")
    func usable() {
        let result = note().usable(now: noon, calendar: calendar)
        #expect(result?.songOfTheDay?.songId == "MP-1")
        #expect(result?.continueEntries.map(\.songId) == ["MP-2"])
    }

    @Test("A note for another scope is ignored whole")
    func wrongScope() {
        #expect(note(scope: "licensed").usable(now: noon, calendar: calendar) == nil)
        #expect(note().usable(expectedScope: "licensed", now: noon, calendar: calendar) == nil)
    }

    @Test("An unknown version is ignored")
    func wrongVersion() { #expect(note(version: 99).usable(now: noon, calendar: calendar) == nil) }

    @Test("A note older than two weeks is ignored; a note from far in the future too")
    func oldDate() {
        let old = noon.addingTimeInterval(-15 * 86_400)
        #expect(note(at: old).usable(now: noon, calendar: calendar) == nil)
        #expect(note(at: noon.addingTimeInterval(3 * 86_400)).usable(now: noon, calendar: calendar) == nil)
    }

    @Test("Song of the Day from another day is dropped but Continue stays")
    func staleSongOfTheDay() {
        let result = note(sotdDay: "2026-12-23").usable(now: noon, calendar: calendar)
        #expect(result?.songOfTheDay == nil)
        #expect(result?.continueEntries.count == 1)
    }

    @Test("Nothing left to show means no banner")
    func nothingLeft() {
        let empty = TopShelfSnapshot(scope: "public-domain", writtenAt: noon, songOfTheDay: entry("MP-1"),
                                     songOfTheDayDay: "2026-12-01", continueEntries: [])
        #expect(empty.usable(now: noon, calendar: calendar) == nil)
    }

    @Test("A damaged, missing or oversized file reads as nothing")
    func damaged() throws {
        let (store, dir) = tempStore()
        defer { try? FileManager.default.removeItem(at: dir) }
        #expect(store.read() == nil)
        try Data("{ not json".utf8).write(to: dir.appendingPathComponent(TopShelfStore.fileName))
        #expect(store.read() == nil)
        try Data(count: 2_000_000).write(to: dir.appendingPathComponent(TopShelfStore.fileName))
        #expect(store.read() == nil)
        #expect(TopShelfStore(folder: nil).read() == nil)
    }

    @Test("Clearing removes the note and every picture, and is safe to repeat")
    func clearing() throws {
        let (store, dir) = tempStore()
        defer { try? FileManager.default.removeItem(at: dir) }
        try store.write(note())
        #expect(store.writePicture(Data([1, 2, 3]), named: "MP-1.png"))
        store.clear()
        store.clear()
        #expect(store.read() == nil)
        #expect(store.pictureURL(named: "MP-1.png") == nil)
    }

    @Test("Picture names that are not plain file names are refused")
    func pictureNames() {
        let (store, dir) = tempStore()
        defer { try? FileManager.default.removeItem(at: dir) }
        for bad in ["../x.png", "a/b.png", "", "..", ".", "a b.png"] {
            #expect(!store.writePicture(Data([1]), named: bad), "\(bad)")
            #expect(store.pictureURL(named: bad) == nil)
        }
        #expect(store.writePicture(Data([1]), named: "MP-1008.png"))
        #expect(store.pictureURL(named: "MP-1008.png") != nil)
    }

    @Test("Unused pictures are removed, used ones kept")
    func prune() {
        let (store, dir) = tempStore()
        defer { try? FileManager.default.removeItem(at: dir) }
        store.writePicture(Data([1]), named: "A-1.png")
        store.writePicture(Data([1]), named: "B-2.png")
        store.prunePictures(keeping: ["A-1.png"])
        #expect(store.pictureURL(named: "A-1.png") != nil)
        #expect(store.pictureURL(named: "B-2.png") == nil)
    }

    @Test("A tile link is understood by the app's one link router, and only that shape")
    func linkRoundTrip() throws {
        let url = try #require(TopShelfLink.url(forSong: "MP-1008"))
        #expect(url.absoluteString == "ihymns://song/MP-1008")
        #expect(DeepLinkRouter.resolve(url) == .song(SongID(rawValue: "MP-1008")!))
        #expect(TopShelfLink.url(forSong: "../x") == nil)
        #expect(TopShelfLink.url(forSong: "") == nil)
        for other in ["ihymns://songbooks", "ihymns://song/MP-1/extra", "ihymns://song/not%20valid", "ihymns://work/abc"] {
            #expect(DeepLinkRouter.resolve(URL(string: other)!) == nil, "\(other)")
        }
    }
}
