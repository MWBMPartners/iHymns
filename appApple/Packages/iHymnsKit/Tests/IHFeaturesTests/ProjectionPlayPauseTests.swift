// ProjectionPlayPauseTests.swift
// IHFeaturesTests
//
// ELI5: Checks what the Play/Pause button does: a quick press goes on, a long hold blanks, and
// a quick press while blank only brings the words back. (#2339)
import Foundation
import Testing
@testable import IHFeatures
@testable import IHModels

@Suite("Play/Pause press (#2339)")
@MainActor
struct ProjectionPlayPauseTests {
    private let songId = SongID(songbookAbbreviation: "MP", number: 1)

    private func makeViewModel() -> ProjectionViewModel {
        let components = (0..<3).map { index in
            SongComponent(
                type: "verse", number: index + 1, lines: ["A", "B"],
                chords: nil, language: nil, lineIds: [0, 1], lineLanguages: nil
            )
        }
        let song = SongDetail(
            songId: songId, number: 1, title: "Test", songbookAbbreviation: "MP", songbookName: "Mission Praise",
            language: "en", copyright: "", tuneName: "", ccli: "", iswc: "",
            verified: false, lyricsPublicDomain: false, musicPublicDomain: false,
            hasAudio: false, hasSheetMusic: false, originCity: "", originCityId: nil, publicId: nil,
            arrangement: nil, writers: [], composers: [], arrangers: [], adaptors: [], translators: [], artists: [],
            components: components, tags: [], alternativeTitles: [], links: [], works: [], media: [],
            translations: nil, annotations: nil, royaltyIds: nil, subtitle: nil, disambiguation: nil, firstPublishedYear: nil, copyrightYears: nil, copyrightHolder: nil, externalIds: nil
        )
        return ProjectionViewModel(notificationCenter: NotificationCenter(), fetchSongDetail: { _ in song })
    }

    @Test("a short press goes to the next section and never blanks")
    func shortAdvances() async {
        let vm = makeViewModel()
        _ = await vm.selectSong(songId: songId)
        let before = vm.position
        #expect(vm.handlePlayPause(.short) == .advanced)
        #expect(vm.displayState == .lyrics)
        #expect(vm.position != before)
    }

    @Test("a long press blanks the screen")
    func longBlanks() async {
        let vm = makeViewModel()
        _ = await vm.selectSong(songId: songId)
        #expect(vm.handlePlayPause(.long) == .blanked)
        #expect(vm.displayState == .blackout)
    }

    @Test("a short press while blank restores the words and does not advance")
    func shortWhileBlank() async {
        let vm = makeViewModel()
        _ = await vm.selectSong(songId: songId)
        vm.handlePlayPause(.long)
        let before = vm.position
        var advanced = false
        #expect(vm.handlePlayPause(.short, advance: { advanced = true }) == .restoredWords)
        #expect(vm.displayState == .lyrics)
        #expect(vm.position == before)
        #expect(!advanced)
    }

    @Test("a long press while already blank stays blank")
    func longWhileBlank() async {
        let vm = makeViewModel()
        _ = await vm.selectSong(songId: songId)
        vm.handlePlayPause(.long)
        #expect(vm.handlePlayPause(.long) == .ignored)
        #expect(vm.displayState == .blackout)
    }

    @Test("the page-aware advance closure is used instead of the plain next")
    func customAdvance() async {
        let vm = makeViewModel()
        _ = await vm.selectSong(songId: songId)
        let before = vm.position
        var called = 0
        vm.handlePlayPause(.short, advance: { called += 1 })
        #expect(called == 1)
        #expect(vm.position == before)
    }

    @Test("one physical press is short OR long, never both")
    func trackerNeverBoth() {
        var quick = PlayPausePressTracker()
        quick.down()
        #expect(quick.up() == .short)
        #expect(quick.up() == nil)

        var held = PlayPausePressTracker()
        held.down()
        #expect(held.holdElapsed() == .long)
        #expect(held.holdElapsed() == nil)
        #expect(held.up() == nil)

        var late = PlayPausePressTracker()
        #expect(late.holdElapsed() == nil)
        late.down()
        late.cancel()
        #expect(late.up() == nil)
        #expect(late.holdElapsed() == nil)
    }
}
