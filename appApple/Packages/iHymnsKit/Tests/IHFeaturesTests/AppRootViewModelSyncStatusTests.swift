// AppRootViewModelSyncStatusTests.swift
// IHFeaturesTests
//
// ELI5: Checks the account sync behaves safely: nothing is sent while saving is paused, a change that has not reached
// the account is never replaced by the account's list, quick taps end in the person's last choice, and an answer that
// arrives after sign-out writes nothing.
//
// DETAILED: #2300 phase A6, rebuilt on the saved-items store and worker in step S6 (the ask-before-merging tests moved to
// step S7 and the owner-unknown ones went with that state). Same harness shape as `AppRootViewModelSignOutGuardTests`: a mock transport that records
// which actions were called, an in-memory offline store, and private `UserDefaults` for every notebook so tests never
// touch the device's real preferences. Never touches the Keychain (`MemoryStore`, rule #60).
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

private final class ActionLog: @unchecked Sendable {
    private let lock = NSLock()
    private var items: [String] = []
    func add(_ action: String) { lock.lock(); items.append(action); lock.unlock() }
    var all: [String] { lock.lock(); defer { lock.unlock() }; return items }
    func count(_ action: String) -> Int { all.filter { $0 == action }.count }
}

@Suite("AppRootViewModel sync status and ask before merging (A6)", .serialized)
struct AppRootViewModelSyncStatusTests {
    private actor MemoryStore: TokenStoring {
        private var value: String?
        func save(_ token: String) async throws { value = token }
        func load() async throws -> String? { value }
        func delete() async throws { value = nil }
    }

    private static func response(status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    private static func action(of request: URLRequest) -> String {
        (request.url?.query ?? "").split(separator: "&").first { $0.hasPrefix("action=") }.map { String($0.dropFirst("action=".count)) } ?? ""
    }

    private static func bodyData(of request: URLRequest) -> Data {
        if let body = request.httpBody { return body }
        guard let stream = request.httpBodyStream else { return Data() }
        stream.open()
        defer { stream.close() }
        var data = Data()
        var buffer = [UInt8](repeating: 0, count: 65536)
        while stream.hasBytesAvailable {
            let read = stream.read(&buffer, maxLength: buffer.count)
            if read <= 0 { break }
            data.append(contentsOf: buffer[0..<read])
        }
        return data
    }

    private static let pausedBody = Data(#"{"error":"Saving is paused.","reason":"account_writes_off_here"}"#.utf8)

    @MainActor
    private func makeViewModel(log: ActionLog, handler: @escaping @Sendable (String) -> (Int, Data)) async throws -> AppRootViewModel {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
        // swiftlint:disable:next force_unwrapping
        let defaults = UserDefaults(suiteName: "ih-sync-status-tests-\(UUID().uuidString)")!
        let viewModel = AppRootViewModel(
            sessionController: SessionController(tokenStore: MemoryStore(), apiClient: apiClient),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            profileSync: ProfileSyncCoordinator(schema: try ProfileSchema.bundled(), defaults: defaults)
        )
        MockURLProtocol.requestHandler = { request in
            let name = Self.action(of: request)
            // The first read of the account's lists after signing in is a send that carries nothing: logged apart.
            var logged = name
            if name == "user_setlists_sync", let object = try? JSONSerialization.jsonObject(with: Self.bodyData(of: request)) as? [String: Any],
               (object["setlists"] as? [Any])?.isEmpty == true, (object["deleted"] as? [Any])?.isEmpty != false {
                logged = "user_setlists_read"
            }
            log.add(logged)
            if name == "auth_me" { return (Self.response(status: 200), Data(#"{"user":{"id":7,"username":"j","display_name":"J","role":"user"}}"#.utf8)) }
            let (status, body) = handler(name)
            return (Self.response(status: status), body)
        }
        try await viewModel.sessionController.signIn(token: "t")
        await viewModel.refreshCurrentUser()
        return viewModel
    }

    private static let okEmpty: @Sendable (String) -> (Int, Data) = { name in
        switch name {
        case "user_setlists": return (200, Data(#"{"setlists":[]}"#.utf8))
        case "favorites": return (200, Data(#"{"favorites":[]}"#.utf8))
        case "profile_sync": return (200, Data(#"{"cursor":0}"#.utf8))
        default: return (200, Data(#"{"setlists":[],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
        }
    }


    // MARK: Paused

    @Test("While saving is paused nothing is sent; the change waits and the banner shows")
    func pausedSendsNothing() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.appStatus = AppStatus(accountWrites: false)

            _ = await viewModel.createSetlist(name: "Waits")

            #expect(log.count("user_setlists_sync") == 0)
            #expect(viewModel.setlists.count == 1)
            #expect(viewModel.syncLine().bannerText == SyncStatusRules.pausedBanner)
            #expect(viewModel.syncLine().waiting == 1)
        }
    }

    @Test("A refused write (409 plus the reason word) shows the banner at once and keeps the change")
    func refusalShowsBanner() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log) { name in
                name == "user_setlists_sync" ? (409, Self.pausedBody) : Self.okEmpty(name)
            }

            _ = await viewModel.createSetlist(name: "Refused")

            #expect(viewModel.writesPausedNow)
            #expect(viewModel.syncLine().bannerText != nil)
            #expect(viewModel.syncLine().waiting == 1)
            #expect(viewModel.syncMonitor.failure == nil)                       // a pause is not a fault
            // Further edits are kept without another call: sending is held.
            let before = log.count("user_setlists_sync")
            _ = await viewModel.createSetlist(name: "Held")
            #expect(log.count("user_setlists_sync") == before)
        }
    }

    @Test("Check Again: when the site says saving is back on, the banner goes and the waiting change is sent")
    func resume() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let box = Box(paused: true)
            let viewModel = try await makeViewModel(log: log) { name in
                if name == "app_status" { return (200, Data(#"{"accountWrites":\#(box.paused ? "false" : "true")}"#.utf8)) }
                return Self.okEmpty(name)
            }
            viewModel.appStatus = AppStatus(accountWrites: false)
            // Once sending is allowed the account keeps every list it is given and says so in its answer.
            let inner = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                guard Self.action(of: request) == "user_setlists_sync", !box.paused else { return try inner(request) }
                let object = try JSONSerialization.jsonObject(with: Self.bodyData(of: request)) as? [String: Any]
                let reply: [String: Any] = ["setlists": object?["setlists"] ?? [], "syncedAt": "2026-12-26 10:00:00"]
                _ = try inner(request)
                return (Self.response(status: 200), try JSONSerialization.data(withJSONObject: reply))
            }
            _ = await viewModel.createSetlist(name: "Waits")
            await viewModel.retrySync()
            #expect(viewModel.writesPausedNow)                                  // still paused: still nothing sent
            #expect(log.count("user_setlists_sync") == 0)

            box.paused = false
            await viewModel.retrySync()
            #expect(viewModel.writesPausedNow == false)
            #expect(log.count("user_setlists_sync") == 1)
            #expect(viewModel.syncLine().waiting == 0)
        }
    }

    @Test("A status read started before a refusal cannot clear it; an answer without the flag changes nothing")
    func staleStatusCannotClear() async {
        await MainActor.run {
            let monitor = SyncStatusMonitor()
            let seq = monitor.refusalSeq
            monitor.noteFailure(APIError.server(status: 409, message: "account_writes_off_here"))
            monitor.noteSavingAllowed(true, seqAtStart: seq)
            #expect(monitor.refused)
            monitor.noteSavingAllowed(nil, seqAtStart: monitor.refusalSeq)
            #expect(monitor.refused)
            monitor.noteSavingAllowed(true, seqAtStart: monitor.refusalSeq)
            #expect(monitor.refused == false)
        }
    }

    @Test("A change that has not reached the account is never replaced by the account's list")
    func unsentIsNotReplaced() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log) { name in
                switch name {
                case "user_setlists_sync": return (503, Data())
                case "user_setlists": return (200, Data(#"{"setlists":[]}"#.utf8))
                default: return Self.okEmpty(name)
                }
            }
            _ = await viewModel.createSetlist(name: "Only copy")
            await viewModel.refreshSetlistsFromServer()
            #expect(viewModel.setlists.map(\.name) == ["Only copy"])
            #expect(viewModel.syncMonitor.failure == .other)
            #expect(viewModel.syncLine().state == .problem)
        }
    }

    // MARK: Quick repeated taps

    @Test("A quick add then remove whose removal fails leaves the removal waiting, once")
    func quickAddThenFailedRemoveStaysWaiting() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                let n = Self.action(of: request)
                if n == "favorites_sync" { Thread.sleep(forTimeInterval: 0.4); return (Self.response(status: 200), Data(#"{"favorites":[]}"#.utf8)) }
                if n == "favorites_remove" { Thread.sleep(forTimeInterval: 0.3); return (Self.response(status: 500), Data(#"{"error":"x"}"#.utf8)) }
                return try online(request)
            }
            let song = try #require(SongID(rawValue: "MP-0001"))
            async let a: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 1)
            try await Task.sleep(for: .milliseconds(100))
            async let b: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 1)
            _ = await (a, b)
            let rows = try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7))
            #expect(rows.count == 1 && rows[0].isRemoved && rows[0].isMarked, "rows: \(rows.count) failure: \(String(describing: viewModel.syncMonitor.failure))")
            #expect(!viewModel.isFavorite(song))
        }
    }

    @Test("Heart on then off, with the first request stalled and failing, ends not favourited with the removal waiting")
    func heartOnThenOffStalledFirst() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "favorites_sync" {
                    Thread.sleep(forTimeInterval: 0.5)
                    return (Self.response(status: 500), Data(#"{"error":"x"}"#.utf8))
                }
                return try online(request)
            }
            let song = try #require(SongID(rawValue: "MP-0001"))
            async let first: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 1)
            try await Task.sleep(for: .milliseconds(100))
            async let second: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 1)
            _ = await (first, second)
            #expect(!viewModel.isFavorite(song))
            let rows = try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7))
            #expect(rows.map(\.isRemoved) == [true], "rows: \(rows.count)")
        }
    }

    @Test("Heart off then on, with the first request stalled and failing, ends favourited with the add waiting")
    func heartOffThenOnStalledFirst() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log) { name in
                name == "favorites" ? (200, Data(#"{"favorites":[{"id":"MP-0002","tags":[]}]}"#.utf8)) : Self.okEmpty(name)
            }
            await viewModel.syncAfterSignIn()   // the account's favourite is now on the device, confirmed
            let song = try #require(SongID(rawValue: "MP-0002"))
            #expect(viewModel.isFavorite(song))
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "favorites_remove" {
                    Thread.sleep(forTimeInterval: 0.5)
                    return (Self.response(status: 500), Data(#"{"error":"x"}"#.utf8))
                }
                return try online(request)
            }
            async let first: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 2)
            try await Task.sleep(for: .milliseconds(100))
            async let second: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 2)
            _ = await (first, second)
            #expect(viewModel.isFavorite(song))
            let rows = try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7))
            #expect(rows.map(\.isRemoved) == [false] && rows[0].isMarked, "rows: \(rows.count)")
        }
    }

    @Test("A heart tapped while a waiting change is being sent is never undone by that older change", arguments: [200, 500])
    func tapDuringSend(addStatus: Int) async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let vm = try await makeViewModel(log: log, handler: Self.okEmpty)
            await vm.refreshAccountState()
            let one = try #require(SongID(rawValue: "MP-0001"))
            let two = try #require(SongID(rawValue: "MP-0002"))
            for song in [one, two] {
                _ = try await vm.offlineStore.editFavorite(owner: .account(7), songId: song) { _ in .save(FavoriteSong(songId: song, title: "T", songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date())) }
            }
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "favorites_sync" {
                    Thread.sleep(forTimeInterval: 0.6)
                    return (Self.response(status: addStatus), Data(#"{"favorites":[{"id":"MP-0001","tags":[]},{"id":"MP-0002","tags":[]}]}"#.utf8))
                }
                return try online(request)
            }
            async let flush: Void = vm.flushPendingFavoriteOps()
            try await Task.sleep(for: .milliseconds(150))
            await vm.refreshAccountState()
            _ = try await vm.offlineStore.editFavorite(owner: .account(7), songId: two) { current in current == nil ? .unchanged : .remove }
            await flush
            let rows = try await vm.offlineStore.savedFavoriteRows(owner: .account(7))
            let second = try #require(rows.first { $0.favorite.songId == two })
            #expect(second.isRemoved && second.isMarked, "the newer removal must stay waiting")
        }
    }

    @Test("A set list made while a refresh is waiting for its reply is kept")
    func setlistMadeDuringRefresh() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let vm = try await makeViewModel(log: log, handler: Self.okEmpty)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                let a = Self.action(of: request)
                if a == "user_setlists" { Thread.sleep(forTimeInterval: 0.6); return try online(request) }
                if a == "user_setlists_sync" { return (Self.response(status: 500), Data(#"{"error":"x"}"#.utf8)) }
                return try online(request)
            }
            async let refresh: Void = vm.refreshSetlistsFromServer()
            try await Task.sleep(for: .milliseconds(200))
            _ = await vm.createSetlist(name: "Mine")
            await refresh
            #expect(vm.setlists.map(\.name) == ["Mine"])
            let sentBody = ActionLog()
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists_sync" { sentBody.add(String(decoding: Self.bodyData(of: request), as: UTF8.self)) }
                return try online(request)
            }
            await vm.flushPendingSetlistOps()
            #expect(sentBody.all.contains { $0.contains("Mine") })
        }
    }

    // MARK: Replies that arrive after sign-out

    @Test("Signing out while the account's lists are being pulled leaves none of the account's items")
    func signOutDuringPullLeavesNothing() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                let n = Self.action(of: request)
                if n == "favorites" { return (Self.response(status: 200), Data(#"{"favorites":[{"id":"MP-0009","tags":[]}]}"#.utf8)) }
                if n == "user_setlists" { Thread.sleep(forTimeInterval: 1.0) }
                return try online(request)
            }
            async let sync: Void = viewModel.syncAfterSignIn(interactive: true)
            try await Task.sleep(for: .milliseconds(500))
            try await viewModel.signOut()
            await sync
            #expect(try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7)).isEmpty)
            #expect(viewModel.favorites.isEmpty)
        }
    }

    @Test("Signing out while a favourite request is in flight leaves nothing waiting, and the next sign-in sends nothing of it")
    func signOutDuringFavouriteSend() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog(), inFlight = LockedCounter()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "favorites_sync" {
                    inFlight.increment(); Thread.sleep(forTimeInterval: 0.6)
                    return (Self.response(status: 500), Data(#"{"error":"x"}"#.utf8))
                }
                return try online(request)
            }
            let song = try #require(SongID(rawValue: "MP-0003"))
            async let toggle: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 3)
            for _ in 0..<500 where inFlight.current == 0 { try await Task.sleep(for: .milliseconds(10)) }   // until it is on its way
            try await viewModel.signOut(discardUnsent: true)
            await toggle
            #expect(try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7)).isEmpty)

            let sendsBefore = log.count("favorites_sync") + log.count("favorites_remove")
            MockURLProtocol.requestHandler = online
            try await viewModel.sessionController.signIn(token: "t2")
            await viewModel.refreshCurrentUser()
            await viewModel.syncAfterSignIn()
            await viewModel.flushPendingFavoriteOps()
            #expect(log.count("favorites_sync") + log.count("favorites_remove") == sendsBefore)
        }
    }

    @Test("A favourites reply that arrives after sign-out is not written")
    func lateFavouritesReplyNotWritten() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "favorites" {
                    Thread.sleep(forTimeInterval: 0.8)
                    return (Self.response(status: 200), Data(#"{"favorites":[{"id":"MP-0009","tags":[]}]}"#.utf8))
                }
                return try online(request)
            }
            async let refresh: Void = viewModel.refreshFavoritesFromServer()
            try await Task.sleep(for: .milliseconds(200))
            try await viewModel.signOut(discardUnsent: true)
            await refresh
            #expect(try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7)).isEmpty)
            #expect(viewModel.favorites.isEmpty)
        }
    }

    @Test("A set-lists reply that arrives after sign-out is not written")
    func lateSetlistsReplyNotWritten() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog(), inFlight = LockedCounter()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists" {
                    inFlight.increment(); Thread.sleep(forTimeInterval: 0.8)
                    return (Self.response(status: 200), Data(#"{"setlists":[{"id":"acct-1","name":"Account","songs":[]}],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
                }
                return try online(request)
            }
            async let refresh: Void = viewModel.refreshSetlistsFromServer()
            for _ in 0..<500 where inFlight.current == 0 { try await Task.sleep(for: .milliseconds(10)) }   // until it is on its way
            try await viewModel.signOut(discardUnsent: true)
            await refresh
            #expect(try await viewModel.offlineStore.savedSetlistRows(owner: .account(7)).isEmpty)
            #expect(viewModel.setlists.isEmpty)
        }
    }

    @Test("A set-list send whose reply arrives after sign-out writes and clears nothing")
    func lateSetlistSendReply() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog(), inFlight = LockedCounter()
            let vm = try await makeViewModel(log: log, handler: Self.okEmpty)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists_sync" {
                    inFlight.increment(); Thread.sleep(forTimeInterval: 0.8)
                    return (Self.response(status: 200), Data(#"{"setlists":[{"id":"acct-1","name":"Private","songs":[]}],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
                }
                return try online(request)
            }
            async let made = vm.createSetlist(name: "New")
            for _ in 0..<500 where inFlight.current == 0 { try await Task.sleep(for: .milliseconds(10)) }   // until it is on its way
            try await vm.signOut(discardUnsent: true)   // sign-out always asks about unsent changes (D-061); this test is about the late reply
            #expect(vm.setlists.isEmpty)
            _ = await made
            #expect(vm.setlists.isEmpty)
            #expect(try await vm.offlineStore.savedSetlistRows(owner: .account(7)).isEmpty)
            #expect(try await vm.offlineStore.savedSetlistRows(owner: .device).isEmpty)
        }
    }

    @Test("Waiting favourites are not sent under the next person's sign-in")
    func nothingSentUnderTheNextSignIn() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog(); let seen = ActionLog()
            let vm = try await makeViewModel(log: log, handler: Self.okEmpty)
            await vm.refreshAccountState()
            let song = try #require(SongID(rawValue: "MP-0001"))
            _ = try await vm.offlineStore.editFavorite(owner: .account(7), songId: song) { _ in .save(FavoriteSong(songId: song, title: "T", songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date())) }
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                let name = Self.action(of: request)
                if name.hasPrefix("favorites") || name.hasPrefix("user_setlists") { seen.add((request.value(forHTTPHeaderField: "Authorization") ?? "-") + " " + name) }
                if name == "favorites_sync" { Thread.sleep(forTimeInterval: 1); return (Self.response(status: 200), Data(#"{"favorites":[]}"#.utf8)) }
                return try online(request)
            }
            async let flush: Void = vm.flushPendingFavoriteOps()
            try await Task.sleep(for: .milliseconds(200))
            try await vm.signOut(discardUnsent: true)
            try await vm.sessionController.signIn(token: "SECOND")
            await flush
            #expect(!seen.all.contains { $0.contains("SECOND") })
        }
    }
}

private final class Box: @unchecked Sendable {
    private let lock = NSLock()
    private var flag: Bool
    init(paused: Bool) { flag = paused }
    var paused: Bool {
        get { lock.lock(); defer { lock.unlock() }; return flag }
        set { lock.lock(); flag = newValue; lock.unlock() }
    }
}
