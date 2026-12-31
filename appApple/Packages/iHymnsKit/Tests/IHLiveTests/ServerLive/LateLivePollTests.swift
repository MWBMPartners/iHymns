// LateLivePollTests.swift
// IHLiveTests/ServerLive
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: You press Leave while the app is still waiting for the server's answer.
// When the answer arrives, nothing from it may reach the screen.
//
// DETAILED: #2537. Each test holds one reply back with a `HeldReply`, presses
// Leave while the request is on its way, then lets the reply through.
// The poll loop sleeps for a minute here, so the only poll is the one that
// `setScenePhaseActive(true)` sends.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHLive
@testable import IHModels

/// Keeps the mock server from answering the FIRST request for one `action=`
/// until `release()`. Later requests for it are answered at once.
final class HeldReply: @unchecked Sendable {
    private let action: String
    private let gate = DispatchSemaphore(value: 0)
    private let lock = NSLock()
    private var arrived = false

    init(_ action: String) { self.action = action }

    var hasArrived: Bool {
        lock.lock(); defer { lock.unlock() }
        return arrived
    }

    func holdIfMine(_ request: URLRequest) {
        guard ActionResponseQueue.action(from: request) == action else { return }
        lock.lock(); let first = !arrived; arrived = true; lock.unlock()
        guard first else { return }
        // A limit, so a mistake in a test fails it instead of hanging the run.
        _ = gate.wait(timeout: .now() + 5)
    }

    func release() { gate.signal() }
}

@Suite("Live Follow and Service Mode — a poll that answers after Leave")
struct LateLivePollTests {

    private static let joinBody = Data("""
    {"ok":true,"code":"K7M4PQ","followToken":"a1b2c3d4e5f60718293a4b5c6d7e8f90","presenceToken":"a1b2c3d4e5f60718293a4b5c6d7e8f90","hostDisplayName":"Pastor Sam","pollIntervalMs":2500,"currentSongId":"MP-0031","componentIndex":0,"state":null,"revision":1}
    """.utf8)
    private static let changedBody = Data(#"{"changed":true,"currentSongId":"MP-0032","componentIndex":1,"state":null,"revision":2}"#.utf8)

    private func client(queue: ActionResponseQueue, held: [HeldReply]) -> APIClient {
        APIClient(environment: .dev, session: MockURLProtocol.makeSession(handler: { request in
            held.forEach { $0.holdIfMine(request) }
            return queue.handle(request)
        }), bearerToken: "deadbeef")
    }

    private var config: LiveSyncConfiguration {
        LiveSyncConfiguration(sleep: { _ in try await Task.sleep(for: .seconds(60)) })
    }

    private var persistence: LiveSyncPersistence {
        LiveSyncPersistence(defaults: UserDefaults(suiteName: UUID().uuidString)!)
    }

    @Test("Live Follow: a late answer delivers nothing", arguments: [200, 500])
    func liveFollow(status: Int) async throws {
        let queue = ActionResponseQueue()
        queue.enqueue(action: "live_follow_join", body: Self.joinBody)
        queue.enqueue(action: "live_follow_poll", status: status, body: Self.changedBody)
        let poll = HeldReply("live_follow_poll")
        let engine = LiveFollowEngine(apiClient: client(queue: queue, held: [poll]), configuration: config, persistence: persistence)
        let collector = EventCollector<LiveFollowEvent>()
        await collector.start(engine.events)

        _ = try await engine.join(code: "K7M4PQ")
        let polling = Task { await engine.setScenePhaseActive(true) }
        await waitUntil { poll.hasArrived }
        #expect(poll.hasArrived)
        await engine.leaveFollow()
        poll.release()
        await polling.value
        try await Task.sleep(for: .milliseconds(100))

        let received = await collector.received
        #expect(received.last == .followingEnded(.userLeft), "got \(received)")
    }

    @Test("Service Mode: a late answer delivers nothing, even before the server confirms Leave", arguments: [200, 500])
    func serviceMode(status: Int) async throws {
        let queue = ActionResponseQueue()
        queue.enqueue(action: "service_join", body: Self.joinBody)
        queue.enqueue(action: "service_poll", status: status, body: Self.changedBody)
        queue.enqueue(action: "service_leave", body: Data(#"{"ok":true}"#.utf8))
        let poll = HeldReply("service_poll")
        let revoke = HeldReply("service_leave")
        let engine = ServiceModeEngine(
            apiClient: client(queue: queue, held: [poll, revoke]),
            configuration: config,
            deviceIdentity: ServiceDeviceIdentity(defaults: UserDefaults(suiteName: UUID().uuidString)!),
            persistence: persistence
        )
        let collector = EventCollector<ServiceModeEvent>()
        await collector.start(engine.events)

        _ = try await engine.join(code: "ABC123")
        await waitUntil { await collector.received.count >= 2 }
        let afterJoin = await collector.received
        let polling = Task { await engine.setScenePhaseActive(true) }
        await waitUntil { poll.hasArrived }
        #expect(poll.hasArrived)
        let leaving = Task { await engine.leave() }
        await waitUntil { revoke.hasArrived }
        #expect(revoke.hasArrived)
        poll.release()
        await polling.value
        revoke.release()
        await leaving.value
        try await Task.sleep(for: .milliseconds(100))

        let received = await collector.received
        #expect(received == afterJoin + [.left(.userLeft), .presenceChanged], "got \(received)")
    }
}
