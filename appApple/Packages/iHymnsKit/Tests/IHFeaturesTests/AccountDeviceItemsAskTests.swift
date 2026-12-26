// AccountDeviceItemsAskTests.swift
// IHFeaturesTests
//
// ELI5: Checks the question after a hand sign-in ("Add to My Account" or "Keep Only on This Device"): closing it sends
// nothing, a start-up sign-in never asks, and adding never makes a second copy of something the account already has.
//
// DETAILED: #2300 step S7. Real view model, real in-memory store, pretend server. Never the Keychain (rule #60).
// Each test names the change that must turn it red.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Question about this device's items (#2300 S7)", .serialized)
struct AccountDeviceItemsAskTests {
    private func favorite(_ raw: String, title: String? = nil) throws -> FavoriteSong {
        FavoriteSong(songId: try #require(SongID(rawValue: raw)), title: title ?? raw, songbookAbbreviation: "MP", number: 1, tags: [], addedAt: Date(timeIntervalSince1970: 100))
    }

    /// A signed-in view model whose pretend server records each request name, and which holds one device-only favourite.
    @MainActor
    private func makeViewModel(log: RequestLog, sendsFail: Bool = false) async throws -> AppRootViewModel {
        let viewModel = try await RequestHarness.makeViewModel(handler: { name in
            log.add(name)
            if sendsFail, name == "favorites_sync" || name == "user_setlists_sync" { return (503, Data()) }
            // The account has MP-5 (tagged "account") when the test asks for the failing-send set-up.
            if sendsFail, name == "favorites" { return (200, Data(#"{"favorites":[{"id":"MP-5","tags":["account"]}]}"#.utf8)) }
            return RequestHarness.okEmpty(name)
        })
        let own = try favorite("MP-5", title: "Device five")
        _ = try await viewModel.offlineStore.editFavorite(owner: .device, songId: own.songId) { _ in .save(own) }
        return viewModel
    }

    @Test("a hand sign-in with items of the device's own asks once, in the plan's words (red if mustAsk ignores 'by hand')")
    func handSignInAsks() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(log: RequestLog())
            await viewModel.syncAfterSignIn(interactive: true)
            let question = try #require(viewModel.syncMonitor.mergeQuestion)
            #expect(question.favorites == 1 && question.setlists == 0)
            #expect(question.message == "This device has 1 favourite that isn't in your account. Add it?")
            // A second hand sign-in while the question is open does not raise a second one.
            await viewModel.syncAfterSignIn(interactive: true)
            #expect(viewModel.syncMonitor.mergeQuestion == question)
        }
    }

    @Test("a start-up sign-in never asks (red if it asks whether or not the sign-in was by hand)")
    func startUpNeverAsks() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(log: RequestLog())
            await viewModel.syncAfterSignIn(interactive: false)
            #expect(viewModel.syncMonitor.mergeQuestion == nil)
            // The row on the Account screen is the later way in: the count is there.
            #expect(viewModel.syncMonitor.deviceOnlyCount == 1)
        }
    }

    @Test("closing or keeping sends nothing and changes nothing (red if closing is treated as Add)")
    func keepSendsNothing() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await makeViewModel(log: log)
            await viewModel.syncAfterSignIn(interactive: true)
            await viewModel.answerMergeQuestion(.keepOnDevice)
            #expect(viewModel.syncMonitor.mergeQuestion == nil)
            #expect(log.count("favorites_sync") == 0 && log.count("user_setlists_sync") == 0)
            #expect(try await viewModel.offlineStore.savedFavoriteRows(owner: .device).count == 1)
            let account = try #require(try await viewModel.offlineStore.openAccount())
            #expect(try await viewModel.offlineStore.savedFavoriteRows(owner: account.owner).isEmpty)
            #expect(viewModel.syncMonitor.deviceOnlyCount == 1)
        }
    }

    @Test("Add moves the device's items to the account as unsent and does not duplicate what the account has (red if the 'already there' check is dropped)")
    func addDoesNotDuplicate() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(log: RequestLog(), sendsFail: true)
            let store = viewModel.offlineStore
            let account = try #require(try await store.openAccount())
            // The account already has MP-5, as the account knows it (unmarked); the device holds its own copy too.
            let fiveId = try #require(SongID(rawValue: "MP-5"))
            _ = try await store.applyFavoritesRead(openId: account.openId, account: [FavoriteEntry(songId: fiveId, tags: ["account"])])
            #expect(try await store.savedFavoriteRows(owner: account.owner).count == 1)
            let extra = try favorite("MP-6")
            _ = try await store.editFavorite(owner: .device, songId: extra.songId) { _ in .save(extra) }

            await viewModel.syncAfterSignIn(interactive: true)
            await viewModel.answerMergeQuestion(.add)

            let rows = try await store.savedFavoriteRows(owner: account.owner)
            #expect(rows.map(\.favorite.songId.rawValue).sorted() == ["MP-5", "MP-6"])
            let five = try #require(rows.first { $0.favorite.songId.rawValue == "MP-5" })
            #expect(five.favorite.tags == ["account"] && !five.isMarked)   // the account's own copy stands
            #expect(try #require(rows.first { $0.favorite.songId.rawValue == "MP-6" }).isMarked)
            #expect(try await store.savedFavoriteRows(owner: .device).isEmpty)
            #expect(viewModel.syncMonitor.deviceOnlyCount == 0)
        }
    }
}
