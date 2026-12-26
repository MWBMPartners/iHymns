// AccountSetlistSendTests.swift
// IHFeaturesTests
//
// ELI5: Checks that set lists are sent to the account one request at a time, that a change made while a request
// is out waits for the next one, and that an answer never replaces the device's lists or clears a waiting change
// it did not carry.
//
// DETAILED: #2300. `pushCurrentSetlistsToServer()` runs a chain of sends. These tests use a pretend server that
// answers slowly (or not at all) so several changes overlap one send.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHModels
@testable import IHPersistence

@Suite("Set lists are sent one at a time (#2300)", .serialized)
struct AccountSetlistSendTests {

    private static func entry(_ id: String) throws -> SetlistSongEntry {
        SetlistSongEntry(songId: try #require(SongID(rawValue: id)), title: id, songbookAbbreviation: "MP", number: 1)
    }

    /// Answers every set-list send with the lists it was given, after `delay`, except a send naming `failing`, which times out.
    private static func slowServer(
        online: @escaping @Sendable (URLRequest) throws -> (HTTPURLResponse, Data),
        log: RequestLog,
        delay: TimeInterval,
        failing: String? = nil
    ) -> @Sendable (URLRequest) throws -> (HTTPURLResponse, Data) {
        { request in
            guard RequestHarness.action(of: request) == "user_setlists_sync" else { return try online(request) }
            let body = RequestHarness.bodyData(of: request)
            let object = try JSONSerialization.jsonObject(with: body) as? [String: Any]
            log.add("start")
            Thread.sleep(forTimeInterval: delay)
            log.add("end")
            if let failing, String(decoding: body, as: UTF8.self).contains(failing) { throw URLError(.timedOut) }
            let reply: [String: Any] = ["setlists": object?["setlists"] ?? [], "syncedAt": "2026-12-26 10:00:00"]
            return (RequestHarness.response(status: 200), try JSONSerialization.data(withJSONObject: reply))
        }
    }

    @Test("Three quick Add Songs taps all succeed: all three songs end up on the device and on the account")
    func threeQuickAddsAllKept() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let events = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            let list = try await RequestHarness.localSetlist(viewModel)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = Self.slowServer(online: online, log: events, delay: 0.4)
            let first = try Self.entry("MP-0001"), second = try Self.entry("MP-0002"), third = try Self.entry("MP-0003")
            async let one: Void = viewModel.addSong(first, to: list.id)
            try await Task.sleep(for: .milliseconds(200))
            async let two: Void = viewModel.addSong(second, to: list.id)
            try await Task.sleep(for: .milliseconds(300))
            async let three: Void = viewModel.addSong(third, to: list.id)
            _ = await (one, two, three)
            #expect(viewModel.setlists.first?.songs.map(\.songId.rawValue) == ["MP-0001", "MP-0002", "MP-0003"])
            let stored = try await viewModel.offlineStore.allSetlists()
            #expect(stored.first?.songs.count == 3)
            #expect(try await viewModel.offlineStore.pendingSetlistOps().isEmpty)
            // Only one request is ever out at a time, and the last one carried all three songs.
            let all = events.all
            #expect(zip(all, all.dropFirst()).allSatisfy { $0 != $1 }, "overlapping sends: \(all)")
        }
    }

    @Test("The first send succeeds and the second times out: the second change stays on the device and queued")
    func secondSendFailsKeepsChange() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let events = RequestLog()
            let viewModel = try await RequestHarness.makeViewModel()
            viewModel.syncMonitor.owner.setOwner(7)
            let list = try await RequestHarness.localSetlist(viewModel)
            let online = try #require(MockURLProtocol.requestHandler)
            MockURLProtocol.requestHandler = Self.slowServer(online: online, log: events, delay: 0.4, failing: "MP-0002")
            let first = try Self.entry("MP-0001"), second = try Self.entry("MP-0002")
            async let one: Void = viewModel.addSong(first, to: list.id)
            try await Task.sleep(for: .milliseconds(200))
            async let two: Void = viewModel.addSong(second, to: list.id)
            _ = await (one, two)
            #expect(try await viewModel.offlineStore.pendingSetlistOps().count == 1)
            #expect(viewModel.setlists.first?.songs.map(\.songId.rawValue) == ["MP-0001", "MP-0002"])
            let stored = try await viewModel.offlineStore.allSetlists()
            #expect(stored.first?.songs.map(\.songId.rawValue) == ["MP-0001", "MP-0002"])
        }
    }
}
