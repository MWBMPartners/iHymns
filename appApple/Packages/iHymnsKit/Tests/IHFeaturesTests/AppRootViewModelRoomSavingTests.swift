// AppRootViewModelRoomSavingTests.swift
// IHFeaturesTests
//
// ELI5: While a person who may not see every song follows a church's live service, nothing is written to
// the device, and nothing already there is deleted (#2607, D-264). A person who is licensed in their own
// right saves as always.
import Foundation
import Testing
import IHAPITestSupport
import IHTestFixtures
@testable import IHAPI
@testable import IHAppSupport
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Nothing is saved while following a service unlicensed (#2607, D-264)", .serialized)
struct AppRootViewModelRoomSavingTests {

    private static let roomToken = String(repeating: "r", count: 43)
    private static let songId = SongID(songbookAbbreviation: "MP", number: 31)
    private static let oldSongId = SongID(songbookAbbreviation: "MP", number: 1)

    private actor MemoryStore: TokenStoring {
        private var value: String? = "own"
        func save(_ token: String) async throws { value = token }
        func load() async throws -> String? { value }
        func delete() async throws { value = nil }
    }

    private struct App {
        let model: AppRootViewModel
        let client: APIClient
        let spotlight: RoomSpotlightSpy
        let fetches: LockedCounter
        let projected: RecentlyProjectedStore

        func join() async { await client.updateServicePresenceToken(AppRootViewModelRoomSavingTests.roomToken) }
        func leave() async { await client.updateServicePresenceToken(nil) }
        func savedIds() async throws -> [String] { try await model.offlineStore.allSavedSongs().map(\.songId.rawValue).sorted() }
        func fileBytes() async throws -> Int { try await model.offlineStore.totalCachedMediaBytes() }

        @MainActor
        func song(_ id: SongID = AppRootViewModelRoomSavingTests.songId) -> SongDetailViewModel {
            let fetches = fetches
            return SongDetailViewModel(
                songId: id, rootViewModel: model,
                mediaFetcher: { _ in fetches.increment(); return Data(repeating: 1, count: 100) },
                mediaConditionalFetcher: { _, _ in fetches.increment(); return .notModified }
            )
        }

        @MainActor
        func bulk() -> SongbookBulkSaveViewModel {
            let fetches = fetches
            return SongbookBulkSaveViewModel(rootViewModel: model) { _ in
                fetches.increment()
                return Data(repeating: 1, count: 100)
            }
        }
    }

    @MainActor
    private func app(_ site: RoomSite, word: ContentScope?) throws -> App {
        let suite = "test.roomsave.\(UUID().uuidString)"
        let defaults = try #require(UserDefaults(suiteName: suite))
        let memory = ContentScopeMemory(defaults: defaults)
        if let word { memory.save(word) }
        let client = APIClient(
            environment: .dev, session: MockURLProtocol.makeSession { try site.answer($0) },
            retryBaseDelaySeconds: 0.001
        )
        let spotlight = RoomSpotlightSpy()
        let model = AppRootViewModel(
            sessionController: SessionController(tokenStore: MemoryStore(), apiClient: client),
            apiClient: client,
            offlineStore: try OfflineStore(path: nil, mediaCacheDirectory: FileManager.default.temporaryDirectory
                .appendingPathComponent(suite, isDirectory: true)),
            liveFollowEngine: LiveFollowEngine(apiClient: client),
            recentlyViewedStore: RecentlyViewedStore(defaults: defaults),
            usageActivityStore: UsageActivityStore(defaults: defaults),
            spotlightIndexer: SpotlightIndexer(index: spotlight, defaults: defaults)
        )
        model.contentScopeMemory = memory
        model.contentScopeCenter = NotificationCenter()
        return App(model: model, client: client, spotlight: spotlight, fetches: LockedCounter(),
                   projected: RecentlyProjectedStore(defaults: defaults))
    }

    private static let unlicensed: [ContentScope?] = [.publicDomain, nil]

    @MainActor
    private static func wait(_ until: () async -> Bool) async throws {
        for _ in 0..<300 {
            if await until() { return }
            try await Task.sleep(for: .milliseconds(10))
        }
    }

    private static func summaries(_ ids: [SongID]) -> [SongSummary] {
        ids.map { SongSummary(songId: $0, title: $0.rawValue, songbookAbbreviation: "MP", number: nil) }
    }

    @MainActor
    private static func run(_ bulk: SongbookBulkSaveViewModel) async throws {
        try await wait { await bulk.phase != .running }
    }

    @Test("Opening a song records nothing and sends no view")
    @MainActor
    func openingRecordsNothing() async throws {
        for word in Self.unlicensed {
            let site = RoomSite()
            let app = try app(site, word: word)
            await app.join()
            await app.song().load()
            try await Task.sleep(for: .milliseconds(100))
            #expect(app.model.recentlyViewedSongs.isEmpty)
            #expect(app.model.usageActivityStore.snapshot().songCounters.isEmpty)
            #expect(site.views == 0)
        }
    }

    @Test("Save for Offline writes no song and no file, stays unsaved and says why")
    @MainActor
    func saveIsRefused() async throws {
        for word in Self.unlicensed {
            let app = try app(RoomSite(), word: word)
            await app.join()
            let page = app.song()
            await page.load()
            await page.toggleOfflineSave()
            #expect(page.isSavedOffline == false)
            #expect(page.saveProblem == AppRootViewModel.notSavedInServiceMessage)
            #expect(try await app.savedIds().isEmpty)
            #expect(try await app.fileBytes() == 0)
            #expect(app.fetches.current == 0)
        }
    }

    @Test("The two doors to the store refuse")
    @MainActor
    func doorsRefuse() async throws {
        let app = try app(RoomSite(), word: .publicDomain)
        let detail = try APIClient.decodeSongDetail(from: ContractFixtures.songDetail())
        let asset = SongMediaAsset(id: 42, kind: SongMediaAsset.Kind.audio, fileName: "a.mp3", mimeType: "audio/mpeg",
                                   sizeBytes: 1, annotation: "", sortOrder: 0, streamUrl: "/song-media/42")
        await app.join()
        await #expect(throws: (any Error).self) { try await app.model.saveSongForOffline(detail) }
        await #expect(throws: (any Error).self) {
            try await app.model.cacheMediaForOffline(songId: detail.songId, asset: asset, data: Data([1]))
        }
        await app.leave()
        await #expect(throws: (any Error).self) { try await app.model.saveSongForOffline(detail, fromRoom: true) }
        #expect(try await app.savedIds().isEmpty)
        #expect(try await app.fileBytes() == 0)
        try await app.model.saveSongForOffline(detail)
    }

    @Test("Save All writes nothing and says why")
    @MainActor
    func saveAllIsRefused() async throws {
        let site = RoomSite()
        let app = try app(site, word: .publicDomain)
        await app.join()
        let bulk = app.bulk()
        bulk.start(songs: Self.summaries([Self.songId, Self.oldSongId]), includeMedia: true)
        try await Self.run(bulk)
        #expect(bulk.phase == .blocked)
        #expect(bulk.savedCount == 0)
        #expect(site.details.isEmpty)
        #expect(try await app.savedIds().isEmpty)
    }

    @Test("Joining halfway through Save All stops it; songs saved before stay")
    @MainActor
    func joiningStopsSaveAll() async throws {
        let site = RoomSite()
        let app = try app(site, word: .publicDomain)
        let bulk = app.bulk()
        site.hold(Self.songId.rawValue)
        bulk.start(songs: Self.summaries([Self.oldSongId, Self.songId]), includeMedia: false)
        try await Self.wait { site.isHolding }
        await app.join()
        site.release()
        try await Self.run(bulk)
        #expect(bulk.phase == .blocked)
        #expect(bulk.savedCount == 1)
        #expect(try await app.savedIds() == [Self.oldSongId.rawValue])
    }

    @Test("A saved song's file is not refreshed, and everything kept before stays; it opens and can be removed")
    @MainActor
    func keptThingsStay() async throws {
        let site = RoomSite()
        let app = try app(site, word: .publicDomain)
        let first = app.song()
        await first.load()
        await first.toggleOfflineSave()
        #expect(try await app.savedIds() == [Self.songId.rawValue])
        let long = Date().addingTimeInterval(-(MediaCacheRevalidationPolicy.defaultStaleAfter + 3_600))
        try await app.model.offlineStore.markCachedMediaValidated(songId: Self.songId, mediaAssetId: 42, at: long)
        let bytes = try await app.fileBytes()
        let recent = app.model.recentlyViewedSongs
        let fetched = app.fetches.current

        await app.join()
        let page = app.song()
        await page.load()
        #expect(app.fetches.current == fetched)
        #expect(page.isSavedOffline)
        await app.leave()
        #expect(try await app.savedIds() == [Self.songId.rawValue])
        #expect(try await app.fileBytes() == bytes)
        #expect(app.model.recentlyViewedSongs == recent)

        await app.join()
        await page.toggleOfflineSave()
        #expect(page.isSavedOffline == false)
        #expect(try await app.savedIds().isEmpty)
    }

    @Test("A list loaded during the service is the person's own, in memory, in the store and in Spotlight")
    @MainActor
    func listIsThePersons() async throws {
        let app = try app(RoomSite(), word: .publicDomain)
        await app.join()
        await app.model.loadCatalogue()
        try await Self.wait { await !app.spotlight.titles.isEmpty }
        #expect(app.model.loadedCatalogue.map(\.songId.rawValue) == ["MP-0031"])
        #expect(try await app.model.offlineStore.allSongSummaries().map(\.songId.rawValue) == ["MP-0031"])
        #expect(await app.spotlight.titles == ["Song MP-0031"])
    }

    @Test("The TV's recently shown gets nothing")
    @MainActor
    func tvRecordsNothing() async throws {
        let app = try app(RoomSite(), word: .publicDomain)
        let home = TVHomeViewModel(rootViewModel: app.model, store: app.projected)
        await app.join()
        await home.recordProjected(Self.songId)
        #expect(app.projected.load().isEmpty)
        await app.leave()
        await home.recordProjected(Self.songId)
        #expect(app.projected.load().count == 1)
    }

    @Test("A song that reached the TV from the room is not noted after the service ends")
    @MainActor
    func tvRoomSongIsNotRecordedLater() async throws {
        let site = RoomSite()
        let app = try app(site, word: .publicDomain)
        let home = TVHomeViewModel(rootViewModel: app.model, store: app.projected)
        let model = app.model
        let projection = ProjectionViewModel(notificationCenter: NotificationCenter(), fetchSongAnswer: {
            try await model.songDetailAnswer(id: $0)
        })
        await app.join()
        site.hold(Self.songId.rawValue)
        let select = Task { await projection.selectSong(songId: Self.songId) }
        try await Self.wait { site.isHolding }
        await app.leave()
        site.release()
        _ = await select.value
        #expect(projection.songIsFromRoom)
        await home.recordProjected(Self.songId, fromRoom: projection.songIsFromRoom)
        #expect(app.projected.load().isEmpty)

        _ = await projection.selectSong(songId: Self.oldSongId)
        #expect(!projection.songIsFromRoom)
        await home.recordProjected(Self.oldSongId, fromRoom: projection.songIsFromRoom)
        #expect(app.projected.load().count == 1)
    }

    @Test("After leaving, saving the song still on screen asks again without the key")
    @MainActor
    func saveAfterLeaving() async throws {
        for refused in [true, false] {
            let site = RoomSite()
            let app = try app(site, word: .publicDomain)
            await app.join()
            let page = app.song()
            await page.load()
            await app.leave()
            site.refusesPerson = refused
            await page.toggleOfflineSave()
            #expect(site.details.map(\.room) == [true, false])
            #expect(page.isSavedOffline == !refused)
            #expect(page.saveProblem == (refused ? "This song isn't available on your account." : nil))
            #expect(try await app.savedIds() == (refused ? [] : [Self.songId.rawValue]))
            if !refused {
                #expect(try await app.model.offlineStore.savedSongDetail(Self.songId)?.title == "Own copy")
            }
        }
    }

    @Test("Joining while a saved song's files download says the files were not saved")
    @MainActor
    func joiningSkipsFilesAndSaysSo() async throws {
        let app = try app(RoomSite(), word: .publicDomain)
        let client = app.client
        let joining: @Sendable (URL) async throws -> Data = { _ in
            await client.updateServicePresenceToken(Self.roomToken)
            return Data(repeating: 1, count: 100)
        }
        let page = SongDetailViewModel(songId: Self.songId, rootViewModel: app.model, mediaFetcher: joining)
        await page.load()
        await page.toggleOfflineSave()
        #expect(page.isSavedOffline)
        #expect(page.saveProblem?.contains("not its files") == true)
        #expect(try await app.fileBytes() == 0)

        await app.leave()
        let bulk = SongbookBulkSaveViewModel(rootViewModel: app.model, mediaFetcher: joining)
        bulk.start(songs: Self.summaries([Self.oldSongId]), includeMedia: true)
        try await Self.run(bulk)
        #expect(bulk.phase == .blocked)
        #expect(bulk.savedCount == 1)
        #expect(try await app.fileBytes() == 0)
    }

    @Test("The service ends while a song is loading: it is not recorded")
    @MainActor
    func serviceEndsDuringLoad() async throws {
        let site = RoomSite()
        let app = try app(site, word: .publicDomain)
        await app.join()
        site.hold(Self.songId.rawValue)
        let page = app.song()
        let load = Task { await page.load() }
        try await Self.wait { site.isHolding }
        await app.leave()
        site.release()
        await load.value
        #expect(app.model.recentlyViewedSongs.isEmpty)
    }

    @Test("A licensed person saves, records and shows as always while following")
    @MainActor
    func licensedSaves() async throws {
        let site = RoomSite()
        let app = try app(site, word: .licensed)
        await app.join()
        let page = app.song()
        await page.load()
        try await Self.wait { site.views == 1 }
        #expect(site.views == 1)
        #expect(app.model.recentlyViewedSongs.count == 1)
        await page.toggleOfflineSave()
        #expect(page.isSavedOffline)
        #expect(page.saveProblem == nil)
        #expect(try await app.fileBytes() > 0)

        let long = Date().addingTimeInterval(-(MediaCacheRevalidationPolicy.defaultStaleAfter + 3_600))
        try await app.model.offlineStore.markCachedMediaValidated(songId: Self.songId, mediaAssetId: 42, at: long)
        await app.song().load()
        let validated = await app.model.cachedMedia(forSong: Self.songId).first?.lastValidatedAt
        #expect(try #require(validated) > long.addingTimeInterval(60))

        let bulk = app.bulk()
        bulk.start(songs: Self.summaries([Self.oldSongId]), includeMedia: false)
        try await Self.run(bulk)
        #expect(bulk.phase == .finished)
        #expect(bulk.savedCount == 1)

        let home = TVHomeViewModel(rootViewModel: app.model, store: app.projected)
        await home.recordProjected(Self.songId)
        #expect(app.projected.load().count == 1)
    }
}
