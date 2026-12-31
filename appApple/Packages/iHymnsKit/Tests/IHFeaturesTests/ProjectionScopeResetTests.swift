// ProjectionScopeResetTests.swift
// IHFeaturesTests
//
// ELI5: Signing in or out on the TV empties what the projection holds; after a sign-in, a song that
// was refused is asked for again, and a song that is STILL refused never appears. (S1b, #2333.)
import Foundation
import Testing
@testable import IHAPI
@testable import IHFeatures
@testable import IHModels

@Suite("ProjectionViewModel scope reset (#2333)")
@MainActor
struct ProjectionScopeResetTests {
    private static func song(_ id: String) -> SongDetail {
        let c = SongComponent(type: "verse", number: 1, lines: ["A", "B"], chords: nil, language: nil, lineIds: [0, 1], lineLanguages: nil)
        return SongDetail(
            songId: SongID(rawValue: id) ?? SongID(songbookAbbreviation: "MP", number: 1),
            number: 1, title: "T \(id)", songbookAbbreviation: "MP", songbookName: "Mission Praise",
            language: "en", copyright: "", tuneName: "", ccli: "", iswc: "",
            verified: false, lyricsPublicDomain: false, musicPublicDomain: false,
            hasAudio: false, hasSheetMusic: false, originCity: "", originCityId: nil, publicId: nil,
            arrangement: nil, writers: [], composers: [], arrangers: [], adaptors: [], translators: [], artists: [],
            components: [c], tags: [], alternativeTitles: [], links: [], works: [], media: [],
            translations: nil, annotations: nil, royaltyIds: nil, subtitle: nil, disambiguation: nil, firstPublishedYear: nil, copyrightYears: nil, copyrightHolder: nil, externalIds: nil
        )
    }

    private final class Gate: @unchecked Sendable {
        private let lock = NSLock()
        private var open = false
        var isOpen: Bool { lock.lock(); defer { lock.unlock() }; return open }
        func set(_ v: Bool) { lock.lock(); open = v; lock.unlock() }
    }

    @Test("reset clears the song, prepared songs and the frozen picture")
    func resetClears() async {
        let s = Self.song("MP-7001")
        let vm = ProjectionViewModel(notificationCenter: NotificationCenter(), fetchSongDetail: { _ in s })
        await vm.selectSong(songId: s.songId)
        await vm.prepare(songId: SongID(rawValue: "MP-7002")!)
        vm.setDisplayState(.frozen)
        vm.reset()
        #expect(vm.song == nil)
        #expect(vm.preparedSongs.isEmpty)
        #expect(vm.frozenSnapshot == nil)
        #expect(vm.displayState == .lyrics)
        #expect(vm.blockedSongId == nil)
    }

    @Test("signedIn retries a blocked song and shows it once allowed")
    func signedInRetries() async {
        let s = Self.song("MP-7001")
        let gate = Gate()
        let vm = ProjectionViewModel(notificationCenter: NotificationCenter(), fetchSongDetail: { _ in
            if gate.isOpen { return s }
            throw APIError.unauthorized
        })
        #expect(await vm.selectSong(songId: s.songId) == .unavailable)
        #expect(vm.blockedSongId == s.songId)
        gate.set(true)
        await vm.handleScopeReset(reason: ContentScopeReset.Reason.signedIn.rawValue)
        #expect(vm.song?.songId == s.songId)
        #expect(vm.blockedSongId == nil)
    }

    @Test("a song still refused after sign-in is never shown")
    func hiddenStaysHidden() async {
        let s = Self.song("MP-7001")
        let vm = ProjectionViewModel(notificationCenter: NotificationCenter(), fetchSongDetail: { _ in throw APIError.unauthorized })
        await vm.selectSong(songId: s.songId)
        await vm.handleScopeReset(reason: ContentScopeReset.Reason.signedIn.rawValue)
        #expect(vm.song == nil)
        #expect(vm.blockedSongId == s.songId)
    }

    @Test("signedOut and scopeChanged clear and do not retry")
    func noRetryOtherwise() async {
        let s = Self.song("MP-7001")
        let gate = Gate()
        let vm = ProjectionViewModel(notificationCenter: NotificationCenter(), fetchSongDetail: { _ in
            if gate.isOpen { return s }
            throw APIError.unauthorized
        })
        await vm.selectSong(songId: s.songId)
        gate.set(true)
        await vm.handleScopeReset(reason: ContentScopeReset.Reason.signedOut.rawValue)
        #expect(vm.song == nil && vm.blockedSongId == nil)
        await vm.selectSong(songId: s.songId)
        await vm.handleScopeReset(reason: ContentScopeReset.Reason.scopeChanged.rawValue)
        #expect(vm.song == nil)
    }

    @Test("the notification empties a projected song")
    func notificationClears() async throws {
        let s = Self.song("MP-7001")
        let center = NotificationCenter()
        let vm = ProjectionViewModel(notificationCenter: center, fetchSongDetail: { _ in s })
        await vm.selectSong(songId: s.songId)
        center.post(name: .ihContentScopeDidReset, object: nil,
                                        userInfo: [ContentScopeReset.reasonKey: ContentScopeReset.Reason.signedOut.rawValue])
        for _ in 0..<50 where vm.song != nil { try await Task.sleep(nanoseconds: 20_000_000) }
        #expect(vm.song == nil)
    }
}
