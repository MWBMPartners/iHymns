// AccountDeviceItemsTests.swift
// IHFeaturesTests
//
// ELI5: Checks two things about the device's own favourites. "Add to My Account" queues them before it sends them,
// so signing out part-way through counts them as unsent and asks first. And a heart tap made before the app knows who
// is signed in is not sent for whoever signs in next.
//
// DETAILED: #2300. The first test slows the account's reply so sign-out arrives while the send is still out. The second
// slows the "who is signed in" read the same way and signs out (and optionally in again as someone else) meanwhile.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHModels
@testable import IHPersistence

@Suite("Device favourites and unknown owner (#2300)", .serialized)
struct AccountDeviceItemsTests {

    @Test("Add to My Account queues the favourites first: signing out while the send is out asks or keeps them")
    func addToAccountQueuesBeforeSending() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            let song = try #require(SongID(rawValue: "MP-0003"))
            try await viewModel.offlineStore.upsertFavorite(FavoriteSong(songId: song, title: "T", songbookAbbreviation: "MP", number: 3, tags: [], addedAt: Date()))
            viewModel.hasLoadedFavoritesFromCache = false
            await viewModel.loadFavoritesIfNeeded()
            await viewModel.syncAfterSignIn(interactive: true)
            #expect(viewModel.syncMonitor.mergeQuestion != nil)
            viewModel.appStatus = AppStatus(profileSync: true)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = { request in
                if RequestHarness.action(of: request) == "favorites_sync" {
                    Thread.sleep(forTimeInterval: 1.5)
                    throw URLError(.timedOut)
                }
                return try online(request)
            }
            viewModel.submitMergeAnswer(.add)
            try await Task.sleep(for: .milliseconds(250))
            let queued = try await viewModel.offlineStore.pendingFavoriteOps().count
            #expect(queued == 1, "queued while sending: \(queued)")
            var asked = false
            do { try await viewModel.signOut() } catch { asked = true }
            try await Task.sleep(for: .milliseconds(1600))
            let left = try await viewModel.offlineStore.allFavorites().count
            #expect(asked || left == 1, "signed out without asking and favourites left on device: \(left)")
        }
    }

    @Test("Add to My Account removes a song's queued entry after a successful send unless the song changed meanwhile")
    func addToAccountKeepsEntryForSongChangedMeanwhile() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await RequestHarness.makeViewModel()
            let song = try #require(SongID(rawValue: "MP-0003"))
            try await viewModel.offlineStore.upsertFavorite(FavoriteSong(songId: song, title: "T", songbookAbbreviation: "MP", number: 3, tags: [], addedAt: Date()))
            viewModel.hasLoadedFavoritesFromCache = false
            await viewModel.loadFavoritesIfNeeded()
            await viewModel.syncAfterSignIn(interactive: true)
            let online = try #require(MockURLProtocol.requestHandler)
            let sends = RequestLog()
            MockURLProtocol.requestHandler = { request in
                if RequestHarness.action(of: request) == "favorites_sync" {
                    sends.add("send")
                    Thread.sleep(forTimeInterval: 0.6)
                    return (RequestHarness.response(status: 200), Data(#"{"favorites":[]}"#.utf8))
                }
                if RequestHarness.action(of: request) == "favorites_remove" { throw URLError(.timedOut) }
                return try online(request)
            }
            viewModel.submitMergeAnswer(.add)
            try await Task.sleep(for: .milliseconds(250))
            // The person un-hearts the song while the first send is still out; that removal fails and stays queued.
            await viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 3)
            try await Task.sleep(for: .milliseconds(1200))
            let ops = try await viewModel.offlineStore.pendingFavoriteOps()
            #expect(ops.count == 1 && ops.first?.operation == PendingFavoriteOperationKind.remove.rawValue, "queue: \(ops.map(\.operation))")
        }
    }

    @Test("A heart tap waiting on who is signed in is not sent for the next person", arguments: [true, false])
    func heartWaitingOnOwnerIsNotSentForNextPerson(someoneSignsInAfter: Bool) async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let seen = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            viewModel.syncMonitor.setOwnerUnknown(true)
            let online = try #require(MockURLProtocol.requestHandler)
            let first = RequestFlag(true)
            MockURLProtocol.requestHandler = { request in
                let action = RequestHarness.action(of: request)
                if action == "auth_me", first.value { first.value = false; Thread.sleep(forTimeInterval: 1) }
                if action == "favorites_sync" || action == "favorites_remove" {
                    seen.add(request.value(forHTTPHeaderField: "Authorization") ?? "-")
                    return (RequestHarness.response(status: 200), Data(#"{"favorites":[]}"#.utf8))
                }
                return try online(request)
            }
            let song = try #require(SongID(rawValue: "MP-0003"))
            async let tap: Void = viewModel.toggleFavorite(songId: song, title: "T", songbookAbbreviation: "MP", number: 3)
            try await Task.sleep(for: .milliseconds(200))
            try await viewModel.signOut(discardUnsent: true)
            if someoneSignsInAfter { try await viewModel.sessionController.signIn(token: "SECOND") }
            await tap
            #expect(seen.all.isEmpty, "sent with \(seen.all)")
        }
    }
}
