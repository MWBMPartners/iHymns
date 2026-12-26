import Foundation
import GRDB
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("AccountSyncFollowUp", .serialized)
struct AccountSyncFollowUpTests {
    @Test("Deleting the account removes its rows and record from the device")
    func deleteRemovesRecord() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let vm = try await RequestHarness.makeViewModel(handler: { name in
                name == "account_delete" ? (200, Data(#"{"ok":true,"scheduled":false,"deleted":true}"#.utf8)) : RequestHarness.okEmpty(name)
            })
            _ = try await vm.deleteAccount(proof: .password("pw"), when: .now)
            let left = try await vm.offlineStore.dbQueue.read { try Int.fetchOne($0, sql: "SELECT COUNT(*) FROM account_on_device") ?? 0 }
            #expect(left == 0)
        }
    }

    @Test("Add to My Account keeps a differing device list as a new unsent list")
    func addKeepsDifferingDeviceList() async throws {
        let store = try OfflineStore(path: nil)
        _ = try await store.editSetlist(owner: .device, setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "Edited offline")) }
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        _ = try await store.applySetlistsRead(openId: account.openId, account: [Setlist(id: "slist-a", name: "Old", songs: [], updatedAt: "2026-12-25 09:00:00")])
        _ = try await store.moveDeviceItemsToAccount(accountId: 7)
        let names = try await store.savedSetlistRows(owner: account.owner).map(\.setlist.name) + store.savedSetlistRows(owner: .device).map(\.setlist.name)
        #expect(names.contains { $0.hasPrefix("Edited offline") })
    }

    @Test("A copy made after a deletion elsewhere carries no past expiry")
    func relocatedCopyDropsExpiry() async throws {
        let store = try OfflineStore(path: nil)
        let account = try await store.openAccount(accountId: 7, signInMark: "m")
        _ = try await store.editSetlist(owner: account.owner, setlistId: "slist-a") { _ in
            .save(Setlist(id: "slist-a", name: "A", songs: [], extras: ["expiresAt": .string("2026-12-01 00:00:00")])) }
        let row = try #require(try await store.savedSetlistRows(owner: account.owner).first)
        _ = try await store.applySetlistSendAnswer(openId: account.openId, sent: SentSetlist(setlist: row.setlist, changeId: row.changeId),
            result: SetlistSyncResult(setlists: [], tombstones: [SetlistTombstone(id: "slist-a", deletedAt: "2026-12-01 00:00:00", reason: "expired")]))
        let copy = try #require(try await store.savedSetlistRows(owner: account.owner).first)
        #expect(copy.setlist.extras["expiresAt"] == nil)
    }

    @Test("Signing out while connecting asks about unsent rows and clears them")
    func signOutWhileConnectingAsks() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let vm = try await RequestHarness.makeViewModel()
            let store = vm.offlineStore
            try await store.forgetAccount(accountId: 7)
            // As v9 leaves it: marked rows for person 7, no account record; then a launch with no network.
            _ = try await store.editSetlist(owner: .account(7), setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "Unsent")) }
            MockURLProtocol.requestHandler = { _ in throw URLError(.notConnectedToInternet) }
            let api = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
            let second = AppRootViewModel(sessionController: SessionController(tokenStore: FollowUpMemoryStore(), apiClient: api), apiClient: api, offlineStore: store,
                liveFollowEngine: LiveFollowEngine(apiClient: api),
                profileSync: ProfileSyncCoordinator(schema: try ProfileSchema.bundled(), defaults: UserDefaults(suiteName: "followup-\(UUID().uuidString)")!))
            try await second.sessionController.signIn(token: "t")
            await second.refreshAccountState()
            let unsent = await second.prepareSignOut()
            #expect(unsent.needsAsking)
            await second.resetLocalUserState()
            let left = try await store.savedSetlistRows(owner: .account(7)).count
            #expect(left == 0)
        }
    }

    @Test("Sign-out waits for a running send before counting")
    func signOutWaitsForRunningSend() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let started = RequestFlag(false)
            let vm = try await RequestHarness.makeViewModel(handler: { name in
                if name == "favorites_sync" { started.value = true; Thread.sleep(forTimeInterval: 1.5); return (200, Data(#"{"favorites":[{"id":"MP-9","tags":[]}]}"#.utf8)) }
                if name == "favorites" { return (200, Data(#"{"favorites":[{"id":"MP-9","tags":[]}]}"#.utf8)) }
                return RequestHarness.okEmpty(name)
            })
            let id = try #require(SongID(rawValue: "MP-9"))
            let edit = Task { await vm.toggleFavorite(songId: id, title: "Nine", songbookAbbreviation: "MP", number: 9) }
            while !started.value { try await Task.sleep(for: .milliseconds(20)) }
            let unsent = await vm.prepareSignOut()
            await edit.value
            #expect(unsent == .none)
        }
    }
}

private actor FollowUpMemoryStore: TokenStoring {
    private var value: String?
    func save(_ token: String) async throws { value = token }
    func load() async throws -> String? { value }
    func delete() async throws { value = nil }
}
