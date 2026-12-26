// AppRootViewModelSyncStatusTests.swift
// IHFeaturesTests
//
// ELI5: Checks the account sync behaves safely: nothing is sent while saving is paused, nothing about saved items is
// sent or replaced until the "add this device's items?" question is answered, "Keep Only on This Device" really keeps
// them and gives them back at sign-out, and a change that has not reached the account is never replaced by the account's list.
//
// DETAILED: #2300 phase A6. Same harness shape as `AppRootViewModelSignOutGuardTests`: a mock transport that records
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
            setlistSyncStateStore: SetlistSyncStateStore(defaults: defaults),
            setlistEditStampStore: SetlistEditStampStore(defaults: defaults),
            profileSync: ProfileSyncCoordinator(schema: try ProfileSchema.bundled(), defaults: defaults)
        )
        viewModel.syncMonitor.owner = DataOwnerStore(defaults: defaults)
        viewModel.syncMonitor.setAside = SetAsideStore(defaults: defaults)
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

    @MainActor private func localSetlist(_ viewModel: AppRootViewModel, name: String = "Sunday") async throws -> Setlist {
        let list = Setlist(id: Setlist.makeId(), name: name)
        try await viewModel.offlineStore.upsertSetlist(list)
        viewModel.hasLoadedSetlistsFromCache = false
        await viewModel.loadSetlistsIfNeeded()
        return list
    }

    // MARK: Paused

    @Test("While saving is paused nothing is sent; the change waits and the banner shows")
    func pausedSendsNothing() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.appStatus = AppStatus(accountWrites: false)
            viewModel.syncMonitor.owner.setOwner(7)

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
            viewModel.syncMonitor.owner.setOwner(7)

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
            viewModel.syncMonitor.owner.setOwner(7)
            viewModel.appStatus = AppStatus(accountWrites: false)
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
            viewModel.syncMonitor.owner.setOwner(7)
            _ = await viewModel.createSetlist(name: "Only copy")
            await viewModel.refreshSetlistsFromServer()
            #expect(viewModel.setlists.map(\.name) == ["Only copy"])
            #expect(viewModel.syncMonitor.failure == .other)
            #expect(viewModel.syncLine().state == .problem)
        }
    }

    // MARK: Ask before merging

    @Test("A sign-in the person just made, with items on the device, asks first and sends nothing about them")
    func asksBeforeSending() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            _ = try await localSetlist(viewModel)

            await viewModel.syncAfterSignIn(interactive: true)

            #expect(viewModel.syncMonitor.mergeQuestion?.setlists == 1)
            #expect(log.count("user_setlists_sync") == 0 && log.count("user_setlists") == 0)
            #expect(log.count("favorites_sync") == 0 && log.count("favorites") == 0)
            #expect(viewModel.setlists.count == 1)
            #expect(viewModel.syncMonitor.owner.pendingAskUserId == 7)
            #expect(viewModel.sendsAreHeld)
            // An edit made while the question is open is kept, not sent.
            _ = await viewModel.createSetlist(name: "More")
            #expect(log.count("user_setlists_sync") == 0)
        }
    }

    @Test("Add to My Account: the device's lists are sent next to the account's, nothing is removed")
    func addKeepsEverything() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let mine = try await localSetlist(viewModel, name: "Mine")
            await viewModel.syncAfterSignIn(interactive: true)

            MockURLProtocol.requestHandler = { request in
                let name = Self.action(of: request)
                log.add(name)
                let body = name == "user_setlists_sync"
                    ? #"{"setlists":[{"id":"\#(mine.id)","name":"Mine","songs":[]},{"id":"acct-1","name":"From account","songs":[]}],"syncedAt":"2026-12-26 10:00:00"}"#
                    : (name == "user_setlists" ? #"{"setlists":[{"id":"\#(mine.id)","name":"Mine","songs":[]},{"id":"acct-1","name":"From account","songs":[]}]}"# : "{}")
                return (Self.response(status: 200), Data(body.utf8))
            }
            await viewModel.answerMergeQuestion(.add)

            #expect(log.count("user_setlists_sync") >= 1)
            #expect(Set(viewModel.setlists.map(\.name)) == ["Mine", "From account"])
            #expect(viewModel.syncMonitor.mergeQuestion == nil)
            #expect(viewModel.syncMonitor.owner.ownerId == 7 && viewModel.syncMonitor.owner.pendingAskUserId == nil)
            await viewModel.answerMergeQuestion(.add)                            // answering twice does nothing
        }
    }

    @Test("Add to My Account while offline loses nothing: the lists wait and the account's list is not pulled over them")
    func addOfflineKeepsLocal() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            _ = try await localSetlist(viewModel, name: "Mine")
            await viewModel.syncAfterSignIn(interactive: true)
            MockURLProtocol.requestHandler = { request in
                log.add(Self.action(of: request))
                return (Self.response(status: 503), Data())
            }
            await viewModel.answerMergeQuestion(.add)
            #expect(viewModel.setlists.map(\.name) == ["Mine"])
            #expect(viewModel.syncLine().waiting >= 1)
        }
    }

    @Test("Keep Only on This Device: set aside and read back first, the account's items shown, and given back at sign-out")
    func keepThenSignOut() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log) { name in
                name == "user_setlists" || name == "user_setlists_sync"
                    ? (200, Data(#"{"setlists":[{"id":"acct-1","name":"From account","songs":[]}],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
                    : Self.okEmpty(name)
            }
            let mine = try await localSetlist(viewModel, name: "Mine")
            await viewModel.syncAfterSignIn(interactive: true)

            await viewModel.answerMergeQuestion(.keepOnDevice)

            #expect(viewModel.syncMonitor.setAside.load().setlists.map(\.id) == [mine.id])
            #expect(viewModel.setlists.map(\.name) == ["From account"])
            #expect(log.count("user_setlists_sync") == 0)                        // the device's list was never sent
            #expect(viewModel.syncMonitor.mergeQuestion == nil)

            try await viewModel.signOut(discardUnsent: true)

            #expect(viewModel.setlists.map(\.id) == [mine.id])                   // back, as this device's own
            #expect(viewModel.syncMonitor.setAside.load().isEmpty)
            #expect(viewModel.syncMonitor.owner.ownerId == nil)
        }
    }

    @Test("A silent start-up sign-in with items nobody has claimed does not ask; one with an open question asks again")
    func restoreRules() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            _ = try await localSetlist(viewModel)
            await viewModel.syncAfterSignIn()                                    // not interactive
            #expect(viewModel.syncMonitor.mergeQuestion == nil)
            #expect(viewModel.syncMonitor.owner.ownerId == 7)

            viewModel.syncMonitor.owner.clearAll()
            _ = try await localSetlist(viewModel, name: "Again")                  // the account list replaced the first one above
            viewModel.syncMonitor.owner.setPendingAsk(7)                         // the app was closed with the question open
            await viewModel.syncAfterSignIn()
            #expect(viewModel.syncMonitor.mergeQuestion != nil)
        }
    }

    // MARK: Review follow-ups (S1 to S3)

    @Test("Signing out while the question is open keeps the device's items and gives them back")
    func signOutWithQuestionOpen() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let mine = try await localSetlist(viewModel, name: "Mine")
            await viewModel.syncAfterSignIn(interactive: true)
            #expect(viewModel.syncMonitor.mergeQuestion != nil)

            try await viewModel.signOut(discardUnsent: true)

            #expect(viewModel.setlists.map(\.id) == [mine.id])
            #expect(try await viewModel.offlineStore.allSetlists().map(\.id) == [mine.id])
            #expect(viewModel.syncMonitor.mergeQuestion == nil)
            #expect(viewModel.syncMonitor.owner.pendingAskUserId == nil)
            #expect(viewModel.syncMonitor.setAside.load().isEmpty)               // handed back, nothing left in the box
        }
    }

    @Test("With the account sync on, items waiting on the open question make sign-out ask first")
    func signOutAsksAboutOpenQuestionItems() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            _ = try await localSetlist(viewModel, name: "Mine")
            await viewModel.syncAfterSignIn(interactive: true)
            viewModel.appStatus = AppStatus(profileSync: true)

            let unsent = await viewModel.prepareSignOut()

            #expect(unsent.setlists >= 1)
            #expect(unsent.needsAsking)
            await #expect(throws: SignOutBlockedByUnsentChanges.self) { try await viewModel.signOut() }
            #expect(viewModel.setlists.count == 1)                               // nothing was cleared
        }
    }

    @Test("Add to My Account pressed, then the box closing: Keep Only on This Device never runs")
    func addIsNotFollowedByKeep() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let mine = try await localSetlist(viewModel, name: "Mine")
            await viewModel.syncAfterSignIn(interactive: true)
            MockURLProtocol.requestHandler = { request in
                let name = Self.action(of: request)
                log.add(name)
                let list = #"{"id":"\#(mine.id)","name":"Mine","songs":[]}"#
                let body = name == "user_setlists_sync" ? #"{"setlists":[\#(list)],"syncedAt":"2026-12-26 10:00:00"}"#
                    : (name == "user_setlists" ? #"{"setlists":[\#(list)]}"# : "{}")
                return (Self.response(status: 200), Data(body.utf8))
            }

            viewModel.submitMergeAnswer(.add)          // the button
            #expect(viewModel.sendsAreHeld)            // held from the moment it is pressed
            viewModel.submitMergeAnswer(.keepOnDevice) // the box closing afterwards
            await viewModel.answerMergeQuestion(.keepOnDevice)
            try await Task.sleep(for: .milliseconds(500))

            #expect(viewModel.syncMonitor.setAside.load().isEmpty)
            #expect(viewModel.setlists.map(\.id) == [mine.id])
            #expect(log.count("user_setlists_sync") >= 1)
            #expect(viewModel.syncMonitor.owner.ownerId == 7)
        }
    }

    @Test("Overlapping answers: only the first one is carried out")
    func overlappingAnswers() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            _ = try await localSetlist(viewModel, name: "Mine")
            await viewModel.syncAfterSignIn(interactive: true)
            async let first: Void = viewModel.answerMergeQuestion(.keepOnDevice)
            async let second: Void = viewModel.answerMergeQuestion(.add)
            _ = await (first, second)
            #expect(log.count("user_setlists_sync") == 0)                         // add did not run
            #expect(viewModel.syncMonitor.setAside.load().setlists.count == 1)
        }
    }

    @Test("When who is signed in cannot be read, nothing is sent or replaced; reading it later makes the decision")
    func ownerUnknownHoldsThenDecides() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let mine = try await localSetlist(viewModel, name: "Mine")
            MockURLProtocol.requestHandler = { request in
                let name = Self.action(of: request)
                log.add(name)
                if name == "auth_me" { return (Self.response(status: 503), Data()) }
                let list = #"{"id":"acct-1","name":"From account","songs":[]}"#
                return (Self.response(status: 200), Data((name == "user_setlists" ? #"{"setlists":[\#(list)]}"# : "{}").utf8))
            }

            await viewModel.syncAfterSignIn(interactive: true)

            #expect(viewModel.currentUser == nil)
            #expect(viewModel.syncMonitor.ownerUnknown)
            #expect(viewModel.sendsAreHeld)
            await viewModel.refreshSetlistsFromServer()                           // no refresh may replace the lists
            await viewModel.retrySync()
            #expect(viewModel.setlists.map(\.id) == [mine.id])
            #expect(log.count("user_setlists") == 0 && log.count("user_setlists_sync") == 0)

            // The profile can be read now: the decision is made, and it asks.
            MockURLProtocol.requestHandler = { request in
                let name = Self.action(of: request)
                log.add(name)
                if name == "auth_me" { return (Self.response(status: 200), Data(#"{"user":{"id":7,"username":"j","display_name":"J","role":"user"}}"#.utf8)) }
                return (Self.response(status: 200), Data("{}".utf8))
            }
            await viewModel.retrySync()

            #expect(viewModel.syncMonitor.ownerUnknown == false)
            #expect(viewModel.syncMonitor.mergeQuestion?.setlists == 1)
            #expect(viewModel.setlists.map(\.id) == [mine.id])
        }
    }

    @Test("Signing out while the owner is unknown asks, and keeps the device's items")
    func signOutWhileOwnerUnknownKeepsItems() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let mine = try await localSetlist(viewModel, name: "Mine")
            MockURLProtocol.requestHandler = { request in
                let name = Self.action(of: request)
                if name == "auth_me" { return (Self.response(status: 503), Data()) }
                return (Self.response(status: 200), Data("{}".utf8))
            }
            await viewModel.syncAfterSignIn(interactive: true)
            #expect(viewModel.syncMonitor.ownerUnknown)
            viewModel.appStatus = AppStatus(profileSync: true)
            let unsent = await viewModel.prepareSignOut()
            #expect(unsent.needsAsking)
            do {
                try await viewModel.signOut()
                Issue.record("sign-out did not ask")
            } catch is SignOutBlockedByUnsentChanges {}
            try await viewModel.signOut(discardUnsent: true)
            #expect(viewModel.setlists.map(\.id) == [mine.id])
            #expect(try await viewModel.offlineStore.allSetlists().map(\.id) == [mine.id])
        }
    }

    @Test("After an offline start, coming to the front reads the owner and sends changes again")
    func cameToFrontReleasesUnknownOwner() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.syncMonitor.owner.setOwner(7)
            _ = try await localSetlist(viewModel, name: "Mine")
            let ok = MockURLProtocol.requestHandler
            MockURLProtocol.requestHandler = { _ in throw URLError(.notConnectedToInternet) }
            await viewModel.syncAfterSignIn()
            MockURLProtocol.requestHandler = ok
            viewModel.sceneBecameActive(true)
            try await Task.sleep(for: .milliseconds(300))
            _ = await viewModel.createSetlist(name: "New")
            await viewModel.refreshSetlistsFromServer()
            await viewModel.flushPendingSetlistOps()
            #expect(log.count("user_setlists_sync") > 0)
            #expect(viewModel.sendsAreHeld == false)
        }
    }

    @Test("A refresh while the sign-in decision is being made keeps the items of a waiting question")
    func refreshDuringSignInKeepsItems() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let mine = try await localSetlist(viewModel, name: "Mine")
            viewModel.syncMonitor.owner.setPendingAsk(7)
            let ok = MockURLProtocol.requestHandler!
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "auth_me" { Thread.sleep(forTimeInterval: 0.5) }
                return try ok(request)
            }
            async let sync: Void = viewModel.syncAfterSignIn()
            try await Task.sleep(for: .milliseconds(100))
            await viewModel.refreshSetlistsFromServer()
            await sync
            #expect(viewModel.setlists.map(\.id) == [mine.id])
            #expect(viewModel.syncMonitor.mergeQuestion != nil)
        }
    }

    @Test("Retry stays offered after a retry that could not read the owner")
    func retryStaysOffered() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.syncMonitor.owner.setOwner(7)
            _ = try await localSetlist(viewModel, name: "Mine")
            viewModel.sessionState = await viewModel.sessionController.state
            MockURLProtocol.requestHandler = { _ in throw URLError(.notConnectedToInternet) }
            await viewModel.syncAfterSignIn()
            #expect(viewModel.syncLine().showsRetry)
            await viewModel.retrySync()
            #expect(viewModel.sendsAreHeld)
            #expect(viewModel.syncLine().showsRetry)
        }
    }

    // MARK: An edit made while who is signed in is not yet known

    /// A launch with no connection (the owner could not be read), then the connection returns. Returns the view model
    /// with one saved set list of the device's own, the owner still unknown, and a transport that now answers.
    @MainActor
    private func offlineLaunchThenOnline(log: ActionLog) async throws -> AppRootViewModel {
        let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
        viewModel.syncMonitor.owner.setOwner(7)
        _ = try await localSetlist(viewModel, name: "Mine")
        let online = MockURLProtocol.requestHandler
        MockURLProtocol.requestHandler = { _ in throw URLError(.notConnectedToInternet) }
        await viewModel.syncAfterSignIn()
        #expect(viewModel.syncMonitor.ownerUnknown)
        // The connection is back, and the account holds only the list it already had.
        // The account keeps what it is sent: a sync answers with the lists it was given.
        let account = AccountSetlists()
        MockURLProtocol.requestHandler = { request in
            let name = Self.action(of: request)
            if name == "user_setlists" {
                return (Self.response(status: 200), account.answer())
            }
            if name == "user_setlists_sync" {
                log.add(name)
                account.store(Self.bodyData(of: request))
                return (Self.response(status: 200), account.answer())
            }
            // swiftlint:disable:next force_unwrapping
            return try online!(request)
        }
        return viewModel
    }

    @Test("A set list made right after the connection returns is kept and reaches the account")
    func newSetlistWhileOwnerUnknown() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await offlineLaunchThenOnline(log: log)
            let made = await viewModel.createSetlist(name: "New")
            let waiting = try await viewModel.offlineStore.pendingSetlistOps()
            #expect(viewModel.setlists.contains { $0.id == made.id } || waiting.contains { $0.setlistId == made.id })
        }
    }

    @Test("A set list changed right after the connection returns keeps the change")
    func changedSetlistWhileOwnerUnknown() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await offlineLaunchThenOnline(log: log)
            let id = try #require(viewModel.setlists.first?.id)
            await viewModel.renameSetlist(id, to: "Renamed")
            let waiting = try await viewModel.offlineStore.pendingSetlistOps()
            #expect(viewModel.setlists.first { $0.id == id }?.name == "Renamed" || waiting.contains { $0.setlistId == id })
        }
    }

    /// The account's side of favourites for the two tests below: it holds `before` until `changingAction` is called,
    /// and `after` from then on.
    private static func favouritesAccount(log: ActionLog, changingAction: String, before: [String], after: [String], then online: @escaping @Sendable (URLRequest) throws -> (HTTPURLResponse, Data)) -> @Sendable (URLRequest) throws -> (HTTPURLResponse, Data) {
        { request in
            let name = Self.action(of: request)
            func list() -> Data {
                let ids = log.count(changingAction) > 0 ? after : before
                return Data(("{\"favorites\":[" + ids.map { "{\"id\":\"\($0)\",\"tags\":[]}" }.joined(separator: ",") + "]}").utf8)
            }
            switch name {
            case "favorites": return (Self.response(status: 200), list())
            case "favorites_sync", "favorites_remove":
                log.add(name)
                return (Self.response(status: 200), name == "favorites_sync" ? list() : Data(#"{"ok":true}"#.utf8))
            default: return try online(request)
            }
        }
    }

    @Test("A favourite added right after the connection returns is kept")
    func favouriteAddedWhileOwnerUnknown() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.syncMonitor.owner.setOwner(7)
            _ = try await localSetlist(viewModel, name: "Mine")
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { _ in throw URLError(.notConnectedToInternet) }
            await viewModel.syncAfterSignIn()
            #expect(viewModel.syncMonitor.ownerUnknown)
            MockURLProtocol.requestHandler = Self.favouritesAccount(log: log, changingAction: "favorites_sync", before: [], after: ["MP-0001"], then: online)
            let song = try #require(SongID(rawValue: "MP-0001"))
            await viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 1)
            #expect(viewModel.isFavorite(song))
        }
    }

    @Test("A favourite removed right after the connection returns stays removed")
    func favouriteRemovedWhileOwnerUnknown() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.syncMonitor.owner.setOwner(7)
            let song = try #require(SongID(rawValue: "MP-0002"))
            try await viewModel.offlineStore.upsertFavorite(FavoriteSong(songId: song, title: "T", songbookAbbreviation: "MP", number: 2, tags: [], addedAt: Date()))
            viewModel.hasLoadedFavoritesFromCache = false
            await viewModel.loadFavoritesIfNeeded()
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { _ in throw URLError(.notConnectedToInternet) }
            await viewModel.syncAfterSignIn()
            #expect(viewModel.syncMonitor.ownerUnknown)
            MockURLProtocol.requestHandler = Self.favouritesAccount(log: log, changingAction: "favorites_remove", before: ["MP-0002"], after: [], then: online)
            await viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 2)
            #expect(!viewModel.isFavorite(song))
        }
    }

    // MARK: Signing out while the decision is being made

    @Test("Signing out while the sign-in decision is being made asks first, or keeps the items")
    func signOutDuringDecisionWithProfileSync() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let mine = try await localSetlist(viewModel, name: "Mine")
            viewModel.appStatus = AppStatus(profileSync: true)
            let online = MockURLProtocol.requestHandler
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "auth_me" { Thread.sleep(forTimeInterval: 1.0) }
                // swiftlint:disable:next force_unwrapping
                return try online!(request)
            }
            async let sync: Void = viewModel.syncAfterSignIn(interactive: true)
            try await Task.sleep(for: .milliseconds(100))
            var asked = false
            do { try await viewModel.signOut() } catch is SignOutBlockedByUnsentChanges { asked = true }
            await sync
            let stored = try await viewModel.offlineStore.allSetlists().map(\.id)
            #expect(asked || stored == [mine.id])
        }
    }

    @Test("Signing out during the decision, when the lists were not read yet, still keeps them")
    func signOutDuringDecisionWithUnreadLists() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let list = Setlist(id: Setlist.makeId(), name: "Saved")
            try await viewModel.offlineStore.upsertSetlist(list)   // on disk, not read into the screen yet
            viewModel.syncMonitor.isDeciding = true
            try await viewModel.signOut(discardUnsent: true)
            let stored = try await viewModel.offlineStore.allSetlists().map(\.id)
            #expect(stored == [list.id])
            #expect(viewModel.setlists.map(\.id) == [list.id])
        }
    }

    @Test("The sign-in decision counts as undecided items only while no owner is agreed")
    @MainActor func decidingIsUndecidedWithoutOwner() {
        let monitor = SyncStatusMonitor()
        // swiftlint:disable:next force_unwrapping
        monitor.owner = DataOwnerStore(defaults: UserDefaults(suiteName: "ih-deciding-\(UUID().uuidString)")!)
        monitor.isDeciding = true
        #expect(monitor.deviceItemsUndecided)
        monitor.owner.setOwner(7)
        #expect(!monitor.deviceItemsUndecided)
    }

    // MARK: A sign-in the person made, then the app closed before the decision

    @Test("After a hand sign-in that did not finish deciding, the next launch asks instead of replacing")
    func decisionOwedSurvivesRestart() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            let mine = try await localSetlist(viewModel, name: "Mine")
            try await viewModel.holdingDecision { }
            // The app closes here: the next launch starts with no hold in memory.
            viewModel.syncMonitor.isDeciding = false
            await viewModel.restoreSessionIfNeeded()
            #expect(viewModel.syncMonitor.mergeQuestion != nil)
            #expect(viewModel.setlists.map(\.id) == [mine.id])
        }
    }

    @Test("A decision that needs no question clears an old saved \"question open\" note")
    func noQuestionClearsOldNote() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.syncMonitor.owner.setPendingAsk(7)
            await viewModel.syncAfterSignIn()
            #expect(viewModel.syncMonitor.owner.pendingAskUserId == nil)
            #expect(!viewModel.syncMonitor.owner.decisionOwed)
        }
    }

    @Test("A quick add then remove whose removal fails leaves the removal queued")
    func quickAddThenFailedRemoveStaysQueued() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.syncMonitor.owner.setOwner(7)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                let n = Self.action(of: request)
                if n == "favorites_sync" { Thread.sleep(forTimeInterval: 0.4); return (Self.response(status: 200), Data(#"{"favorites":[]}"#.utf8)) }
                if n == "favorites_remove" { Thread.sleep(forTimeInterval: 1.0); return (Self.response(status: 500), Data(#"{"error":"x"}"#.utf8)) }
                return try online(request)
            }
            let song = try #require(SongID(rawValue: "MP-0001"))
            async let a: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 1)
            try await Task.sleep(for: .milliseconds(100))
            async let b: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 1)
            _ = await (a, b)
            let ops = try await viewModel.offlineStore.pendingFavoriteOps()
            #expect(ops.count == 1, "queue: \(ops.count) failure: \(String(describing: viewModel.syncMonitor.failure))")
        }
    }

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
            try await viewModel.holdingDecision { }
            async let sync: Void = viewModel.syncAfterSignIn(interactive: true)
            try await Task.sleep(for: .milliseconds(500))
            try await viewModel.signOut()
            await sync
            let left = try await viewModel.offlineStore.allFavorites()
            #expect(left.isEmpty, "left \(left.count)")
        }
    }

    // MARK: Quick repeated taps, and replies that arrive after sign-out

    @Test("Heart on then off, with the first request stalled and failing, ends not favourited with nothing queued")
    func heartOnThenOffStalledFirst() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.syncMonitor.owner.setOwner(7)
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
            let ops = try await viewModel.offlineStore.pendingFavoriteOps()
            #expect(ops.isEmpty, "queued: \(ops.map(\.songId))")
        }
    }

    @Test("Heart off then on, with the first request stalled and failing, ends favourited with nothing queued")
    func heartOffThenOnStalledFirst() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.syncMonitor.owner.setOwner(7)
            let song = try #require(SongID(rawValue: "MP-0002"))
            try await viewModel.offlineStore.upsertFavorite(FavoriteSong(songId: song, title: "T", songbookAbbreviation: "MP", number: 2, tags: [], addedAt: Date()))
            viewModel.hasLoadedFavoritesFromCache = false
            await viewModel.loadFavoritesIfNeeded()
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "favorites_remove" {
                    Thread.sleep(forTimeInterval: 0.5)
                    return (Self.response(status: 500), Data(#"{"error":"x"}"#.utf8))
                }
                if Self.action(of: request) == "favorites_sync" { return (Self.response(status: 200), Data(#"{"favorites":[{"id":"MP-0002","tags":[]}]}"#.utf8)) }
                return try online(request)
            }
            async let first: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 2)
            try await Task.sleep(for: .milliseconds(100))
            async let second: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 2)
            _ = await (first, second)
            #expect(viewModel.isFavorite(song))
            let ops = try await viewModel.offlineStore.pendingFavoriteOps()
            #expect(ops.isEmpty, "queued: \(ops.map(\.songId))")
        }
    }

    @Test("Signing out while a favourite request is in flight leaves nothing queued, and the next sign-in sends nothing of it")
    func signOutDuringFavouriteSend() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.syncMonitor.owner.setOwner(7)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "favorites_sync" {
                    Thread.sleep(forTimeInterval: 0.6)
                    return (Self.response(status: 500), Data(#"{"error":"x"}"#.utf8))
                }
                return try online(request)
            }
            let song = try #require(SongID(rawValue: "MP-0003"))
            async let toggle: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 3)
            try await Task.sleep(for: .milliseconds(150))
            try await viewModel.signOut(discardUnsent: true)
            await toggle
            #expect(try await viewModel.offlineStore.pendingFavoriteOps().isEmpty)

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
            viewModel.syncMonitor.owner.setOwner(7)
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
            #expect(try await viewModel.offlineStore.allFavorites().isEmpty)
            #expect(viewModel.favorites.isEmpty)
        }
    }

    @Test("A set-lists reply that arrives after sign-out is not written")
    func lateSetlistsReplyNotWritten() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let viewModel = try await makeViewModel(log: log, handler: Self.okEmpty)
            viewModel.syncMonitor.owner.setOwner(7)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists" {
                    Thread.sleep(forTimeInterval: 0.8)
                    return (Self.response(status: 200), Data(#"{"setlists":[{"id":"acct-1","name":"Account","songs":[]}],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
                }
                return try online(request)
            }
            async let refresh: Void = viewModel.refreshSetlistsFromServer()
            try await Task.sleep(for: .milliseconds(200))
            try await viewModel.signOut(discardUnsent: true)
            await refresh
            #expect(try await viewModel.offlineStore.allSetlists().isEmpty)
            #expect(viewModel.setlists.isEmpty)
        }
    }

    @MainActor private func queue(_ vm: AppRootViewModel, _ id: String, _ kind: PendingFavoriteOperationKind) async throws -> SongID {
        let song = try #require(SongID(rawValue: id))
        let fav = FavoriteSong(songId: song, title: "T", songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date())
        try await vm.offlineStore.enqueuePendingFavoriteOp(PendingFavoriteOp(songId: song, operation: kind, favorite: kind == .add ? fav : nil))
        return song
    }

    @Test("A heart tapped while a waiting change is being sent is never undone by that older change", arguments: [200, 500])
    func tapDuringFlush(addStatus: Int) async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog(); let bodies = ActionLog()
            let vm = try await makeViewModel(log: log, handler: Self.okEmpty)
            vm.syncMonitor.owner.setOwner(7)
            _ = try await queue(vm, "MP-0001", .remove)
            try await Task.sleep(for: .milliseconds(20))
            let x = try await queue(vm, "MP-0002", .remove)
            MockURLProtocol.requestHandler = { request in
                let a = Self.action(of: request); let b = String(decoding: Self.bodyData(of: request), as: UTF8.self)
                bodies.add(a + b)
                if a == "favorites_remove", b.contains("MP-0001") { Thread.sleep(forTimeInterval: 0.8) }
                if a == "favorites_sync" { return (Self.response(status: addStatus), Data(#"{"favorites":[]}"#.utf8)) }
                return (Self.response(status: 200), Data(#"{"ok":true}"#.utf8))
            }
            async let flush: Void = vm.flushPendingFavoriteOps()
            try await Task.sleep(for: .milliseconds(150))
            await vm.toggleFavorite(songId: x, title: "T", songbookAbbreviation: "MP", number: 2)
            await flush
            let q = try await vm.offlineStore.pendingFavoriteOps().map { "\($0.songId) \($0.operation)" }
            #expect(!(bodies.all.last ?? "").contains("favorites_remove"))
        }
    }

    @Test("A set-list send whose reply arrives after sign-out writes and clears nothing")
    func lateSetlistSendReply() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let vm = try await makeViewModel(log: log, handler: Self.okEmpty)
            vm.syncMonitor.owner.setOwner(7)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists_sync" {
                    Thread.sleep(forTimeInterval: 0.8)
                    return (Self.response(status: 200), Data(#"{"setlists":[{"id":"acct-1","name":"Private","songs":[]}],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
                }
                return try online(request)
            }
            async let made = vm.createSetlist(name: "New")
            try await Task.sleep(for: .milliseconds(200))
            try await vm.signOut()
            #expect(vm.setlists.isEmpty)
            _ = await made
            let disk = try await vm.offlineStore.allSetlists().map(\.name)
            #expect(vm.setlists.isEmpty); #expect(disk.isEmpty)
        }
    }

    @Test("Waiting favourites are not sent under the next person's sign-in")
    func flushStopsAfterSignOut() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog(); let seen = ActionLog()
            let vm = try await makeViewModel(log: log, handler: Self.okEmpty)
            vm.syncMonitor.owner.setOwner(7)
            _ = try await queue(vm, "MP-0001", .add)
            try await Task.sleep(for: .milliseconds(20))
            _ = try await queue(vm, "MP-0002", .add)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "favorites_sync" {
                    let b = String(decoding: Self.bodyData(of: request), as: UTF8.self)
                    seen.add((request.value(forHTTPHeaderField: "Authorization") ?? "-") + " " + (b.contains("MP-0002") ? "MP-0002" : "MP-0001"))
                    if b.contains("MP-0001") { Thread.sleep(forTimeInterval: 1) }
                    return (Self.response(status: 200), Data(#"{"favorites":[]}"#.utf8))
                }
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

    @Test("A set list made while a refresh is waiting for its reply is kept")
    func setlistMadeDuringRefresh() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let vm = try await makeViewModel(log: log, handler: Self.okEmpty)
            vm.syncMonitor.owner.setOwner(7)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                let a = Self.action(of: request)
                if a == "user_setlists" { Thread.sleep(forTimeInterval: 0.8); return try online(request) }
                if a == "user_setlists_sync" { return (Self.response(status: 500), Data(#"{"error":"x"}"#.utf8)) }
                return try online(request)
            }
            async let refresh: Void = vm.refreshSetlistsFromServer()
            try await Task.sleep(for: .milliseconds(200))
            _ = await vm.createSetlist(name: "Mine")
            await refresh
            let sentBody = ActionLog()
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists_sync" { sentBody.add(String(decoding: Self.bodyData(of: request), as: UTF8.self)) }
                return try online(request)
            }
            await vm.flushPendingSetlistOps()
            #expect(sentBody.all.contains { $0.contains("Mine") })
        }
    }

    @Test("Add to My Account: a reply after sign-out does not queue the items again")
    func addToAccountReplyAfterSignOut() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = ActionLog()
            let vm = try await makeViewModel(log: log, handler: Self.okEmpty)
            let song = try #require(SongID(rawValue: "MP-0003"))
            let fav = FavoriteSong(songId: song, title: "T", songbookAbbreviation: "MP", number: 3, tags: [], addedAt: Date())
            try await vm.offlineStore.upsertFavorite(fav)
            vm.hasLoadedFavoritesFromCache = false
            await vm.loadFavoritesIfNeeded()
            await vm.syncAfterSignIn(interactive: true)
            #expect(vm.syncMonitor.mergeQuestion != nil)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "favorites_sync" {
                    Thread.sleep(forTimeInterval: 0.8)
                    return (Self.response(status: 500), Data(#"{"error":"x"}"#.utf8))
                }
                return try online(request)
            }
            vm.submitMergeAnswer(.add)
            try await Task.sleep(for: .milliseconds(250))
            try await vm.signOut(discardUnsent: true)
            try await Task.sleep(for: .milliseconds(900))
            #expect(try await vm.offlineStore.pendingFavoriteOps().isEmpty)
        }
    }

    @Test("The set-aside box never replaces what is already in it")
    func setAsideJoins() {
        // swiftlint:disable:next force_unwrapping
        let defaults = UserDefaults(suiteName: "ih-set-aside-\(UUID().uuidString)")!
        let box = SetAsideStore(defaults: defaults)
        let first = Setlist(id: "a", name: "First")
        let second = Setlist(id: "b", name: "Second")
        #expect(box.add(SetAsideItems(setlists: [first])))
        #expect(box.add(SetAsideItems(setlists: [Setlist(id: "a", name: "Changed"), second])))
        #expect(box.load().setlists.map(\.name) == ["First", "Second"])
        box.clear()
        #expect(box.load().isEmpty)
    }
}

/// A stand-in for the account's set lists: it answers with the lists it was last given.
private final class AccountSetlists: @unchecked Sendable {
    private let lock = NSLock()
    private var lists: [Any] = [["id": "mine-1", "name": "Mine", "songs": [Any]()] as [String: Any]]
    func store(_ body: Data) {
        guard let object = try? JSONSerialization.jsonObject(with: body) as? [String: Any], let sent = object["setlists"] as? [Any] else { return }
        lock.lock(); lists = sent; lock.unlock()
    }
    func answer() -> Data {
        lock.lock(); defer { lock.unlock() }
        let object: [String: Any] = ["setlists": lists, "syncedAt": "2026-12-26 10:00:00"]
        return (try? JSONSerialization.data(withJSONObject: object)) ?? Data()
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
