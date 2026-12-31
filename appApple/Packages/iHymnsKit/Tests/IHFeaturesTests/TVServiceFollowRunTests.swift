// TVServiceFollowRunTests.swift
// IHFeaturesTests
//
// ELI5: Checks the Apple TV's Live tab for a running service: the "Song 3 of 7" line, cue cards between
// songs, the neutral "Song not available" screen, the quiet "Order changed" notice, and that an older
// server (no run block) behaves exactly as it did before.
//
// DETAILED (#2341, plan F1, D-038, D-019 O5). Drives `applySnapshotAndUpdateNotice(_:)` with fabricated
// snapshots, the same seam `TVServiceFollowCoordinatorTests` uses. Nothing touches the Keychain (rule #60).
import Foundation
import Testing
import IHAPI
import IHLive
@testable import IHFeatures
@testable import IHModels

@Suite("TVServiceFollowCoordinator: service run, cue cards, song not available (#2341)")
@MainActor
struct TVServiceFollowRunTests {

    nonisolated private static func makeSong(_ id: String) -> SongDetail {
        let component = SongComponent(type: "verse", number: 1, lines: ["Line 0", "Line 1"], chords: nil, language: nil, lineIds: [0, 1], lineLanguages: nil)
        return SongDetail(
            songId: SongID(rawValue: id) ?? SongID(songbookAbbreviation: "MP", number: 1),
            number: 1, title: "Secret Title \(id)", songbookAbbreviation: "MP", songbookName: "Mission Praise",
            language: "en", copyright: "", tuneName: "", ccli: "", iswc: "",
            verified: false, lyricsPublicDomain: false, musicPublicDomain: false,
            hasAudio: false, hasSheetMusic: false, originCity: "", originCityId: nil, publicId: nil,
            arrangement: nil, writers: [], composers: [], arrangers: [], adaptors: [], translators: [], artists: [],
            components: [component], tags: [], alternativeTitles: [], links: [], works: [], media: [],
            translations: nil, annotations: nil, royaltyIds: nil, subtitle: nil, disambiguation: nil, firstPublishedYear: nil, copyrightYears: nil, copyrightHolder: nil, externalIds: nil
        )
    }

    private func make(hold: Duration = .seconds(60)) -> (TVServiceFollowCoordinator, ProjectionViewModel) {
        let viewModel = ProjectionViewModel(notificationCenter: NotificationCenter(), fetchSongDetail: { id in Self.makeSong(id.rawValue) })
        let engine = ServiceModeEngine(apiClient: APIClient(environment: .dev), persistence: LiveSyncPersistence(defaults: UserDefaults(suiteName: "ihymns.test.follow.\(UUID().uuidString)") ?? .standard, keyPrefix: "test."))
        return (TVServiceFollowCoordinator(projectionViewModel: viewModel, engine: engine, orderNoticeHold: hold), viewModel)
    }

    private func snapshot(_ revision: Int, song: String? = "MP-0031", run: ServiceRun? = nil, unavailable: Bool = false) -> LiveBroadcastSnapshot {
        LiveBroadcastSnapshot(songId: song, componentIndex: 0, state: LiveBroadcastState(run: run), revision: revision, songUnavailable: unavailable)
    }

    @Test("the position line comes from the run block")
    func positionLine() async {
        let (coordinator, _) = make()
        await coordinator.applySnapshotAndUpdateNotice(snapshot(1, run: ServiceRun(position: 3, total: 7, current: .song(title: nil), next: .song(title: "Abide with Me"))))
        #expect(coordinator.runPresentation?.stripText == "Song 3 of 7 · Next: Abide with Me")
        #expect(coordinator.announcement?.text == "Song 3 of 7. Next: Abide with Me.")
    }

    @Test("a hidden next song gives Next: song 4 of 7 and no title anywhere")
    func hiddenNextHasNoTitle() async {
        let (coordinator, _) = make()
        await coordinator.applySnapshotAndUpdateNotice(snapshot(1, run: ServiceRun(position: 3, total: 7, current: .song(title: nil), next: .song(title: nil))))
        #expect(coordinator.runPresentation?.stripText == "Song 3 of 7 · Next: song 4 of 7")
        #expect(coordinator.orderNotice == nil)
    }

    @Test("a cue card is the current step, and it is announced once")
    func cueCard() async {
        let (coordinator, _) = make()
        let cue = ServiceRun(position: 4, total: 7, current: .cue(label: "Prayer"), next: .song(title: nil))
        await coordinator.applySnapshotAndUpdateNotice(snapshot(1, song: nil, run: cue))
        #expect(coordinator.runPresentation?.isCue == true)
        #expect(coordinator.runPresentation?.cueTitle == "Prayer")
        let firstID = coordinator.announcement?.id
        await coordinator.applySnapshotAndUpdateNotice(snapshot(2, song: nil, run: cue))
        #expect(coordinator.announcement?.id == firstID)
        #expect(coordinator.sawCue)
    }

    @Test("song not available clears the old lyrics at once and fetches nothing")
    func songUnavailable() async {
        let (coordinator, viewModel) = make()
        await coordinator.applySnapshotAndUpdateNotice(snapshot(1, song: "MP-0031"))
        #expect(viewModel.song != nil)
        await coordinator.applySnapshotAndUpdateNotice(snapshot(2, song: "MP-0099", unavailable: true))
        #expect(coordinator.isSongUnavailable)
        #expect(viewModel.song == nil)
        #expect(coordinator.songNotice == nil)
        // The next allowed song replaces the neutral screen.
        await coordinator.applySnapshotAndUpdateNotice(snapshot(3, song: "MP-0031"))
        #expect(coordinator.isSongUnavailable == false)
        #expect(viewModel.song != nil)
    }

    @Test("order changed shows once, then clears itself")
    func orderChanged() async throws {
        let (coordinator, _) = make(hold: .milliseconds(50))
        await coordinator.applySnapshotAndUpdateNotice(snapshot(1, run: ServiceRun(position: 3, total: 7, current: .song(title: nil), next: .song(title: "Abide with Me"))))
        await coordinator.applySnapshotAndUpdateNotice(snapshot(2, run: ServiceRun(position: 3, total: 7, current: .song(title: nil), next: .song(title: "Other"))))
        #expect(coordinator.orderNotice == "Order changed: Next is now Other")
        try await Task.sleep(for: .milliseconds(400))
        #expect(coordinator.orderNotice == nil)
    }

    @Test("an older server with no run block: no strip, no notice, lyrics as before")
    func olderServerBehavesAsBefore() async {
        let (coordinator, viewModel) = make()
        await coordinator.applySnapshotAndUpdateNotice(snapshot(1, run: nil))
        #expect(coordinator.runPresentation == nil)
        #expect(coordinator.orderNotice == nil)
        #expect(coordinator.announcement == nil)
        #expect(coordinator.isSongUnavailable == false)
        #expect(viewModel.song != nil)
    }

    @Test("a snapshot with no run after one with a run removes the strip")
    func runClears() async {
        let (coordinator, _) = make()
        await coordinator.applySnapshotAndUpdateNotice(snapshot(1, run: ServiceRun(position: 1, total: 2)))
        #expect(coordinator.runPresentation != nil)
        await coordinator.applySnapshotAndUpdateNotice(snapshot(2, run: nil))
        #expect(coordinator.runPresentation == nil)
    }
}
