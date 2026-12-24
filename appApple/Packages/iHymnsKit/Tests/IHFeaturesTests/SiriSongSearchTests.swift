// SiriSongSearchTests.swift
// IHFeaturesTests
//
// ELI5: Checks the rule behind "Search iHymns for these words" — title beats lyric match, it still works
// offline, a slow server is not waited for, and a song this device may not show is never offered.
// #2347 (V1). Pure: no `AppDependencyManager`, no Keychain, no network.
#if os(iOS) || os(macOS) || os(visionOS)
import Foundation
import Testing
@testable import IHFeatures
@testable import IHModels

@Suite("SiriSongSearch (#2347)")
struct SiriSongSearchTests {

    private func song(_ abbr: String, _ n: Int, _ title: String) -> SongSummary {
        SongSummary(songId: SongID(songbookAbbreviation: abbr, number: n), title: title,
                    songbookAbbreviation: abbr, number: n, songbookName: "Mission Praise")
    }

    private struct Boom: Error {}

    @Test("a title match comes before a lyric match from the server")
    func titleBeatsLyric() async {
        let catalogue = [song("MP", 1, "Amazing Grace"), song("MP", 2, "Other Song")]
        let results = await SiriSongSearch.search(words: "amazing grace", catalogue: catalogue) { _ in
            [catalogue[1], catalogue[0]] // server puts the lyric hit first
        }
        #expect(results.map(\.title) == ["Amazing Grace", "Other Song"])
    }

    @Test("an exact title beats a title that only starts with the words")
    func exactTitleFirst() {
        let a = song("MP", 1, "Grace Abounding")
        let b = song("MP", 2, "Grace")
        let merged = SiriSongSearch.merge(words: "grace", local: [a, b], catalogue: [a, b], server: [])
        #expect(merged.map(\.title) == ["Grace", "Grace Abounding"])
    }

    @Test("offline: a failing server still gives the on-device answers")
    func offlineFallback() async {
        let catalogue = [song("MP", 1, "Amazing Grace")]
        let results = await SiriSongSearch.search(words: "amazing", catalogue: catalogue) { _ in throw Boom() }
        #expect(results.map(\.title) == ["Amazing Grace"])
    }

    @Test("a slow server is not waited for")
    func slowServerTimesOut() async {
        let catalogue = [song("MP", 1, "Amazing Grace")]
        let start = ContinuousClock.now
        let results = await SiriSongSearch.search(words: "amazing", catalogue: catalogue,
                                                  serverSearch: { _ in try await Task.sleep(for: .seconds(30)); return [] },
                                                  timeout: .milliseconds(150))
        #expect(results.count == 1)
        #expect(ContinuousClock.now - start < .seconds(5))
    }

    @Test("a lyric-only match comes from the server when no title matches")
    func lyricMatchFromServer() async {
        let hit = song("MP", 7, "Be Thou My Vision")
        let results = await SiriSongSearch.search(words: "high king of heaven", catalogue: [hit]) { _ in [hit] }
        #expect(results.map(\.title) == ["Be Thou My Vision"])
    }

    @Test("hidden songs are never offered: a server hit missing from the scoped catalogue is dropped")
    func hiddenSongNeverOffered() async {
        let visible = song("MP", 1, "Amazing Grace")
        let hidden = song("CP", 99, "Licensed Song")
        let results = await SiriSongSearch.search(words: "grace", catalogue: [visible]) { _ in [hidden, visible] }
        #expect(results.map(\.id) == [visible.id])
        #expect(!results.contains { $0.songId == hidden.songId })
    }

    @Test("results are de-duplicated and capped")
    func dedupeAndCap() {
        let many = (1...30).map { song("MP", $0, "Song \($0)") }
        let merged = SiriSongSearch.merge(words: "song", local: many, catalogue: many, server: many)
        #expect(merged.count == SiriSongSearch.resultLimit)
        #expect(Set(merged.map(\.songId)).count == merged.count)
    }

    @Test("empty words give nothing")
    func emptyWords() async {
        let results = await SiriSongSearch.search(words: "   ", catalogue: [song("MP", 1, "A")]) { _ in [] }
        #expect(results.isEmpty)
    }

    @Test("outcome: one match opens the song, several or none show the search screen")
    func outcomes() {
        let a = song("MP", 1, "A"), b = song("MP", 2, "B")
        #expect(SiriSongSearch.outcome(for: [a]) == .openSong(a.songId))
        #expect(SiriSongSearch.outcome(for: [a, b]) == .showSearch)
        #expect(SiriSongSearch.outcome(for: []) == .showSearch)
    }

    @Test("Show on TV reports that no TV is connected until R1 lands")
    @MainActor func noTVConnected() {
        #expect(ShowOnTVHandOff.connectedTV == nil)
    }
}
#endif
