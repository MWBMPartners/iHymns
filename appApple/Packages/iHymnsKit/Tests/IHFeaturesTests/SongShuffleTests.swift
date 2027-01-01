// SongShuffleTests.swift
// IHFeaturesTests
//
// ELI5: Checks the shuffle picks only from what it was given, keeps to the chosen languages and book,
// uses only saved songs offline, and does not give the same song twice running. (#2580)
import Testing
@testable import IHFeatures
@testable import IHModels

/// The same numbers every run.
private struct FixedGenerator: RandomNumberGenerator {
    var state: UInt64 = 42
    mutating func next() -> UInt64 {
        state &+= 0x9E37_79B9_7F4A_7C15
        var z = state
        z = (z ^ (z >> 30)) &* 0xBF58_476D_1CE4_E5B9
        z = (z ^ (z >> 27)) &* 0x94D0_49BB_1331_11EB
        return z ^ (z >> 31)
    }
}

@Suite("SongShuffle (#2580)")
struct SongShuffleTests {
    private static func song(_ abbr: String, _ number: Int, _ language: String) -> SongSummary {
        SongSummary(songId: SongID(songbookAbbreviation: abbr, number: number), title: "\(abbr) \(number)",
                    songbookAbbreviation: abbr, number: number, songbookName: abbr, language: language)
    }

    private let songs = [song("MP", 1, "en"), song("MP", 2, "cy"), song("CP", 1, ""), song("CP", 2, "fr")]

    private func picks(
        _ pool: SongPool, languages: Set<String> = [], book: String? = nil, current: SongID? = nil
    ) -> (ids: Set<SongID>, outcomes: [ShuffleOutcome]) {
        var generator = FixedGenerator()
        let outcomes = (0..<200).map { _ in
            SongShuffle.pick(from: pool, languages: languages, book: book, current: current, using: &generator)
        }
        let ids = outcomes.compactMap { outcome -> SongID? in
            if case .song(let song) = outcome { return song.songId }
            return nil
        }
        return (Set(ids), outcomes)
    }

    @Test("only songs from the list given, and all of them in time")
    func fromTheList() {
        #expect(picks(SongPool(songs: songs)).ids == Set(songs.map(\.songId)))
    }

    @Test("the chosen languages, plus songs with no language")
    func languages() {
        #expect(picks(SongPool(songs: songs), languages: ["cy"]).ids == [songs[1].songId, songs[2].songId])
        let none = picks(SongPool(songs: [songs[0]]), languages: ["de"])
        #expect(none.outcomes.allSatisfy { $0 == .noSongsInLanguages })
    }

    @Test("one songbook")
    func book() {
        #expect(picks(SongPool(songs: songs), book: "CP").ids == [songs[2].songId, songs[3].songId])
    }

    @Test("offline gives only saved songs, or asks for some to be saved")
    func offline() {
        let saved = SongPool(songs: songs, isOffline: true, savedSongIDs: [songs[3].songId])
        #expect(picks(saved).ids == [songs[3].songId])
        let nothing = picks(SongPool(songs: songs, isOffline: true))
        #expect(nothing.outcomes.allSatisfy { $0 == .nothingSaved })
    }

    @Test("an empty list gives a message, not a song")
    func empty() {
        var generator = FixedGenerator()
        let outcome = SongShuffle.pick(from: SongPool(songs: []), using: &generator)
        #expect(outcome == .noSongs)
        #expect(outcome.message != nil)
    }

    @Test("never the current song, unless it is the only one")
    func noRepeat() {
        #expect(!picks(SongPool(songs: songs), current: songs[0].songId).ids.contains(songs[0].songId))
        #expect(picks(SongPool(songs: [songs[0]]), current: songs[0].songId).ids == [songs[0].songId])
    }
}
