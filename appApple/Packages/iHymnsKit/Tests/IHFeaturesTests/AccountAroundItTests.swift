// AccountAroundItTests.swift
// IHFeaturesTests
//
// ELI5: Checks the small things around saved items: the "Connecting to your account" line, the "Not saved" label on a
// set list the account refused, and that the status count is exactly the number of marked rows.
//
// DETAILED: #2300 step S9. Real view model, real in-memory store, pretend server. Never the Keychain (rule #60). Each test
// names the change that must turn it red.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Around the saved items (#2300 S9)", .serialized)
struct AccountAroundItTests {
    private func song(_ raw: String) throws -> SongID { try #require(SongID(rawValue: raw)) }

    @Test("the line says it is connecting, with no count, while the account number is unknown (red if `connecting` is ignored)")
    func connectingLine() {
        let line = SyncStatusRules.derive(
            signedIn: true, connecting: true, failure: nil, writesPaused: false, waiting: 3, lastSuccessAt: nil, now: Date()
        )
        #expect(line.state == .connecting)
        #expect(line.text == "Connecting to your account")
        #expect(line.waiting == 0)
        #expect(line.showsRetry)
        let signedOut = SyncStatusRules.derive(
            signedIn: false, connecting: true, failure: nil, writesPaused: false, waiting: 0, lastSuccessAt: nil, now: Date()
        )
        #expect(signedOut.state == .hidden)
    }

    @Test("a set list the account refuses is labelled Not saved, stays marked, and the label goes when a later run saves it (red if the label is not rebuilt)")
    func notSavedLabel() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let refuse = RequestFlag(true)
            let viewModel = try await RequestHarness.makeViewModel(handler: { name in
                if name == "user_setlists_sync", refuse.value { return (413, Data()) }
                return RequestHarness.okEmpty(name)
            })
            let list = await viewModel.createSetlist(name: "Too big")
            #expect(viewModel.isNotSaved(setlistId: list.id))
            #expect(await viewModel.countUnsentChanges().setlists == 1)        // refused, so still waiting

            refuse.value = false
            await viewModel.syncAccount()
            #expect(!viewModel.isNotSaved(setlistId: list.id))                 // the next run did not refuse it
        }
    }

    @Test("the Not saved label belongs to one account and is gone after sign-out (red if it is kept)")
    func notSavedGoesAtSignOut() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel(handler: { name in
                name == "user_setlists_sync" ? (413, Data()) : RequestHarness.okEmpty(name)
            })
            let list = await viewModel.createSetlist(name: "Too big")
            #expect(viewModel.isNotSaved(setlistId: list.id))
            try await viewModel.signOut(discardUnsent: true)
            #expect(!viewModel.isNotSaved(setlistId: list.id))
        }
    }

    @Test("the status count is the number of marked rows, not every stored row (red if every row is counted)")
    func countIsMarkedRows() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel(handler: { name in
                if ["favorites_sync", "user_setlists_sync", "favorites_remove"].contains(name) { return (503, Data()) }
                // The account holds one favourite already, so the device stores one row the account has (not marked).
                if name == "favorites" { return (200, Data(#"{"favorites":[{"id":"MP-5","tags":[]}]}"#.utf8)) }
                return RequestHarness.okEmpty(name)
            })
            await viewModel.syncAccount()                                      // reads the account's one favourite
            await viewModel.toggleFavorite(songId: try song("MP-1"), title: "One", songbookAbbreviation: "MP", number: 1)
            await viewModel.toggleFavorite(songId: try song("MP-2"), title: "Two", songbookAbbreviation: "MP", number: 2)
            _ = await viewModel.createSetlist(name: "A")
            let store = viewModel.offlineStore
            let favouriteRows = try await store.savedFavoriteRows(owner: .account(7))
            #expect(favouriteRows.count == 3)                                  // two marked and one the account has
            let marked = favouriteRows.filter(\.isMarked).count
                + (try await store.savedSetlistRows(owner: .account(7)).filter(\.isMarked).count)
            #expect(marked == 3)
            let unsent = await viewModel.countUnsentChanges()
            #expect(unsent.total == marked)
            await viewModel.refreshSyncStatus()
            #expect(viewModel.syncMonitor.waiting == marked)
        }
    }
}
