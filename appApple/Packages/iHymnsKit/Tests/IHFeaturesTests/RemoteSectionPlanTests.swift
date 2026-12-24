// RemoteSectionPlanTests.swift
// IHFeaturesTests
//
// ELI5: Checks the phone remote's section list: its numbers match what the TV works out (even for a
// repeated chorus and a custom order), it hides when the TV disagrees, and a tap sends only today's
// "show this song at this section" message. (#2346)
import Foundation
import Testing
@testable import IHFeatures
@testable import IHLive
@testable import IHModels

@Suite("RemoteSectionPlan (#2346)")
struct RemoteSectionPlanTests {
    private static func comp(_ type: String, _ number: Int, _ lines: [String]) -> SongComponent {
        SongComponent(type: type, number: number, lines: lines, chords: nil, language: nil,
                      lineIds: Array(1...max(lines.count, 1)), lineLanguages: nil)
    }

    static func detail(components: [SongComponent], arrangement: [Int]?) -> SongDetail {
        SongDetail(
            songId: SongID(songbookAbbreviation: "MP", number: 1), number: 1, title: "T", songbookAbbreviation: "MP",
            songbookName: "Mission Praise", language: "en", copyright: "", tuneName: "", ccli: "", iswc: "",
            verified: false, lyricsPublicDomain: false, musicPublicDomain: false, hasAudio: false, hasSheetMusic: false,
            originCity: "", originCityId: nil, publicId: nil, arrangement: arrangement, writers: [], composers: [],
            arrangers: [], adaptors: [], translators: [], artists: [], components: components, tags: [],
            alternativeTitles: [], links: [], works: [], media: [], translations: nil, annotations: nil,
            royaltyIds: nil, subtitle: nil, disambiguation: nil, firstPublishedYear: nil, copyrightYears: nil,
            copyrightHolder: nil, externalIds: nil
        )
    }

    private static let components = [
        comp("verse", 1, ["a", "b"]), comp("chorus", 0, ["c"]), comp("verse", 2, ["d", "e", "f"])
    ]

    @Test("labels: numbers only where a kind repeats, 'again' for a repeated entry")
    func labels() {
        let plan = RemoteSectionPlan(detail: Self.detail(components: Self.components, arrangement: [0, 1, 2, 1]))
        #expect(plan.sections.map(\.label) == ["Verse 1", "Chorus", "Verse 2", "Chorus (again)"])
    }

    @Test("section numbers match what the TV resolves, including repeats and custom order")
    func matchesTVMap() {
        for arrangement in [nil, [0, 1, 2, 1], [2, 1, 0]] as [[Int]?] {
            let detail = Self.detail(components: Self.components, arrangement: arrangement)
            let plan = RemoteSectionPlan(detail: detail)
            let map = ProjectionSongMap(detail: detail)
            #expect(plan.sections.count == map.componentLineCounts.count)
            #expect(plan.sections.map { $0.lines.count } == map.componentLineCounts)
        }
    }

    @Test("a tap sends today's selectSong with the section number and no lyric text")
    func tapSendsSelectSong() {
        let plan = RemoteSectionPlan(detail: Self.detail(components: Self.components, arrangement: nil))
        #expect(plan.intent(forSection: 1) == .selectSong(songId: plan.songId, componentIndex: 1, lineIndex: nil))
        #expect(plan.intent(forSection: 3) == nil)
        #expect(plan.intent(forSection: -1) == nil)
    }

    @Test("the list is hidden unless the TV reports the same number of sections")
    func hiddenWhenCountsDiffer() {
        let plan = RemoteSectionPlan(detail: Self.detail(components: Self.components, arrangement: nil))
        #expect(plan.matches(tvSectionCount: 3))
        #expect(!plan.matches(tvSectionCount: 4))
        #expect(!plan.matches(tvSectionCount: nil))
    }

    @Test("the current section is only marked when the TV is on this song and in range")
    func currentIndex() {
        let plan = RemoteSectionPlan(detail: Self.detail(components: Self.components, arrangement: nil))
        func state(_ id: SongID?, _ index: Int?) -> IHRPState {
            IHRPState(songId: id, componentIndex: index, lineIndex: nil, displayState: .lyrics, revision: 1, sectionCount: 3)
        }
        #expect(plan.currentIndex(in: state(plan.songId, 2)) == 2)
        #expect(plan.currentIndex(in: state(plan.songId, 9)) == nil)
        #expect(plan.currentIndex(in: state(SongID(songbookAbbreviation: "CP", number: 5), 1)) == nil)
    }
}
