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
            log.add(name)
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
                name == "user_setlists" ? (200, Data(#"{"setlists":[{"id":"acct-1","name":"From account","songs":[]}]}"#.utf8)) : Self.okEmpty(name)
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

private final class Box: @unchecked Sendable {
    private let lock = NSLock()
    private var flag: Bool
    init(paused: Bool) { flag = paused }
    var paused: Bool {
        get { lock.lock(); defer { lock.unlock() }; return flag }
        set { lock.lock(); flag = newValue; lock.unlock() }
    }
}
