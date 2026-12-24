// RemoteAppearanceRulesTests.swift
// IHFeaturesTests
//
// ELI5: Checks the text-size sums and the song name shown on the phone remote.
//
// DETAILED: Apple TV programme T0 (#2332). Pure functions only: no network,
// no Keychain (rule #60).
import Foundation
import IHModels
import Testing
@testable import IHFeatures

@Suite("Remote appearance rules")
struct RemoteAppearanceRulesTests {

    @Test("Larger then larger again keeps moving (the old buttons did nothing the second time)")
    func repeatedPressesMove() {
        let first = RemoteAppearanceRules.nextTextScale(reported: 1.0, lastSent: nil, larger: true)
        let second = RemoteAppearanceRules.nextTextScale(reported: first, lastSent: nil, larger: true)
        #expect(first == 1.1)
        #expect(second == 1.2)
    }

    @Test("An older TV reports nothing: the phone uses what it last sent")
    func olderTVUsesLastSent() {
        let first = RemoteAppearanceRules.nextTextScale(reported: nil, lastSent: nil, larger: false)
        let second = RemoteAppearanceRules.nextTextScale(reported: nil, lastSent: first, larger: false)
        #expect(first == 0.9)
        #expect(second == 0.8)
    }

    @Test("The TV's reported size wins over what the phone last sent")
    func reportedWins() {
        #expect(RemoteAppearanceRules.nextTextScale(reported: 2.0, lastSent: 1.0, larger: true) == 2.1)
    }

    @Test("Size stays inside 0.5 to 3.0")
    func clamps() {
        #expect(RemoteAppearanceRules.nextTextScale(reported: 0.5, lastSent: nil, larger: false) == 0.5)
        #expect(RemoteAppearanceRules.nextTextScale(reported: 3.0, lastSent: nil, larger: true) == 3.0)
    }

    private let known = SongSummary(
        songId: SongID(songbookAbbreviation: "MP", number: 1008), title: "Amazing Grace",
        songbookAbbreviation: "MP", number: 1008, songbookName: "Mission Praise"
    )

    @Test("The title comes from the phone's own list")
    func titleFromCatalogue() {
        #expect(RemoteAppearanceRules.displayTitle(for: known.songId, in: [known]) == "Amazing Grace")
    }

    @Test("A song this account may not see reads 'Song not available'")
    func notAvailable() {
        let other = SongID(songbookAbbreviation: "MP", number: 5)
        #expect(RemoteAppearanceRules.displayTitle(for: other, in: [known]) == "Song not available")
    }

    @Test("No song, or a list not loaded yet, gives no title")
    func nothingYet() {
        #expect(RemoteAppearanceRules.displayTitle(for: nil, in: [known]) == nil)
        #expect(RemoteAppearanceRules.displayTitle(for: known.songId, in: nil) == nil)
    }
}
