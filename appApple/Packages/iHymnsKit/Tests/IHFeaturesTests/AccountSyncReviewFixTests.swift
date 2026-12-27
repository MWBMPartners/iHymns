// AccountSyncReviewFixTests.swift
// IHFeaturesTests
//
// ELI5: Checks the second-tool review fixes at the screen-model level: a rejected sign-in hides the account, signing
// out never deletes another person's waiting changes, a change made during sign-out is kept, one worker per opened
// account, a sign-in whose person is unknown gets looked up, and a drag that no longer fits the list is ignored.
//
// DETAILED: #2300. Real view model, real in-memory store, pretend server, never the Keychain (rule #60). Each test names
// the change that must turn it red.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Account sync review fixes", .serialized)
struct AccountSyncReviewFixTests {
    private func song(_ raw: String) throws -> SongID { try #require(SongID(rawValue: raw)) }

    private func entry(_ raw: String) -> SetlistSongEntry {
        SetlistSongEntry(songId: SongID(rawValue: raw)!, title: raw, songbookAbbreviation: "MP", number: 1)
    }

    @MainActor
    private func offlineViewModel(status: Int = 503) async throws -> AppRootViewModel {
        try await RequestHarness.makeViewModel(handler: { name in
            if name == "favorites_sync" || name == "user_setlists_sync" || name == "favorites_remove" { return (status, Data()) }
            return RequestHarness.okEmpty(name)
        })
    }

    /// Puts the view model in the "Connecting" state: a different sign-in whose person is not known yet.
    @MainActor
    private func makeConnecting(_ viewModel: AppRootViewModel) async throws {
        try await viewModel.sessionController.signOut()
        try await viewModel.sessionController.signIn(token: "other")
        viewModel.currentUser = nil
        #expect(await viewModel.refreshAccountState() == .connecting)
    }

    // MARK: - HTTP 401

    @Test("an answer of 401 ends the sign-in: the account's items are hidden and kept (red if the failure is only noted)")
    func rejectedSignInHidesAccount() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel(status: 401)
            await viewModel.toggleFavorite(songId: try song("MP-9"), title: "Nine", songbookAbbreviation: "MP", number: 9)
            #expect(await viewModel.sessionController.state == .signedOut)
            #expect(viewModel.favorites.isEmpty)
            #expect(try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7)).count == 1)
        }
    }

    // MARK: - Signing out while connecting

    @Test("signing out while connecting keeps the earlier account's waiting changes (red if they are deleted)")
    func connectingSignOutHolds() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            await viewModel.toggleFavorite(songId: try song("MP-9"), title: "Nine", songbookAbbreviation: "MP", number: 9)
            try await makeConnecting(viewModel)
            try await viewModel.signOut(discardUnsent: true)
            let kept = try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7))
            #expect(kept.count == 1 && kept[0].isMarked)
        }
    }

    @Test("while connecting, an earlier account's waiting changes are not counted as this person's (red if they are)")
    func connectingCountIgnoresEarlierAccount() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            await viewModel.toggleFavorite(songId: try song("MP-9"), title: "Nine", songbookAbbreviation: "MP", number: 9)
            try await makeConnecting(viewModel)
            #expect(await viewModel.countUnsentChanges().favourites == 0)
        }
    }

    // MARK: - An edit made while signing out

    @Test("a change made after the question was answered is kept; the ones agreed to go are removed (red if everything goes)")
    func editDuringSignOutKept() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            await viewModel.toggleFavorite(songId: try song("MP-1"), title: "One", songbookAbbreviation: "MP", number: 1)
            let agreed = await viewModel.marksAgreedToDiscard(discardUnsent: true)
            await viewModel.toggleFavorite(songId: try song("MP-2"), title: "Two", songbookAbbreviation: "MP", number: 2)
            await viewModel.resetLocalUserState(discarding: agreed)
            let kept = try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7)).map(\.favorite.songId.rawValue)
            #expect(kept == ["MP-2"])
        }
    }

    @Test("without choosing to discard, every waiting change is kept at sign-out (red if nothing was agreed yet it goes)")
    func nothingAgreedKeepsAll() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            await viewModel.toggleFavorite(songId: try song("MP-1"), title: "One", songbookAbbreviation: "MP", number: 1)
            let agreed = await viewModel.marksAgreedToDiscard(discardUnsent: false)
            #expect(agreed.marks.isEmpty)
            await viewModel.resetLocalUserState(discarding: agreed)
            #expect(try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7)).count == 1)
        }
    }

    @Test("a deleted account's local clean-up that fails does not stop the app (the record is closed for the 30-day clear-out)")
    func deletedAccountCleanupFailureIsHandled() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            try await viewModel.offlineStore.closeDatabaseForTesting()
            await viewModel.forgetDeletedAccount(7)
        }
    }

    // MARK: - One worker, and looking up an unknown sign-in

    @Test("many runs started together share one worker (red if the worker is made without looking first)")
    func oneWorker() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            for _ in 0..<25 {
                viewModel.syncMonitor.worker = nil
                viewModel.syncMonitor.workerOpenId = nil
                viewModel.syncMonitor.workersMade = 0
                let runs = (0..<16).map { _ in Task { @MainActor in _ = await viewModel.syncAccount() } }
                for run in runs { await run.value }
                #expect(viewModel.syncMonitor.workersMade == 1)
            }
        }
    }

    @Test("a sign-in with an unknown person is looked up when the connection returns, so Connecting ends (red if no auth_me is made)")
    func connectingResolvesOnSync() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            try await makeConnecting(viewModel)
            let result = await viewModel.syncAccount()
            #expect(result != nil)
            if case .open(let account) = await viewModel.refreshAccountState() { #expect(account.accountId == 7) } else { Issue.record("still connecting") }
        }
    }

    // MARK: - Moving songs

    @Test("a move that no longer fits the list is ignored and a far drop position is clamped (red if positions are not checked)")
    func moveIsBoundsChecked() throws {
        let songs = [entry("MP-1"), entry("MP-2"), entry("MP-3"), entry("MP-4")]
        #expect(AppRootViewModel.movedSongs(songs, fromOffsets: IndexSet(integer: 4), toOffset: 0) == nil)
        #expect(AppRootViewModel.movedSongs(songs, fromOffsets: IndexSet(integer: -1), toOffset: 0) == nil)
        #expect(AppRootViewModel.movedSongs(songs, fromOffsets: IndexSet(), toOffset: 0) == nil)
        let clamped = try #require(AppRootViewModel.movedSongs(songs, fromOffsets: IndexSet(integer: 0), toOffset: 99))
        #expect(clamped.map(\.songId.rawValue) == ["MP-2", "MP-3", "MP-4", "MP-1"])
        let normal = try #require(AppRootViewModel.movedSongs(songs, fromOffsets: IndexSet(integer: 3), toOffset: 0))
        #expect(normal.map(\.songId.rawValue) == ["MP-4", "MP-1", "MP-2", "MP-3"])
    }
}
