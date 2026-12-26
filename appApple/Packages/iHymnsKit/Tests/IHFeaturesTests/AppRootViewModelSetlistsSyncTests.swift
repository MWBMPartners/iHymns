// AppRootViewModelSetlistsSyncTests.swift
// IHFeaturesTests
//
// ELI5: The other half of the #181 setlists test suite — what happens when
// a sync fails and later succeeds (the offline queue), what sign-out
// forgets, pulling the server's authoritative list, and sharing a setlist
// this device doesn't actually know about. Split out of
// `AppRootViewModelSetlistsTests.swift` purely to stay under the repo's
// LOC-budget tripwire (`Scripts/loc-budget.sh`) — see that file's header for
// the full "why an `extension`, not a second `@Suite`" reasoning and the
// shared harness (`makeViewModel()`/`signIn(_:extraRouting:)`/
// `offlineHandler`/`SetlistsLockedBox`) this file reuses.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

extension AppRootViewModelSetlistsTests {

    // MARK: - Waiting changes

    @Test("A change made while the account cannot be reached stays marked on the device, and a later run sends it")
    func mutationStaysMarkedThenFlushes() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel()

            try await signIn(viewModel)
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists_sync" { return (Self.response(status: 503), Data()) }
                return (Self.response(status: 200), Data("{}".utf8))
            }
            let created = await viewModel.createSetlist(name: "Made Offline")

            // Works instantly even offline: it is on screen and saved on the device, marked as not yet sent.
            #expect(await viewModel.setlists.contains { $0.id == created.id })
            let marked = await viewModel.markedSetlistRows()
            #expect(marked.map(\.id) == [created.id])
            #expect(marked.first?.removed == false)

            let seenFlushRequest = SetlistsLockedBox<URLRequest>()
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists_sync" { seenFlushRequest.set(request) }
                return Self.echoingSetlistsSend(request) ?? (Self.response(status: 200), Data(#"{"favorites":[]}"#.utf8))
            }
            await viewModel.flushPendingSetlistOps()

            #expect(seenFlushRequest.current != nil)
            #expect(await viewModel.markedSetlistRows().isEmpty)
            #expect(await viewModel.setlists.contains { $0.id == created.id })
        }
    }

    @Test("With nothing marked, a run sends no list")
    func flushSendsNothingWhenNothingMarked() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel()
            try await signIn(viewModel)

            let sentLists = LockedCounter()
            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists_sync",
                   let object = try? JSONSerialization.jsonObject(with: RequestHarness.bodyData(of: request)) as? [String: Any],
                   (object["setlists"] as? [Any])?.isEmpty == false { sentLists.increment() }
                return (Self.response(status: 200), Data(#"{"setlists":[]}"#.utf8))
            }
            await viewModel.flushPendingSetlistOps()

            #expect(sentLists.current == 0)
        }
    }

    @Test("createSetlist while signed out saves the list on the device and sends nothing")
    func createSetlistWhileSignedOutStaysOnDevice() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            let viewModel = try await makeViewModel()
            // `requestHandler` deliberately left `nil`: a signed-out create must never attempt a network call.
            let created = await viewModel.createSetlist(name: "Stays Here")
            #expect(await viewModel.setlists.map(\.id) == [created.id])
            let rows = try await viewModel.offlineStore.savedSetlistRows(owner: .device)
            #expect(rows.map(\.setlist.id) == [created.id])
            #expect(rows.allSatisfy { !$0.isMarked })
        }
    }

    // MARK: - Removal

    @Test("A list removed while the account cannot be reached stays as a marked removal, and a later run sends it")
    func deleteStaysMarkedThenFlushes() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel()
            try await signIn(viewModel) { request, _ in Self.echoingSetlistsSend(request) }
            let created = await viewModel.createSetlist(name: "Doomed")
            #expect(await viewModel.markedSetlistRows().isEmpty)

            MockURLProtocol.requestHandler = { request in
                if Self.action(of: request) == "user_setlists_sync" { return (Self.response(status: 503), Data()) }
                return (Self.response(status: 200), Data("{}".utf8))
            }
            await viewModel.deleteSetlist(created.id)
            await viewModel.commitSetlistDelete(created.id)
            let marked = await viewModel.markedSetlistRows()
            #expect(marked.map(\.id) == [created.id])
            #expect(marked.first?.removed == true)

            MockURLProtocol.requestHandler = { request in
                Self.echoingSetlistsSend(request) ?? (Self.response(status: 200), Data(#"{"favorites":[]}"#.utf8))
            }
            await viewModel.flushPendingSetlistOps()
            #expect(await viewModel.markedSetlistRows().isEmpty)
            #expect(await viewModel.storedSetlists().isEmpty)
        }
    }

    // MARK: - Sign-out

    @Test("signOut forgets every locally-cached setlist of the account")
    func signOutClearsLocalSetlists() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel()
            try await signIn(viewModel) { request, _ in Self.echoingSetlistsSend(request) }
            _ = await viewModel.createSetlist(name: "Test")
            #expect(await viewModel.setlists.isEmpty == false)
            let account = try #require(try await viewModel.offlineStore.openAccount())

            MockURLProtocol.requestHandler = { _ in (Self.response(status: 200), Data()) } // auth_logout
            try await viewModel.signOut()

            #expect(await viewModel.setlists.isEmpty)
            #expect(try await viewModel.offlineStore.savedSetlistRows(owner: account.owner).isEmpty)
        }
    }

    // MARK: - Refresh / merge

    @Test("refreshSetlistsFromServer shows the account's lists and saves them on the device")
    func refreshSetlistsFromServerReconciles() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel()
            try await signIn(viewModel)

            MockURLProtocol.requestHandler = { request in
                switch Self.action(of: request) {
                case "user_setlists":
                    return (Self.response(status: 200), Data(#"{"setlists":[{"id":"slist-remote","name":"From Another Device","songs":[]}]}"#.utf8))
                case "favorites":
                    return (Self.response(status: 200), Data(#"{"favorites":[]}"#.utf8))
                default:
                    return (Self.response(status: 200), Data(#"{"setlists":[]}"#.utf8))
                }
            }
            await viewModel.refreshSetlistsFromServer()

            #expect(await viewModel.setlists.map(\.id) == ["slist-remote"])
            #expect(await viewModel.storedSetlists().map(\.id) == ["slist-remote"])
        }
    }

    @Test("shareSetlist(_:) throws SetlistNotFoundLocally for an id this device doesn't know")
    func shareUnknownSetlistThrows() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await makeViewModel()
            try await signIn(viewModel)

            await #expect(throws: SetlistNotFoundLocally.self) {
                _ = try await viewModel.shareSetlist("slist-does-not-exist")
            }
        }
    }
}
