// PhonePresenterTests.swift
// IHFeaturesTests
//
// ELI5: Proves the "words on a projector / TV / AirPlay screen" brain does the safe thing: a song the
// reader may not see never reaches the outside screen, and when what they may see changes the screen is
// emptied. No view, no network (#2283 step 13, D-017).
import Foundation
import Testing
@testable import IHAPI
@testable import IHFeatures
@testable import IHModels

@Suite("PhonePresenter (#2283 step 13)")
@MainActor
struct PhonePresenterTests {

    private static func song(_ id: String, lines: Int = 3) -> SongDetail {
        let component = SongComponent(
            type: "verse", number: 1, lines: (0..<lines).map { "Line \($0)" },
            chords: nil, language: nil, lineIds: Array(0..<lines), lineLanguages: nil
        )
        return SongDetail(
            songId: SongID(rawValue: id) ?? SongID(songbookAbbreviation: "MP", number: 1),
            number: 1, title: "Song \(id)", songbookAbbreviation: "MP", songbookName: "Mission Praise",
            language: "en", copyright: "", tuneName: "", ccli: "", iswc: "",
            verified: false, lyricsPublicDomain: true, musicPublicDomain: true,
            hasAudio: false, hasSheetMusic: false, originCity: "", originCityId: nil, publicId: nil,
            arrangement: nil, writers: [], composers: [], arrangers: [], adaptors: [], translators: [], artists: [],
            components: [component], tags: [], alternativeTitles: [], links: [], works: [], media: [],
            translations: nil, annotations: nil, royaltyIds: nil, subtitle: nil, disambiguation: nil,
            firstPublishedYear: nil, copyrightYears: nil, copyrightHolder: nil, externalIds: nil
        )
    }

    private static let allowed = Self.song("MP-0001")

    /// A fetcher that allows one id and refuses every other the way the server does for a hidden song.
    private static func fetcher(allowing allowed: SongDetail) -> @Sendable (SongID) async throws -> SongDetail {
        { id in
            if id == allowed.songId { return allowed }
            throw APIError.unauthorized
        }
    }

    @Test("a song the reader may see is shown and the screen is switched on")
    func showsAllowedSong() async {
        let presenter = PhonePresenter(notificationCenter: NotificationCenter(), fetchSongDetail: Self.fetcher(allowing: Self.allowed))
        let result = await presenter.show(songId: Self.allowed.songId)
        #expect(result == .shown)
        #expect(presenter.isOn)
        #expect(presenter.projection.song?.songId == Self.allowed.songId)
        #expect(presenter.problem == nil)
    }

    @Test("D-017: a song the server hides is never put on the screen, and nothing from before stays up")
    func hiddenSongLeavesScreenEmpty() async throws {
        let hidden = try #require(SongID(rawValue: "MP-0002"))
        let presenter = PhonePresenter(notificationCenter: NotificationCenter(), fetchSongDetail: Self.fetcher(allowing: Self.allowed))
        _ = await presenter.show(songId: Self.allowed.songId)
        let result = await presenter.show(songId: hidden)
        #expect(result == .unavailable)
        #expect(presenter.projection.song == nil)
        #expect(presenter.projection.renderedContent.song == nil)
        #expect(presenter.problem != nil)
    }

    @Test("a failed song fetch also leaves the screen empty and says why")
    func failureLeavesScreenEmpty() async throws {
        let presenter = PhonePresenter(notificationCenter: NotificationCenter(), fetchSongDetail: { _ in throw APIError.decoding })
        let id = try #require(SongID(rawValue: "MP-0001"))
        let result = await presenter.show(songId: id)
        guard case .failed = result else { Issue.record("expected .failed, got \(result)"); return }
        #expect(presenter.projection.song == nil)
        #expect(presenter.problem?.isEmpty == false)
    }

    @Test("clear() empties a shown, even frozen, song but keeps the screen switched on")
    func clearEmptiesEvenFrozen() async {
        let presenter = PhonePresenter(notificationCenter: NotificationCenter(), fetchSongDetail: Self.fetcher(allowing: Self.allowed))
        _ = await presenter.show(songId: Self.allowed.songId)
        presenter.projection.setDisplayState(.frozen)
        #expect(presenter.projection.renderedContent.song != nil)
        presenter.clear()
        #expect(presenter.projection.song == nil)
        #expect(presenter.projection.renderedContent.song == nil)
        #expect(presenter.projection.displayState == .lyrics)
        #expect(presenter.isOn)
        #expect(presenter.requestedSongId == nil)
    }

    @Test("clear() also drops songs fetched ahead of time, so a changed scope cannot bring one back")
    func clearDropsPreparedSongs() async {
        let presenter = PhonePresenter(notificationCenter: NotificationCenter(), fetchSongDetail: Self.fetcher(allowing: Self.allowed))
        _ = await presenter.projection.prepare(songId: Self.allowed.songId)
        #expect(!presenter.projection.preparedSongs.isEmpty)
        presenter.clear()
        #expect(presenter.projection.preparedSongs.isEmpty)
    }

    @Test("stop() switches the screen off and empties it")
    func stopSwitchesOff() async {
        let presenter = PhonePresenter(notificationCenter: NotificationCenter(), fetchSongDetail: Self.fetcher(allowing: Self.allowed))
        _ = await presenter.show(songId: Self.allowed.songId)
        presenter.stop()
        #expect(!presenter.isOn)
        #expect(presenter.projection.song == nil)
    }

    @Test("a slow fetch that finishes after clear() cannot put a song back")
    func lateFetchAfterClearIsDropped() async throws {
        let gate = AsyncStream<Void>.makeStream()
        let song = Self.allowed
        let presenter = PhonePresenter(notificationCenter: NotificationCenter(), fetchSongDetail: { _ in
            for await _ in gate.stream { break }
            return song
        })
        let task = Task { await presenter.show(songId: song.songId) }
        try await Task.sleep(for: .milliseconds(100))
        presenter.clear()
        gate.continuation.yield()
        _ = await task.value
        #expect(presenter.projection.song == nil)
    }

    @Test("two quick shows: the older answer arriving late changes nothing, the newer song stays up")
    func olderShowCannotWipeNewer() async throws {
        let a = Self.song("MP-0001"), b = Self.song("MP-0002")
        let gate = AsyncStream<Void>.makeStream()
        let presenter = PhonePresenter(notificationCenter: NotificationCenter(), fetchSongDetail: { id in
            if id == a.songId { for await _ in gate.stream { break }; return a }
            return b
        })
        let first = Task { await presenter.show(songId: a.songId) }
        try await Task.sleep(for: .milliseconds(100))
        _ = await presenter.show(songId: b.songId)
        gate.continuation.yield()
        _ = await first.value
        #expect(presenter.projection.song?.songId == b.songId)
        #expect(presenter.problem == nil)
        #expect(presenter.requestedSongId == b.songId)
    }

    @Test("support is reported for iOS 27+ only, and only on iPhone/iPad builds")
    func supportRule() {
        #if os(iOS)
        let expected = ProcessInfo.processInfo.isOperatingSystemAtLeast(OperatingSystemVersion(majorVersion: 27, minorVersion: 0, patchVersion: 0))
        #expect(PhonePresenter.isSupportedHere == expected)
        #else
        #expect(!PhonePresenter.isSupportedHere)
        #endif
    }

    @Test("the plain-words message is empty for success and set for the other results")
    func messages() {
        #expect(PhonePresenter.message(for: .shown) == nil)
        #expect(PhonePresenter.message(for: .unavailable)?.isEmpty == false)
        #expect(PhonePresenter.message(for: .failed("boom")) == "boom")
    }
}
