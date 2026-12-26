// AccountDevicesDeletionHistoryTests.swift
// IHFeaturesTests
//
// ELI5: Checks phase A7: the words and rules for the devices list, the 30-day deletion and the history controls, and
// that the app sends `when` only for the 30-day choice, asks about unsent changes first, signs this device out only
// after the server said yes, and shows the welcome-back message once.
//
// DETAILED: #2300 phase A7. Same harness shape as `AccountProfileTests` (faked transport, in-memory safes only; no
// Keychain, rule #60). Run only through
// `bash appApple/Scripts/swift-test-isolated.sh --filter AccountDevicesDeletionHistoryTests`.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Devices, deletion and history (A7)", .serialized)
struct AccountDevicesDeletionHistoryTests {
    // MARK: pure rules

    @Test("the 30-day choice is offered only where app_status says so, and is ticked first")
    func offeredOnlyWhereSaid() {
        #expect(AccountDeletionRules.offersThirtyDay(AppStatus(accountDeletion: true)))
        #expect(!AccountDeletionRules.offersThirtyDay(AppStatus(accountDeletion: false)))
        #expect(!AccountDeletionRules.offersThirtyDay(nil))
        #expect(AccountDeletionRules.defaultChoice(offersThirtyDay: true) == .grace)
        #expect(AccountDeletionRules.defaultChoice(offersThirtyDay: false) == .now)
    }

    @Test("the due date is the UTC date with its label, and the reminder sentence follows whether there is an email")
    func scheduledSentence() {
        let withEmail = AccountDeletionRules.scheduledMessage(dueAt: "2027-01-25T03:15:00Z", hasEmail: true)
        #expect(withEmail.contains("(UTC)"))
        #expect(withEmail.contains("Sign in before then to cancel."))
        #expect(withEmail.contains("We will email you a reminder 3 days before."))
        let noEmail = AccountDeletionRules.scheduledMessage(dueAt: "2027-01-25T03:15:00Z", hasEmail: false)
        #expect(noEmail.contains("Write this date down."))
        #expect(!noEmail.contains("We will email you"))
        // 23:30 UTC stays on its own UTC day whatever zone the phone is in.
        #expect(ServerTimestamp.utcDateText(ServerTimestamp.parse("2027-01-25 23:30:00")!).contains("25"))
        // A date that cannot be read still says something honest.
        #expect(AccountDeletionRules.scheduledMessage(dueAt: nil, hasEmail: true).contains("30 days from now"))
    }

    @Test("the 7-day hold is told by status plus reason, and honours whether the 30-day choice is offered")
    func recentHelp() {
        let hold = AccountRefusal(status: 409, reason: .recentAccountHelp)
        let offered = AccountDeletionRules.failureMessage(hold, graceOffered: true)
        let notOffered = AccountDeletionRules.failureMessage(hold, graceOffered: false)
        #expect(offered.contains("Delete in 30 days"))
        #expect(!notOffered.contains("Delete in 30 days"))
        #expect(offered.contains("last 7 days") && notOffered.contains("last 7 days"))
        // The same 409 with another word is something else entirely.
        #expect(AccountDeletionRules.failureMessage(AccountRefusal(status: 409, reason: .graceUnavailable), graceOffered: true).contains("not available on this site"))
        #expect(AccountDeletionRules.failureMessage(AccountRefusal(status: 409, reason: .accountWritesOffHere), graceOffered: true).contains("paused"))
        #expect(AccountDeletionRules.failureMessage(AccountRefusal(status: 409, reason: nil), graceOffered: true).contains("only administrator"))
    }

    @Test("a dropped connection never claims that nothing changed")
    func unknownResult() {
        let none = AccountDeletionRules.failureMessage(AccountRefusal(status: nil, reason: nil), graceOffered: true)
        #expect(none.contains("cannot tell whether"))
        #expect(AccountDeletionRules.failureMessage(AccountRefusal(status: 504, reason: nil), graceOffered: true).contains("cannot tell whether"))
        #expect(AccountDeletionRules.failureMessage(AccountRefusal(status: 503, reason: .tryAgain), graceOffered: true).contains("Nothing has been changed"))
        #expect(AccountDeletionRules.failureMessage(AccountRefusal(status: 401, reason: nil), graceOffered: true).contains("did not match"))
    }

    @Test("devices are named, described and cleaned like the website")
    func deviceRules() {
        let now = ServerTimestamp.parse("2026-12-26 12:00:00")!
        let named = SignedInDevice(id: "a", deviceName: " Kitchen iPad ", platform: "apple", appVersion: "1.2", lastSeenAt: "2026-12-26 09:00:00", isCurrent: true)
        #expect(AccountDevicesRules.label(named) == "Kitchen iPad")
        #expect(AccountDevicesRules.secondaryLine(named, now: now) == "apple · v1.2 · Last seen 3 hours ago")
        #expect(AccountDevicesRules.spokenSummary(named, now: now).contains("This device"))
        #expect(AccountDevicesRules.label(SignedInDevice(id: "b", platform: "apple")) == "Apple device")
        #expect(AccountDevicesRules.label(SignedInDevice(id: "c")) == "Unnamed device")
        #expect(AccountDevicesRules.cleanName("  " + String(repeating: "x", count: 200)).count == 120)
        #expect(AccountDevicesRules.cleanName("   ") == "")
        #expect(AccountDevicesRules.kindNote(SignedInDevice(id: "t", issuedVia: "device_code"), deviceSigninOn: false) == "Paired TV")
        #expect(AccountDevicesRules.kindNote(SignedInDevice(id: "e", issuedVia: "enrol"), deviceSigninOn: false) == nil)
        #expect(AccountDevicesRules.kindNote(SignedInDevice(id: "e", issuedVia: "enrol"), deviceSigninOn: true) == "Added automatically")
        #expect(AccountDevicesRules.kindNote(SignedInDevice(id: "o", platform: "apple", boundToDevice: false), deviceSigninOn: true)?.hasPrefix("Older app version") == true)
    }

    @Test("device refusals are read by status, and a paused site is told apart")
    func deviceRefusals() {
        #expect(AccountDevicesRules.signOutFailure(AccountRefusal(status: 404, reason: nil)).contains("already signed out"))
        #expect(AccountDevicesRules.signOutFailure(AccountRefusal(status: nil, reason: nil)).contains("was not signed out"))
        #expect(AccountDevicesRules.renameFailure(AccountRefusal(status: 409, reason: .accountWritesOffHere)) == AccountProfileMessages.pausedHere)
        #expect(AccountDevicesRules.renameFailure(AccountRefusal(status: 409, reason: nil)).contains("not available"))
        #expect(AccountDevicesRules.everywhereFailure.contains("still signed in"))
        #expect(AccountDevicesRules.everywhereFailure.contains("not signed out"))
    }

    @Test("server times are read as UTC with a space or a T")
    func serverTimes() {
        #expect(ServerTimestamp.parse("2026-12-26 03:15:00") == ServerTimestamp.parse("2026-12-26T03:15:00Z"))
        #expect(ServerTimestamp.parse("") == nil)
        #expect(ServerTimestamp.parse("not a date") == nil)
        #expect(ServerTimestamp.ageText(from: Date(timeIntervalSince1970: 0), now: Date(timeIntervalSince1970: 30)) == "just now")
    }

    @Test("a removed song leaves this device's own list too")
    func localListRemove() throws {
        let defaults = try #require(UserDefaults(suiteName: "ih-a7-\(UUID().uuidString)"))
        let store = RecentlyViewedStore(defaults: defaults)
        let one = try #require(SongID(rawValue: "MP-1"))
        let two = try #require(SongID(rawValue: "MP-2"))
        store.record(RecentlyViewedSong(songId: one, title: "One", songbookAbbreviation: "MP", number: 1))
        store.record(RecentlyViewedSong(songId: two, title: "Two", songbookAbbreviation: "MP", number: 2))
        store.remove(songId: one)
        #expect(store.load().map(\.songId) == [two])
        store.remove(songId: two)
        #expect(store.load().isEmpty)
    }

    // MARK: harness

    private actor MemoryStore: TokenStoring {
        private var value: String?
        func save(_ token: String) async throws { value = token }
        func load() async throws -> String? { value }
        func delete() async throws { value = nil }
        func current() -> String? { value }
    }

    private static func response(status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    private static func action(of request: URLRequest) -> String {
        (request.url?.query ?? "").split(separator: "&").first { $0.hasPrefix("action=") }.map { String($0.dropFirst("action=".count)) } ?? ""
    }

    private static func bodyJSON(_ request: URLRequest) -> [String: Any] {
        let data = request.httpBody ?? request.httpBodyStream.flatMap { stream -> Data? in
            stream.open(); defer { stream.close() }
            var out = Data(); var buffer = [UInt8](repeating: 0, count: 1024)
            while stream.hasBytesAvailable { let n = stream.read(&buffer, maxLength: 1024); if n <= 0 { break }; out.append(buffer, count: n) }
            return out
        }
        return data.flatMap { (try? JSONSerialization.jsonObject(with: $0)) as? [String: Any] } ?? [:]
    }

    private static let meJSON = #"{"user":{"id":9,"username":"jane","display_name":"Jane","email":"j@x.co","email_verified":true,"has_password":true,"role":"user"}}"#

    @MainActor
    private func signedInViewModel(store: MemoryStore = MemoryStore(), accountSyncOn: Bool = false, offersGrace: Bool = true) async throws -> AppRootViewModel {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
        let controller = SessionController(tokenStore: store, apiClient: apiClient)
        let defaults = try #require(UserDefaults(suiteName: "ih-a7-\(UUID().uuidString)"))
        let viewModel = AppRootViewModel(
            sessionController: controller, apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            recentlyViewedStore: RecentlyViewedStore(defaults: defaults),
            setlistSyncStateStore: SetlistSyncStateStore(defaults: defaults),
            profileSync: ProfileSyncCoordinator(schema: try ProfileSchema.bundled(), defaults: defaults)
        )
        MockURLProtocol.requestHandler = { request in
            switch Self.action(of: request) {
            case "auth_me": return (Self.response(status: 200), Data(Self.meJSON.utf8))
            case "user_setlists_sync": return (Self.response(status: 503), Data())
            default: return (Self.response(status: 200), Data("{}".utf8))
            }
        }
        try await controller.signIn(token: String(repeating: "ab", count: 32))
        await viewModel.refreshCurrentUser()
        viewModel.appStatus = AppStatus(profileSync: accountSyncOn, accountDeletion: offersGrace)
        return viewModel
    }

    // MARK: deletion

    @Test("the 30-day choice sends `when: grace`, the older one sends no `when`, and the device is signed out only after the server says yes")
    func whenIsSentOnlyForGrace() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let store = MemoryStore()
            let viewModel = try await signedInViewModel(store: store)
            nonisolated(unsafe) var bodies: [[String: Any]] = []

            // A refusal leaves everything in place.
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "account_delete" { bodies.append(Self.bodyJSON(request)) }
                return (Self.response(status: 409), Data(#"{"error":"x","reason":"recent_account_help","graceOffered":true}"#.utf8))
            }
            do { _ = try await viewModel.deleteAccount(proof: .password("pw"), when: .now); Issue.record("expected a refusal") }
            catch { #expect(AccountRefusal(error).matches(409, .recentAccountHelp)) }
            #expect(await viewModel.sessionController.state.isSignedIn)
            #expect(await store.current() != nil)
            #expect(bodies.count == 1 && bodies[0]["when"] == nil && bodies[0]["password"] as? String == "pw")

            // The 30-day choice carries `when`, and the person is then signed out here.
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "account_delete" { bodies.append(Self.bodyJSON(request)) }
                return (Self.response(status: 200), Data(#"{"ok":true,"scheduled":true,"deleted":false,"deletionDueAt":"2027-01-25T03:15:00Z"}"#.utf8))
            }
            let result = try await viewModel.deleteAccount(proof: .password("pw"), when: .grace)
            #expect(bodies.last?["when"] as? String == "grace")
            #expect(result.scheduled && result.deletionDueAt == "2027-01-25T03:15:00Z")
            #expect(await viewModel.sessionController.state == .signedOut)
            #expect(await store.current() == nil)
            #expect(await viewModel.currentUser == nil)
        }
    }

    @Test("with changes that could not be sent, deleting asks first and asks nothing of the server")
    func deletionAsksAboutUnsent() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await signedInViewModel(accountSyncOn: true)
            _ = await viewModel.createSetlist(name: "Unsent")
            nonisolated(unsafe) var deleteCalls = 0
            MockURLProtocol.requestHandler = { request in
                switch Self.action(of: request) {
                case "account_delete":
                    deleteCalls += 1
                    return (Self.response(status: 200), Data(#"{"ok":true,"deleted":true}"#.utf8))
                case "user_setlists_sync": return (Self.response(status: 503), Data())
                case "profile_sync": return (Self.response(status: 200), Data(#"{"cursor":0}"#.utf8))
                default: return (Self.response(status: 200), Data(Self.meJSON.utf8))
                }
            }
            await #expect(throws: SignOutBlockedByUnsentChanges.self) {
                _ = try await viewModel.deleteAccount(proof: .password("pw"), when: .now)
            }
            #expect(deleteCalls == 0)
            #expect(await viewModel.sessionController.state.isSignedIn)

            // "Delete anyway" is the explicit choice that goes ahead.
            let result = try await viewModel.deleteAccount(proof: .password("pw"), when: .now, discardUnsent: true)
            #expect(deleteCalls == 1 && result.deleted)
            #expect(await viewModel.sessionController.state == .signedOut)
        }
    }

    @Test("a sign-in that cancelled a waiting deletion shows the welcome-back message once")
    func welcomeBackOnce() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
            let defaults = try #require(UserDefaults(suiteName: "ih-a7-\(UUID().uuidString)"))
            let viewModel = await AppRootViewModel(
                sessionController: SessionController(tokenStore: MemoryStore(), apiClient: apiClient), apiClient: apiClient,
                offlineStore: try OfflineStore(path: nil), liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
                setlistSyncStateStore: SetlistSyncStateStore(defaults: defaults)
            )
            MockURLProtocol.requestHandler = { request in
                switch Self.action(of: request) {
                case "auth_login":
                    return (Self.response(status: 200), Data(#"{"token":"\#(String(repeating: "cd", count: 32))","deletion_cancelled":true,"user":{"id":9,"username":"jane","display_name":"Jane","role":"user"}}"#.utf8))
                case "auth_me": return (Self.response(status: 200), Data(Self.meJSON.utf8))
                default: return (Self.response(status: 200), Data("{}".utf8))
                }
            }
            try await viewModel.signIn(username: "jane", password: "pw")
            #expect(await viewModel.syncMonitor.deletionCancelledNotice)
            await viewModel.dismissDeletionCancelledNotice()
            #expect(await viewModel.syncMonitor.deletionCancelledNotice == false)
            // Signing out and in again without a cancellation shows nothing.
            MockURLProtocol.requestHandler = { request in
                switch Self.action(of: request) {
                case "auth_login": return (Self.response(status: 200), Data(#"{"token":"\#(String(repeating: "ef", count: 32))","user":{"id":9,"username":"jane","display_name":"Jane","role":"user"}}"#.utf8))
                case "auth_me": return (Self.response(status: 200), Data(Self.meJSON.utf8))
                default: return (Self.response(status: 200), Data("{}".utf8))
                }
            }
            try await viewModel.signOut()
            try await viewModel.signIn(username: "jane", password: "pw")
            #expect(await viewModel.syncMonitor.deletionCancelledNotice == false)
        }
    }

    // MARK: devices and history

    @Test("another device is signed out by id, renamed with a cleaned name, and this device is not signed out")
    func otherDevice() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let store = MemoryStore()
            let viewModel = try await signedInViewModel(store: store)
            nonisolated(unsafe) var seen: [(String, [String: Any])] = []
            MockURLProtocol.requestHandler = { request in
                let action = Self.action(of: request)
                seen.append((action, Self.bodyJSON(request)))
                if action == "devices_list" {
                    return (Self.response(status: 200), Data(#"{"devices":[{"id":"d1","deviceName":"Phone","isCurrent":true},{"id":"d2","platform":"apple"}]}"#.utf8))
                }
                if action == "device_rename" { return (Self.response(status: 200), Data(#"{"ok":true,"deviceName":"Hall iPad"}"#.utf8)) }
                return (Self.response(status: 200), Data(#"{"ok":true}"#.utf8))
            }
            let devices = try await viewModel.loadDevices()
            #expect(devices.map(\.id) == ["d1", "d2"] && devices[0].isCurrent)
            try await viewModel.signOutOtherDevice(id: "d2")
            #expect(try await viewModel.renameDevice(id: "d2", name: "  Hall iPad  ") == "Hall iPad")
            #expect(seen.contains { $0.0 == "device_signout" && $0.1["id"] as? String == "d2" })
            #expect(seen.contains { $0.0 == "device_rename" && $0.1["name"] as? String == "Hall iPad" })
            #expect(await viewModel.sessionController.state.isSignedIn)
            #expect(await store.current() != nil)
        }
    }

    @Test("removing or clearing history changes this device's list only after the account took it")
    func historyControls() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await signedInViewModel()
            let one = try #require(SongID(rawValue: "MP-1"))
            let two = try #require(SongID(rawValue: "MP-2"))
            await viewModel.recentlyViewedStore.record(RecentlyViewedSong(songId: one, title: "One", songbookAbbreviation: "MP", number: 1))
            await viewModel.recentlyViewedStore.record(RecentlyViewedSong(songId: two, title: "Two", songbookAbbreviation: "MP", number: 2))

            // Offline: nothing changes, and the words say so.
            MockURLProtocol.requestHandler = { _ in throw URLError(.notConnectedToInternet) }
            let failure = await viewModel.removeFromHistory(one)
            #expect(failure?.contains("not removed") == true)
            #expect(await viewModel.recentlyViewedStore.load().count == 2)

            // Online: the account takes it, then the device forgets it.
            nonisolated(unsafe) var seen: [(String, [String: Any])] = []
            MockURLProtocol.requestHandler = { request in
                seen.append((Self.action(of: request), Self.bodyJSON(request)))
                return (Self.response(status: 200), Data(#"{"ok":true,"removed":1,"cleared":1}"#.utf8))
            }
            #expect(await viewModel.removeFromHistory(one) == nil)
            #expect(seen.last?.0 == "song_history_remove" && seen.last?.1["song_id"] as? String == "MP-1")
            #expect(await viewModel.recentlyViewedStore.load().map(\.songId) == [two])
            #expect(await viewModel.clearViewingHistory() == nil)
            #expect(seen.last?.0 == "song_history_clear")
            #expect(await viewModel.recentlyViewedStore.load().isEmpty)

            // A paused site refuses by status plus reason, in the app's own words.
            MockURLProtocol.requestHandler = { _ in (Self.response(status: 409), Data(#"{"error":"x","reason":"account_writes_off_here"}"#.utf8)) }
            #expect(await viewModel.clearViewingHistory() == AccountProfileMessages.pausedHere)
        }
    }
}
