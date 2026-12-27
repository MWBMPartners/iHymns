// AccountLeavingTests.swift
// IHFeaturesTests
//
// ELI5: Checks the ways an account leaves a device: signing out always asks when something is unsent (and also when the
// count cannot be read), a sign-in that ran out hides the account's items but keeps them for the same person, another
// person never sees or counts the earlier person's held items, and a set list waiting out its Undo time is not sent.
//
// DETAILED: #2300 step S8 and the S6 follow-up note. Real view model, real in-memory store, pretend server. Never the
// Keychain (rule #60). Each test names the change that must turn it red.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Leaving an account (#2300 S8)", .serialized)
struct AccountLeavingTests {
    private func song(_ raw: String) throws -> SongID { try #require(SongID(rawValue: raw)) }

    /// Signed in as person 7 over a pretend server that refuses every send, so each edit stays unsent.
    @MainActor
    private func makeOfflineViewModel(log: RequestLog = RequestLog()) async throws -> AppRootViewModel {
        try await RequestHarness.makeViewModel(handler: { name in
            log.add(name)
            if name == "favorites_sync" || name == "user_setlists_sync" || name == "favorites_remove" { return (503, Data()) }
            return RequestHarness.okEmpty(name)
        })
    }

    @Test("signing out asks when anything is unsent, whatever the site's switches say (red if the count is skipped)")
    func alwaysAsks() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeOfflineViewModel()
            #expect(viewModel.appStatus == nil)                       // no switch has been read from the site at all
            await viewModel.toggleFavorite(songId: try song("MP-9"), title: "Nine", songbookAbbreviation: "MP", number: 9)

            await #expect(throws: SignOutBlockedByUnsentChanges(unsent: UnsentChanges(favourites: 1, setlists: 0, settings: 0))) {
                try await viewModel.signOut()
            }
            #expect(await viewModel.sessionController.state.isSignedIn)
            #expect(viewModel.isFavorite(try song("MP-9")))
        }
    }

    @Test("a count that cannot be read also asks (red if an unreadable count is treated as nothing waiting)")
    func unreadableCountAsks() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeOfflineViewModel()
            try await viewModel.offlineStore.closeDatabaseForTesting()              // from now on the device's database cannot be read

            let unsent = await viewModel.countUnsentChanges()

            #expect(unsent.couldNotCount)
            #expect(unsent.needsAsking)
        }
    }

    @Test("Sign out anyway discards the unsent items and the account's items leave the device (red if the account's rows stay)")
    func signOutAnywayClears() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeOfflineViewModel()
            await viewModel.toggleFavorite(songId: try song("MP-9"), title: "Nine", songbookAbbreviation: "MP", number: 9)
            try await viewModel.signOut(discardUnsent: true)
            #expect(try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7)).isEmpty)
            #expect(viewModel.favorites.isEmpty)
        }
    }

    @Test("an expired sign-in hides the account's items and keeps them for the same person (red if the rows are deleted or still shown)")
    func expiredSignInKeepsItems() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeOfflineViewModel()
            await viewModel.toggleFavorite(songId: try song("MP-9"), title: "Nine", songbookAbbreviation: "MP", number: 9)
            #expect(viewModel.isFavorite(try song("MP-9")))

            // The sign-in ends without the person signing out (it ran out): the controller is signed out, nothing else ran.
            try await viewModel.sessionController.signOut()
            await viewModel.refreshAccountState()
            #expect(viewModel.favorites.isEmpty)                       // hidden
            #expect(try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7)).count == 1)   // kept

            // The same person signs in again (a new sign-in, so a new mark): the item is back, still unsent.
            try await viewModel.sessionController.signIn(token: "t2")
            await viewModel.syncAfterSignIn(interactive: false)
            #expect(viewModel.isFavorite(try song("MP-9")))
            #expect(try await viewModel.offlineStore.savedFavoriteRows(owner: .account(7)).filter(\.isMarked).count == 1)
        }
    }

    @Test("an earlier account's held items are never counted or shown for the person now signed in (red if the count covers every owner)")
    func heldItemsNeverCounted() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()   // person 7 is signed in and open
            let store = viewModel.offlineStore
            // Person 3 was here earlier and never got an unsent favourite to the account.
            try await store.forgetAccount(accountId: 7)
            _ = try await store.openAccount(accountId: 3, signInMark: "m3")
            let unsent = FavoriteSong(songId: try song("MP-2"), title: "Two", songbookAbbreviation: "MP", number: 2, tags: [], addedAt: Date(timeIntervalSince1970: 100))
            _ = try await store.editFavorite(owner: .account(3), songId: unsent.songId) { _ in .save(unsent) }

            await viewModel.syncAfterSignIn(interactive: false)        // person 7 signs in: person 3's items are held

            #expect(viewModel.favorites.isEmpty)
            #expect(await viewModel.countUnsentChanges() == .none)
            #expect(try await store.savedFavoriteRows(owner: .account(3)).count == 1)   // held, not deleted
        }
    }

    @Test("a set list waiting out its Undo time is not sent, and is sent once the delete is carried out (red if held lists are ignored)")
    func undoWindowListNotSent() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await makeOfflineViewModel(log: log)
            let list = await viewModel.createSetlist(name: "Sunday")          // unsent: the pretend server refuses
            let before = log.count("user_setlists_sync")
            #expect(before >= 1)

            await viewModel.requestDeleteSetlist(list.id)?.value
            await viewModel.syncAccount()
            #expect(log.count("user_setlists_sync") == before)                // hidden for Undo: nothing about it is sent

            await viewModel.undoDeleteSetlist(list.id)
            #expect(viewModel.setlists.map(\.id) == [list.id])

            viewModel.setlistUndoWindow = .milliseconds(100)
            await viewModel.requestDeleteSetlist(list.id)?.value
            try await Task.sleep(for: .milliseconds(800))                     // the Undo time ends: the delete is sent
            #expect(viewModel.pendingSetlistDeletes.isEmpty)
            #expect(log.count("user_setlists_sync") > before)                 // the delete itself is now sent
        }
    }
}
