// AccountSyncReviewRound2Tests.swift
// IHFeaturesTests
//
// ELI5: Checks the second round of review fixes: "who am I" answered with 401 ends a Connecting sign-in, a rejected
// sign-in clears what a normal sign-out clears, an unreadable
// store never means "clear everything", and later settings changes survive the clear-out.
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

private final class ScopeResets: @unchecked Sendable {
    private let lock = NSLock()
    private var reasons: [String] = []
    private var token: NSObjectProtocol?
    private let center = NotificationCenter()
    /// Listens on a private centre and makes `viewModel` post there, so other tests' resets are not counted.
    @MainActor
    init(_ viewModel: AppRootViewModel) {
        viewModel.contentScopeCenter = center
        token = center.addObserver(forName: .ihContentScopeDidReset, object: nil, queue: nil) { [self] note in
            lock.lock(); defer { lock.unlock() }
            reasons.append(note.userInfo?[ContentScopeReset.reasonKey] as? String ?? "")
        }
    }
    deinit { if let token { center.removeObserver(token) } }
    var seen: [String] { lock.lock(); defer { lock.unlock() }; return reasons }
}

@Suite("Account sync review fixes, round 2", .serialized)
struct AccountSyncReviewRound2Tests {
    private func song(_ raw: String) throws -> SongID { try #require(SongID(rawValue: raw)) }

    /// Every account request is answered `status`; "who am I" is answered `meStatus`.
    @MainActor
    private func answer(all status: Int, me meStatus: Int = 200) {
        MockURLProtocol.requestHandler = { request in
            let name = RequestHarness.action(of: request)
            if name == "auth_me" {
                return (RequestHarness.response(status: meStatus), meStatus == 200 ? Data(#"{"user":{"id":7,"username":"j","display_name":"J","role":"user"}}"#.utf8) : Data())
            }
            return (RequestHarness.response(status: status), Data())
        }
    }

    @MainActor
    private func offlineViewModel() async throws -> AppRootViewModel {
        try await RequestHarness.makeViewModel(handler: { name in
            if name == "favorites_sync" || name == "user_setlists_sync" || name == "favorites_remove" { return (503, Data()) }
            return RequestHarness.okEmpty(name)
        })
    }

    @MainActor
    private func makeConnecting(_ viewModel: AppRootViewModel) async throws {
        try await viewModel.sessionController.signOut()
        try await viewModel.sessionController.signIn(token: "other")
        viewModel.currentUser = nil
        #expect(await viewModel.refreshAccountState() == .connecting)
    }

    // MARK: - "Who am I" answered with 401

    @Test("a 401 to the lookup of who is signed in ends a Connecting sign-in and clears what a sign-out clears (red if it is swallowed)")
    func lookupRejectionEndsConnecting() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            try await makeConnecting(viewModel)
            let resets = ScopeResets(viewModel)
            answer(all: 503, me: 401)
            await viewModel.syncAccount()
            #expect(await viewModel.sessionController.state == .signedOut)
            #expect(await viewModel.refreshAccountState() == .noAccount)
            #expect(viewModel.syncMonitor.isConnecting == false)
            #expect(resets.seen.contains("signedOut"))
        }
    }

    // MARK: - Waiting deletes

    @Test("a 401 from the sync worker cancels the Undo timers and clears the waiting deletes (red if they stay)")
    func workerRejectionClearsUndo() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            let list = await viewModel.createSetlist(name: "Sunday")
            await viewModel.requestDeleteSetlist(list.id)?.value
            #expect(viewModel.pendingSetlistDeletes.count == 1)
            answer(all: 401)
            await viewModel.syncAccount()
            #expect(await viewModel.sessionController.state == .signedOut)
            #expect(viewModel.pendingSetlistDeletes.isEmpty)
            #expect(viewModel.setlistUndoTimers.isEmpty)
            // The delete was saved when it was tapped, so it is still a waiting change of its account.
            let rows = try await viewModel.offlineStore.savedSetlistRows(owner: .account(7))
            #expect(rows.count == 1 && rows[0].isRemoved && rows[0].isMarked)
        }
    }

    @Test("a delete chosen while the sign-out request was on its way is kept as a waiting change (red if it is dropped)")
    func deleteDuringSignOutKept() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            await viewModel.toggleFavorite(songId: try song("MP-1"), title: "One", songbookAbbreviation: "MP", number: 1)
            let list = await viewModel.createSetlist(name: "Sunday")
            let agreed = await viewModel.marksAgreedToDiscard(discardUnsent: true)
            await viewModel.requestDeleteSetlist(list.id)?.value
            await viewModel.resetLocalUserState(discarding: agreed)
            let rows = try await viewModel.offlineStore.savedSetlistRows(owner: .account(7))
            #expect(rows.count == 1 && rows[0].isRemoved && rows[0].isMarked)
            #expect(viewModel.pendingSetlistDeletes.isEmpty)
        }
    }

    // MARK: - An unreadable store never clears

    @Test("when the waiting changes cannot be read, nothing at all is agreed: no mark, no waiting delete, no settings change (red if unknown means some are discarded)")
    func unreadableMeansKeep() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            await viewModel.toggleFavorite(songId: try song("MP-1"), title: "One", songbookAbbreviation: "MP", number: 1)
            let list = await viewModel.createSetlist(name: "Sunday")
            await viewModel.requestDeleteSetlist(list.id)?.value
            try await viewModel.offlineStore.closeDatabaseForTesting()
            let agreed = await viewModel.marksAgreedToDiscard(discardUnsent: true)
            #expect(agreed.marks.isEmpty)
            #expect(agreed.settings.isEmpty)
        }
    }

    // MARK: - Settings changes made later

    @Test("settings changes queued after the agreement stay in the notebook; the agreed ones go, matched by value (red if all are cleared)")
    @MainActor
    func laterSettingsChangesKept() throws {
        // swiftlint:disable:next force_unwrapping
        let defaults = UserDefaults(suiteName: "ih-settings-keep-\(UUID().uuidString)")!
        let coordinator = ProfileSyncCoordinator(schema: try ProfileSchema.bundled(), defaults: defaults)
        let store = ProfileSyncStateStore(defaults: defaults)
        var state = ProfileSyncState()
        state.outbox["a"] = ProfileOutboxItem(operation: "set", value: .string("x"), seq: 1)
        state.outbox["b"] = ProfileOutboxItem(operation: "set", value: .string("y"), seq: 3)
        store.save(state, userId: 7)
        coordinator.forget(userId: 7, discarding: [ProfileAgreedChange(id: "a", operation: "set", value: .string("x"))])
        #expect(Set(store.load(userId: 7).outbox.keys) == ["b"])
        store.save(state, userId: 7)
        coordinator.forget(userId: 7, discarding: state.agreedChanges)
        #expect(store.load(userId: 7).outbox.isEmpty)
        store.save(state, userId: 7)
        coordinator.forget(userId: 7)
        #expect(store.load(userId: 7).outbox.isEmpty)
        // Agreeing to nothing (an unreadable store) keeps them for their own person only: another person's notebook is separate.
        store.save(state, userId: 7)
        coordinator.forget(userId: 7, discarding: [])
        #expect(Set(store.load(userId: 7).outbox.keys) == ["a", "b"])
        #expect(store.load(userId: 8).outbox.isEmpty)
        coordinator.forget(userId: 8)
        #expect(Set(store.load(userId: 7).outbox.keys) == ["a", "b"])
    }
}
