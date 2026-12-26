// AppRootViewModelSetlistSafetyTests.swift
// IHFeaturesTests
//
// ELI5: Checks the set-list safety net: Undo after a delete, Duplicate, "this changed N seconds ago" being
// sent and then forgotten, and "Use this version" saving the current copy FIRST.
//
// DETAILED: #2300 phase A5 (rules #62, #35). Same harness as `AppRootViewModelSetlistsTests` (real view model,
// faked transport only). Request bodies are not asserted here (see that file's NOTE); the exact wire shape is
// proven in `IHAPITests/SetlistAgeSecondsTests.swift`. The ORDER of calls and the end states are what these
// prove.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

final class SetlistActionLog: @unchecked Sendable {
    private let lock = NSLock()
    private var items: [String] = []
    func add(_ item: String) { lock.lock(); items.append(item); lock.unlock() }
    var all: [String] { lock.lock(); defer { lock.unlock() }; return items }
}

extension AppRootViewModelSetlistsTests {
    private func throwawayStamps() -> SetlistEditStampStore {
        // swiftlint:disable:next force_unwrapping
        SetlistEditStampStore(defaults: UserDefaults(suiteName: "ih-setlist-stamps-\(UUID().uuidString)")!)
    }

    private func throwawayState() -> SetlistSyncStateStore {
        // swiftlint:disable:next force_unwrapping
        SetlistSyncStateStore(defaults: UserDefaults(suiteName: "ih-setlist-state-\(UUID().uuidString)")!)
    }

    @Test("Delete hides the set list at once, sends nothing, and Undo puts it back in the same place")
    func undoBringsBackInPlace() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(setlistSyncStateStore: throwawayState(), setlistEditStampStore: throwawayStamps())
            try await signIn(viewModel)
            MockURLProtocol.requestHandler = Self.offlineHandler
            let first = await viewModel.createSetlist(name: "First")
            let second = await viewModel.createSetlist(name: "Second")   // front: [second, first]
            await MainActor.run { viewModel.requestDeleteSetlist(second.id) }
            #expect(await viewModel.setlists.map(\.id) == [first.id])
            #expect(await viewModel.pendingSetlistDeletes.map(\.id) == [second.id])
            // Nothing is named as deleted yet.
            #expect(try await viewModel.offlineStore.pendingDeletedSetlistIds().isEmpty)
            await viewModel.undoDeleteSetlist(second.id)
            #expect(await viewModel.setlists.map(\.id) == [second.id, first.id])
            #expect(await viewModel.pendingSetlistDeletes.isEmpty)
            #expect(try await viewModel.offlineStore.pendingDeletedSetlistIds().isEmpty)
        }
    }

    @Test("Undo saves the restored list again, so it is on the device and queued while sending is held")
    func undoSavesAgain() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(setlistSyncStateStore: throwawayState(), setlistEditStampStore: throwawayStamps())
            try await signIn(viewModel)
            MockURLProtocol.requestHandler = Self.offlineHandler
            let made = await viewModel.createSetlist(name: "Keep me")
            // Something else clears the local copy and the queue while the delete is waiting.
            await MainActor.run { viewModel.requestDeleteSetlist(made.id) }
            try await viewModel.offlineStore.deleteSetlistLocally(made.id)
            try await viewModel.offlineStore.clearAllPendingSetlistOps()
            await viewModel.undoDeleteSetlist(made.id)
            #expect(try await viewModel.offlineStore.allSetlists().map(\.id) == [made.id])
            #expect(try await viewModel.offlineStore.pendingSetlistOps().map(\.setlistId) == [made.id])
        }
    }

    @Test("A sync inside the Undo time does not drop a queued change for the waiting list")
    func syncKeepsHeldListsQueuedChange() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(setlistSyncStateStore: throwawayState(), setlistEditStampStore: throwawayStamps())
            try await signIn(viewModel)
            MockURLProtocol.requestHandler = Self.offlineHandler
            let held = await viewModel.createSetlist(name: "Waiting")     // queued: offline
            let other = await viewModel.createSetlist(name: "Other")
            await MainActor.run { viewModel.requestDeleteSetlist(held.id) }
            MockURLProtocol.requestHandler = { request in
                Self.action(of: request) == "user_setlists_sync"
                    ? (Self.response(status: 200), Data(#"{"setlists":[{"id":"\#(other.id)","name":"Other","songs":[]}],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
                    : Self.offlineHandler(request)
            }
            _ = await viewModel.renameSetlist(other.id, to: "Other 2")      // a successful sync
            let queued = try await viewModel.offlineStore.pendingSetlistOps().map(\.setlistId)
            #expect(queued.contains(held.id))
            MockURLProtocol.requestHandler = Self.offlineHandler
            await viewModel.undoDeleteSetlist(held.id)
            #expect(await viewModel.setlists.map(\.id).contains(held.id))
        }
    }

    @Test("Once the delete is being carried out, Undo is refused and the list stays deleted")
    func undoRefusedWhileCommitting() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(setlistSyncStateStore: throwawayState(), setlistEditStampStore: throwawayStamps())
            try await signIn(viewModel)
            MockURLProtocol.requestHandler = Self.offlineHandler
            let made = await viewModel.createSetlist(name: "Gone")
            await MainActor.run { viewModel.requestDeleteSetlist(made.id) }
            await MainActor.run { viewModel.pendingSetlistDeletes[0].isCommitting = true }   // the delete is under way
            await viewModel.undoDeleteSetlist(made.id)                      // refused
            #expect(await viewModel.setlists.isEmpty)
            #expect(await viewModel.pendingSetlistDeletes.count == 1)
            await viewModel.commitSetlistDelete(made.id)
            #expect(await viewModel.setlists.isEmpty)
            #expect(await viewModel.pendingSetlistDeletes.isEmpty)
            #expect(try await viewModel.offlineStore.pendingDeletedSetlistIds() == [made.id])
        }
    }

    @Test("When the time runs out the delete is carried out and named in the deleted list; a refresh in between does not show it")
    func undoTimeRunsOut() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(setlistSyncStateStore: throwawayState(), setlistEditStampStore: throwawayStamps())
            try await signIn(viewModel)
            MockURLProtocol.requestHandler = Self.offlineHandler
            let made = await viewModel.createSetlist(name: "Doomed")
            await MainActor.run {
                viewModel.setlistUndoWindow = .milliseconds(300)
                viewModel.requestDeleteSetlist(made.id)
            }
            // The server still lists it; a pull during the Undo time must not bring it back on screen.
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists" {
                    return (Self.response(status: 200), Data(#"{"setlists":[{"id":"\#(made.id)","name":"Doomed","songs":[]}]}"#.utf8))
                }
                return Self.offlineHandler(request)
            }
            await viewModel.refreshSetlistsFromServer()
            #expect(await viewModel.setlists.isEmpty)
            MockURLProtocol.requestHandler = Self.offlineHandler
            try await Task.sleep(for: .milliseconds(900))
            #expect(await viewModel.pendingSetlistDeletes.isEmpty)
            #expect(try await viewModel.offlineStore.pendingDeletedSetlistIds() == [made.id])
            #expect(await viewModel.setlists.isEmpty)
        }
    }

    @Test("Signing out first carries out a delete that is still inside its Undo time")
    func signOutCommitsWaitingDeletes() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(setlistSyncStateStore: throwawayState(), setlistEditStampStore: throwawayStamps())
            try await signIn(viewModel)
            MockURLProtocol.requestHandler = Self.offlineHandler
            let made = await viewModel.createSetlist(name: "Leaving")
            await MainActor.run { viewModel.requestDeleteSetlist(made.id) }
            _ = await viewModel.prepareSignOut()
            #expect(await viewModel.pendingSetlistDeletes.isEmpty)
            #expect(try await viewModel.offlineStore.pendingDeletedSetlistIds() == [made.id])
        }
    }

    @Test("Duplicate makes a new list at the front with a copied name and the same songs")
    func duplicateMakesNewList() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(setlistSyncStateStore: throwawayState(), setlistEditStampStore: throwawayStamps())
            try await signIn(viewModel)
            MockURLProtocol.requestHandler = Self.offlineHandler
            let made = await viewModel.createSetlist(name: "Sunday")
            let songId = try #require(SongID(rawValue: "MP-5"))
            await viewModel.addSong(SetlistSongEntry(songId: songId, title: "Five", songbookAbbreviation: "MP", number: 5), to: made.id)
            let copy = try #require(await viewModel.duplicateSetlist(made.id))
            #expect(copy.id != made.id)
            #expect(copy.name == "Copy of Sunday")
            #expect(await viewModel.setlists.first?.id == copy.id)
            #expect(await viewModel.setlists.first { $0.id == copy.id }?.songs.map(\.songId) == [songId])
            #expect(await viewModel.setlists.first { $0.id == made.id }?.songs.count == 1)
            let again = try #require(await viewModel.duplicateSetlist(made.id))
            #expect(again.name == "Copy of Sunday 2")
            #expect(await viewModel.duplicateSetlist("slist-nope") == nil)
        }
    }

    @Test("A local edit leaves a note that is kept while offline and forgotten after a successful sync")
    func editNoteLifecycle() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let stamps = throwawayStamps()
            let viewModel = try await makeViewModel(setlistSyncStateStore: throwawayState(), setlistEditStampStore: stamps)
            try await signIn(viewModel)
            MockURLProtocol.requestHandler = Self.offlineHandler
            let made = await viewModel.createSetlist(name: "Edited")
            #expect(stamps.stamp(for: made.id) != nil)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists_sync" {
                    return (Self.response(status: 200), Data(#"{"setlists":[{"id":"\#(made.id)","name":"Edited","songs":[]}],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
                }
                return (Self.response(status: 200), Data("{}".utf8))
            }
            await viewModel.flushPendingSetlistOps()
            #expect(stamps.stamp(for: made.id) == nil)
        }
    }

    @Test("Use this version saves the current copy FIRST, then restores, then pulls")
    func versionRestoreOrder() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(setlistSyncStateStore: throwawayState(), setlistEditStampStore: throwawayStamps())
            try await signIn(viewModel)
            MockURLProtocol.requestHandler = Self.offlineHandler
            let made = await viewModel.createSetlist(name: "Mine")
            let log = SetlistActionLog()
            MockURLProtocol.requestHandler = { request in
                let action = Self.action(of: request) ?? ""
                log.add(action)
                switch action {
                case "user_setlists_sync":
                    return (Self.response(status: 200), Data(#"{"setlists":[{"id":"\#(made.id)","name":"Mine","songs":[]}],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
                case "setlist_version_restore":
                    return (Self.response(status: 200), Data(#"{"ok":true,"setlist":{"id":"\#(made.id)","name":"Old","songs":[]}}"#.utf8))
                case "user_setlists":
                    return (Self.response(status: 200), Data(#"{"setlists":[{"id":"\#(made.id)","name":"Old","songs":[]}]}"#.utf8))
                default:
                    return (Self.response(status: 200), Data("{}".utf8))
                }
            }
            try await viewModel.useSetlistVersion(setlistId: made.id, versionId: 7)
            let order = log.all.filter { ["user_setlists_sync", "setlist_version_restore", "user_setlists"].contains($0) }
            let syncIndex = try #require(order.firstIndex(of: "user_setlists_sync"))
            let restoreIndex = try #require(order.firstIndex(of: "setlist_version_restore"))
            let pullIndex = try #require(order.lastIndex(of: "user_setlists"))
            #expect(syncIndex < restoreIndex)
            #expect(restoreIndex < pullIndex)
            #expect(await viewModel.setlists.first?.name == "Old")
        }
    }

    @Test("If the current copy cannot be saved first, nothing is restored")
    func versionRestoreRefusedWhenCurrentNotSaved() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel(setlistSyncStateStore: throwawayState(), setlistEditStampStore: throwawayStamps())
            try await signIn(viewModel)
            MockURLProtocol.requestHandler = Self.offlineHandler
            let made = await viewModel.createSetlist(name: "Mine")
            let log = SetlistActionLog()
            MockURLProtocol.requestHandler = { request in
                log.add(Self.action(of: request) ?? "")
                return Self.offlineHandler(request)
            }
            await #expect(throws: SetlistVersionRestoreFailure.currentCopyNotSaved) {
                try await viewModel.useSetlistVersion(setlistId: made.id, versionId: 7)
            }
            #expect(!log.all.contains("setlist_version_restore"))
            #expect(await viewModel.setlists.first?.name == "Mine")
        }
    }
}
