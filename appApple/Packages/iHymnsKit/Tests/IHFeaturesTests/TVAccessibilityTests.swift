// TVAccessibilityTests.swift
// IHFeaturesTests
//
// ELI5: Checks the sums behind the Apple TV's VoiceOver and "Larger Text": the size steps up and goes
// back to normal, the section is announced without any of the words, the words are only read on request.
// DETAILED: X1 (#2349). Pure rules only; VoiceOver itself needs a real TV (NOT RUN).
import Foundation
import Testing
import IHLive
@testable import IHModels
@testable import IHFeatures

@Suite("TV accessibility rules")
struct TVAccessibilityTests {
    private static func song() -> SongDetail {
        func part(_ type: String, _ number: Int, _ lines: [String]) -> SongComponent {
            SongComponent(type: type, number: number, lines: lines, chords: nil, language: nil,
                          lineIds: Array(lines.indices), lineLanguages: nil)
        }
        return SongDetail(
            songId: SongID(rawValue: "MP-0001") ?? SongID(songbookAbbreviation: "MP", number: 1),
            number: 1, title: "Song One", songbookAbbreviation: "MP", songbookName: "Mission Praise",
            language: "en", copyright: "", tuneName: "", ccli: "", iswc: "",
            verified: false, lyricsPublicDomain: true, musicPublicDomain: true,
            hasAudio: false, hasSheetMusic: false, originCity: "", originCityId: nil, publicId: nil,
            arrangement: nil, writers: [], composers: [], arrangers: [], adaptors: [], translators: [], artists: [],
            components: [part("verse", 1, ["First words", "More words"]), part("chorus", 1, ["Sing all"]), part("verse", 2, ["Second"])],
            tags: [], alternativeTitles: [], links: [], works: [], media: [],
            translations: nil, annotations: nil, royaltyIds: nil, subtitle: nil, disambiguation: nil,
            firstPublishedYear: nil, copyrightYears: nil, copyrightHolder: nil, externalIds: nil
        )
    }

    @Test("Larger Text steps up and goes back round to normal")
    func stepsAndWraps() {
        var size = 1.0
        var seen: [Double] = []
        for _ in 0..<TVAccessibilityRules.textScaleLadder.count {
            size = TVAccessibilityRules.nextLargerTextScale(current: size)
            seen.append(size)
        }
        #expect(seen == [1.25, 1.5, 1.75, 2.0, 2.5, 1.0])
        #expect(TVAccessibilityRules.nextLargerTextScale(current: 3.0) == 1.0)
        // a size a phone set in between goes to the next step up, never down
        #expect(TVAccessibilityRules.nextLargerTextScale(current: 1.3) == 1.5)
    }

    @Test("The spoken size is plain")
    func spokenSize() {
        #expect(TVAccessibilityRules.textSizeSpoken(1.0) == "Text size normal")
        #expect(TVAccessibilityRules.textSizeSpoken(1.25) == "Text size 125 percent")
    }

    @Test("The section is announced with its place and no lyric words")
    func sectionLabel() {
        let song = Self.song()
        #expect(TVAccessibilityRules.sectionLabel(song: song, componentIndex: 0) == "Verse 1, section 1 of 3")
        #expect(TVAccessibilityRules.sectionLabel(song: song, componentIndex: 1) == "Chorus, section 2 of 3")
        #expect(TVAccessibilityRules.sectionLabel(song: song, componentIndex: 2) == "Verse 2, section 3 of 3")
        #expect(TVAccessibilityRules.sectionLabel(song: song, componentIndex: 9) == nil)
        for index in 0..<3 {
            let label = TVAccessibilityRules.sectionLabel(song: song, componentIndex: index) ?? ""
            #expect(!label.contains("words") && !label.contains("Sing") && !label.contains("Second"))
        }
        let screen = TVAccessibilityRules.screenLabel(state: .lyrics, song: song, componentIndex: 0)
        #expect(screen == "Song One. Verse 1, section 1 of 3.")
        #expect(!screen.contains("First words"))
    }

    @Test("Blank, logo and frozen are said plainly")
    func otherStates() {
        let song = Self.song()
        #expect(TVAccessibilityRules.screenLabel(state: .blackout, song: song, componentIndex: 0) == "Screen is blank")
        #expect(TVAccessibilityRules.screenLabel(state: .logo, song: song, componentIndex: 0) == "iHymns logo is showing")
        #expect(TVAccessibilityRules.screenLabel(state: .lyrics, song: nil, componentIndex: nil) == "No song selected")
        #expect(TVAccessibilityRules.screenLabel(state: .frozen, song: song, componentIndex: 1).hasSuffix("Frozen."))
    }

    @Test("The words are read only on request: a section, or the sung line")
    func readWords() {
        let song = Self.song()
        #expect(TVAccessibilityRules.wordsToRead(song: song, componentIndex: 0, lineIndex: nil) == "First words. More words")
        #expect(TVAccessibilityRules.wordsToRead(song: song, componentIndex: 0, lineIndex: 1) == "More words")
        #expect(TVAccessibilityRules.wordsToRead(song: nil, componentIndex: 0, lineIndex: nil) == nil)
    }

    @Test("The strip is on screen when asked for or when VoiceOver is on")
    func strip() {
        #expect(TVAccessibilityRules.stripIsShown(requested: false, voiceOverRunning: true))
        #expect(TVAccessibilityRules.stripIsShown(requested: true, voiceOverRunning: false))
        #expect(!TVAccessibilityRules.stripIsShown(requested: false, voiceOverRunning: false))
    }

    @Test("Hand-set high contrast gives the high-contrast colours; off leaves the normal ones")
    func highContrast() {
        #expect(TVAccessibilityRules.projectionStyle(handSetHighContrast: true).colourSet == .highContrast)
        #expect(TVAccessibilityRules.projectionStyle(handSetHighContrast: false).colourSet == ProjectionStyle.tv.colourSet)
        // the system's Increase Contrast still wins when the hand switch is off
        #expect(ProjectionStyle.tv.effectiveColourSet(increaseContrast: true) == .highContrast)
    }
}
