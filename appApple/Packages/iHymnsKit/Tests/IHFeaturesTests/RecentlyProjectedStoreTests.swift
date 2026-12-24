// RecentlyProjectedStoreTests.swift
// IHFeaturesTests
//
// ELI5: Checks the TV's "shown on this screen lately" notebook: newest first, a repeat moves to the
// front, at most 20, can be emptied, and it stores no titles.
//
// DETAILED: H1 (#2343). Uses a throwaway `UserDefaults` suite, never the real one; no Keychain (rule #60).
import Foundation
import Testing
@testable import IHFeatures
@testable import IHModels

@Suite("RecentlyProjectedStore (H1, #2343)")
struct RecentlyProjectedStoreTests {
    private func makeDefaults() -> UserDefaults {
        // swiftlint:disable:next force_unwrapping
        UserDefaults(suiteName: "ihtest.recentlyprojected.\(UUID().uuidString)")!
    }
    private func id(_ n: Int) -> SongID { SongID(songbookAbbreviation: "MP", number: n) }

    @Test("Newest first; a repeat moves to the front without duplicating")
    func orderAndDuplicates() {
        let store = RecentlyProjectedStore(defaults: makeDefaults())
        store.record(id(1)); store.record(id(2)); store.record(id(1))
        #expect(store.load().map(\.songId) == [id(1), id(2)])
    }

    @Test("Keeps at most 20")
    func limit() {
        let store = RecentlyProjectedStore(defaults: makeDefaults())
        for n in 1...30 { store.record(id(n)) }
        let loaded = store.load()
        #expect(loaded.count == 20)
        #expect(loaded.first?.songId == id(30))
    }

    @Test("clear empties it")
    func clears() {
        let store = RecentlyProjectedStore(defaults: makeDefaults())
        store.record(id(1)); store.clear()
        #expect(store.load().isEmpty)
    }

    @Test("What is written has no title")
    func noTitleStored() throws {
        let defaults = makeDefaults()
        let store = RecentlyProjectedStore(defaults: defaults, key: "k")
        store.record(id(1))
        let data = try #require(defaults.data(forKey: "k"))
        let text = String(decoding: data, as: UTF8.self).lowercased()
        #expect(!text.contains("title"))
    }
}
