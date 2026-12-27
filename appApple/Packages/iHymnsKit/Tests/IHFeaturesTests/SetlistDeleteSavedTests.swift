// SetlistDeleteSavedTests.swift
// IHFeaturesTests
//
// ELI5: Checks that a deleted set list is saved the moment it is tapped (as a waiting change like any other), that
// the ten seconds only delay sending, and that Undo and sign-out treat it correctly.
//
// DETAILED: #2300, D-065 rule A. Real view model, real in-memory store, pretend server, never the Keychain (rule #60).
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

private final class UserBox: @unchecked Sendable {
    private let lock = NSLock()
    private var current = 7
    private var accepting = false
    var acceptsSends: Bool { get { lock.lock(); defer { lock.unlock() }; return accepting } set { lock.lock(); accepting = newValue; lock.unlock() } }
    var id: Int { get { lock.lock(); defer { lock.unlock() }; return current } set { lock.lock(); current = newValue; lock.unlock() } }
}

@Suite("A deleted set list is saved when tapped (#2300, D-065)", .serialized)
struct SetlistDeleteSavedTests {
    /// Person 7, signed in, over a pretend server that refuses every send, so each edit stays unsent.
    @MainActor
    private func offlineViewModel(log: RequestLog = RequestLog()) async throws -> AppRootViewModel {
        try await RequestHarness.makeViewModel(handler: { name in
            log.add(name)
            if name == "favorites_sync" || name == "user_setlists_sync" || name == "favorites_remove" { return (503, Data()) }
            return RequestHarness.okEmpty(name)
        })
    }

    @Test("A1: right after the tap the row is a marked removal, with the ten seconds still to run (red if the save waits for the timer)")
    func savedAtOnce() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            let list = await viewModel.createSetlist(name: "Sunday")
            let started = ContinuousClock.now
            await viewModel.requestDeleteSetlist(list.id)?.value
            #expect(ContinuousClock.now - started < .seconds(3))
            let rows = try await viewModel.offlineStore.savedSetlistRows(owner: .account(7))
            #expect(rows.count == 1 && rows[0].isRemoved && rows[0].isMarked)
            #expect(viewModel.pendingSetlistDeletes.first?.isUndoable == true)
            #expect(viewModel.setlistUndoTimers.count == 1)
            viewModel.endSetlistUndoOffers()
        }
    }

    @Test("A2: after the agreement is made, a delete tapped later is still a marked row when the device is left (red if leaving discards marks that were not agreed)")
    func lateDeleteKeptWhenLeaving() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            let list = await viewModel.createSetlist(name: "Sunday")
            let agreed = await viewModel.marksAgreedToDiscard(discardUnsent: true)
            await viewModel.requestDeleteSetlist(list.id)?.value
            viewModel.syncMonitor.accountState = .noAccount
            await viewModel.resetLocalUserState(discarding: agreed)
            let rows = try await viewModel.offlineStore.savedSetlistRows(owner: .account(7))
            #expect(rows.count == 1 && rows[0].isRemoved && rows[0].isMarked)
        }
    }

    @Test("A3: a delete kept for person 7 is not shown to person 8 who has a list with the same id, and is sent when 7 signs in again (red if the screen filters by id or held rows are not sent)")
    func keptDeleteSurvivesAnotherPerson() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let user = UserBox()
            let sentBodies = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel(handler: { _ in (503, Data()) })
            MockURLProtocol.requestHandler = { request in
                let name = RequestHarness.action(of: request)
                log.add(name)
                if name == "auth_me" {
                    return (RequestHarness.response(status: 200), Data(#"{"user":{"id":\#(user.id),"username":"u","display_name":"U","role":"user"}}"#.utf8))
                }
                if name == "user_setlists_sync" {
                    if user.acceptsSends { sentBodies.add(String(decoding: RequestHarness.bodyData(of: request), as: UTF8.self)) }
                    return (RequestHarness.response(status: user.acceptsSends ? 200 : 503), Data(#"{"setlists":[],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
                }
                let (status, body) = RequestHarness.okEmpty(name)
                return (RequestHarness.response(status: status), body)
            }
            let list = await viewModel.createSetlist(name: "Sunday")
            await viewModel.requestDeleteSetlist(list.id)?.value
            // 7's sign-in ends (it ran out): 7's rows are kept out of sight.
            try await viewModel.sessionController.signOut()
            await viewModel.refreshAccountState()
            // 8 signs in and has a list with the very same id.
            user.id = 8
            try await viewModel.sessionController.signIn(token: "t8")
            await viewModel.syncAfterSignIn(interactive: false)
            _ = try await viewModel.offlineStore.editSetlist(owner: .account(8), setlistId: list.id) { _ in .save(Setlist(id: list.id, name: "Eight's list")) }
            await viewModel.refreshAccountState()
            #expect(viewModel.setlists.map(\.name) == ["Eight's list"])
            // 7 comes back: the kept removal is a waiting change again and goes out.
            try await viewModel.sessionController.signOut()
            await viewModel.refreshAccountState()
            user.id = 7
            user.acceptsSends = true
            try await viewModel.sessionController.signIn(token: "t7")
            await viewModel.syncAfterSignIn(interactive: false)
            await viewModel.syncAccount()
            #expect(sentBodies.all.contains { $0.contains(list.id) })
            let rows = try await viewModel.offlineStore.savedSetlistRows(owner: .account(7))
            #expect(rows.allSatisfy { $0.isRemoved })
            #expect(viewModel.setlists.isEmpty)
        }
    }

    @Test("A4: Undo gives back the same content, mark and time, and sends nothing (red if Undo saves a new edit)")
    func undoRestoresAndSendsNothing() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await offlineViewModel(log: log)
            let list = await viewModel.createSetlist(name: "Sunday")
            let before = try #require(try await viewModel.offlineStore.savedSetlistRows(owner: .account(7)).first)
            let sends = log.count("user_setlists_sync")
            await viewModel.requestDeleteSetlist(list.id)?.value
            await viewModel.undoDeleteSetlist(list.id)
            let after = try #require(try await viewModel.offlineStore.savedSetlistRows(owner: .account(7)).first)
            #expect(after.isRemoved == false && after.changeId == before.changeId && after.editedAt == before.editedAt && after.setlist == before.setlist)
            #expect(viewModel.setlists.map(\.id) == [list.id])
            #expect(log.count("user_setlists_sync") == sends)
        }
    }

    @Test("A5: Undo changes nothing after the time ended, or after the owner changed (red if the owner or entry check is dropped)")
    func undoAfterEndChangesNothing() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            viewModel.setlistUndoWindow = .milliseconds(100)
            let first = await viewModel.createSetlist(name: "First")
            await viewModel.requestDeleteSetlist(first.id)?.value
            try await Task.sleep(for: .milliseconds(800))                   // the time ended: the removal is an ordinary waiting change
            await viewModel.undoDeleteSetlist(first.id)
            #expect(try await viewModel.offlineStore.savedSetlistRows(owner: .account(7)).first?.isRemoved == true)
            // The owner on screen changes (the sign-in ends) inside the ten seconds.
            viewModel.setlistUndoWindow = .seconds(10)
            let second = await viewModel.createSetlist(name: "Second")
            await viewModel.requestDeleteSetlist(second.id)?.value
            try await viewModel.sessionController.signOut()
            await viewModel.refreshAccountState()
            #expect(viewModel.pendingSetlistDeletes.isEmpty)
            await viewModel.undoDeleteSetlist(second.id)
            let rows = try await viewModel.offlineStore.savedSetlistRows(owner: .account(7))
            #expect(rows.filter(\.isRemoved).count == 2)
        }
    }

    @Test("A6 (T10): the entry exists straight after the tap, runs started during the save send nothing, then the timer ends by itself and exactly one removal goes (red if the entry is added after the save or never removed)")
    func holdUntilTimeEnds() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await offlineViewModel(log: log)
            viewModel.setlistUndoWindow = .milliseconds(600)
            let list = await viewModel.createSetlist(name: "Sunday")
            let before = log.count("user_setlists_sync")
            let saving = viewModel.requestDeleteSetlist(list.id)
            // No await yet: the entry must already exist, so the worker holds this id back from the first moment.
            #expect(viewModel.pendingSetlistDeletes.map(\.id) == [list.id])
            #expect(viewModel.heldForUndoSetlistIds() == [list.id])
            await viewModel.syncAccount()          // a run started DURING the save
            await saving?.value
            await viewModel.syncAccount()          // and one after it, still inside the offer
            #expect(log.count("user_setlists_sync") == before)
            // The timer ends by itself and sends the removal once.
            for _ in 0..<40 where log.count("user_setlists_sync") == before { try await Task.sleep(for: .milliseconds(100)) }
            #expect(log.count("user_setlists_sync") == before + 1)
            #expect(viewModel.pendingSetlistDeletes.isEmpty)
        }
    }

    @Test("A9 (T9): sign-out begun while an Undo is still saving waits for it: the list is back and no removal is sent (red if sign-out does not wait for the Undo)")
    func signOutWaitsForUndo() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let viewModel = try await offlineViewModel(log: log)
            let bodies = RequestLog()
            MockURLProtocol.requestHandler = { request in
                let name = RequestHarness.action(of: request)
                if name == "user_setlists_sync" { bodies.add(String(decoding: RequestHarness.bodyData(of: request), as: UTF8.self)) }
                let (status, body) = name == "favorites_sync" || name == "user_setlists_sync" || name == "favorites_remove" ? (503, Data()) : RequestHarness.okEmpty(name)
                return (RequestHarness.response(status: status), body)
            }
            let list = await viewModel.createSetlist(name: "Sunday")
            await viewModel.requestDeleteSetlist(list.id)?.value
            let undoing = Task { @MainActor in await viewModel.undoDeleteSetlist(list.id) }
            await Task.yield()
            // The Undo is now saving. It must be tracked, so sign-out can wait for it.
            #expect(viewModel.setlistDeleteSaves.keys.contains(list.id + "#undo"))
            _ = await viewModel.prepareSignOut()
            await undoing.value
            let row = try #require(try await viewModel.offlineStore.savedSetlistRows(owner: .account(7)).first)
            #expect(row.isRemoved == false)
            #expect(!bodies.all.contains { $0.contains("deleted\":[\"\(list.id)\"") })
        }
    }

    @Test("A7: when the store cannot save, the list stays on screen and no Undo is offered (red if a failure is treated as deleted)")
    func failedSaveKeepsList() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            let list = await viewModel.createSetlist(name: "Sunday")
            try await viewModel.offlineStore.closeDatabaseForTesting()
            await viewModel.requestDeleteSetlist(list.id)?.value
            #expect(viewModel.pendingSetlistDeletes.isEmpty)
            #expect(viewModel.setlists.map(\.id) == [list.id])
        }
    }

    @Test("A8: one waiting delete counts as one unsent change (red if the old extra count is left in)")
    func countsOnce() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await offlineViewModel()
            let list = await viewModel.createSetlist(name: "Sunday")
            await viewModel.requestDeleteSetlist(list.id)?.value
            #expect(await viewModel.countUnsentChanges().setlists == 1)
            viewModel.endSetlistUndoOffers()
        }
    }
}
