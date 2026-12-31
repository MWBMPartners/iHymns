// RejoinAndLateAnswerTests.swift
// IHLiveTests/ServerLive
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: A second code that does not work must not stop the session you were
// already in, and an answer about an old session must not end a newer one.
//
// DETAILED: #2555. Poll and heartbeat loops sleep briefly (or for a minute
// where the test needs no loop); `HeldReply` holds one reply back.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHLive
@testable import IHModels

@Suite("Live Follow and Service Mode — failed re-join and late answers")
struct RejoinAndLateAnswerTests {

    private static func followBody(token: String = "a1b2c3d4e5f60718293a4b5c6d7e8f90") -> Data {
        Data("""
        {"ok":true,"code":"K7M4PQ","followToken":"\(token)","presenceToken":"\(token)","hostDisplayName":"Pastor Sam","pollIntervalMs":2500,"currentSongId":"MP-0031","componentIndex":0,"state":null,"revision":1}
        """.utf8)
    }
    private static func createBody(_ code: String) -> Data {
        Data(#"{"ok":true,"code":"\#(code)","revision":0,"sessionId":99}"#.utf8)
    }
    private static let refused = Data(#"{"ok":false,"error":"Not active."}"#.utf8)
    private static let unchanged = Data(#"{"active":true,"changed":false,"revision":1}"#.utf8)
    private static let changed = Data(#"{"active":true,"changed":true,"currentSongId":"MP-0032","componentIndex":1,"state":null,"revision":2}"#.utf8)
    private static let ok = Data(#"{"ok":true}"#.utf8)
    private static let dead = Data(#"{"ok":false}"#.utf8)

    private func client(_ queue: ActionResponseQueue, held: [HeldReply] = []) -> APIClient {
        APIClient(environment: .dev, session: MockURLProtocol.makeSession(handler: { request in
            held.forEach { $0.holdIfMine(request) }
            return queue.handle(request)
        }), bearerToken: "deadbeef")
    }

    /// `looping` false: the loops never wake, so the test sends every request.
    private func config(looping: Bool) -> LiveSyncConfiguration {
        LiveSyncConfiguration(sleep: { _ in
            try await Task.sleep(for: looping ? .milliseconds(5) : .seconds(60))
        })
    }

    private var persistence: LiveSyncPersistence {
        LiveSyncPersistence(defaults: UserDefaults(suiteName: UUID().uuidString)!)
    }

    private func follower(_ queue: ActionResponseQueue, looping: Bool) -> LiveFollowEngine {
        LiveFollowEngine(apiClient: client(queue), configuration: config(looping: looping), persistence: persistence)
    }

    private func service(_ queue: ActionResponseQueue, looping: Bool, held: [HeldReply] = []) -> ServiceModeEngine {
        ServiceModeEngine(
            apiClient: client(queue, held: held),
            configuration: config(looping: looping),
            deviceIdentity: ServiceDeviceIdentity(defaults: UserDefaults(suiteName: UUID().uuidString)!),
            persistence: persistence
        )
    }

    @Test("Live Follow: a second code that fails leaves the first session polling")
    func followRejoinFails() async throws {
        let queue = ActionResponseQueue()
        queue.enqueue(action: "live_follow_join", body: Self.followBody())
        queue.enqueue(action: "live_follow_join", status: 404, body: Self.refused)
        queue.enqueue(action: "live_follow_poll", body: Self.unchanged)
        let engine = follower(queue, looping: true)

        _ = try await engine.join(code: "K7M4PQ")
        await #expect(throws: LiveSyncError.codeNotActive) { _ = try await engine.join(code: "ZZZZZZ") }
        let before = queue.count(of: "live_follow_poll")
        await waitUntil { queue.count(of: "live_follow_poll") >= before + 3 }
        #expect(queue.count(of: "live_follow_poll") >= before + 3)
        await engine.leaveFollow()
    }

    @Test("Service Mode: a second code that fails leaves the first session polling")
    func serviceRejoinFails() async throws {
        let queue = ActionResponseQueue()
        queue.enqueue(action: "service_join", body: Self.followBody())
        queue.enqueue(action: "service_join", status: 404, body: Self.refused)
        queue.enqueue(action: "service_poll", body: Self.unchanged)
        queue.enqueue(action: "service_leave", body: Self.ok)
        let engine = service(queue, looping: true)

        _ = try await engine.join(code: "ABC123")
        await #expect(throws: LiveSyncError.codeNotActive) { _ = try await engine.join(code: "ZZZZZZ") }
        let before = queue.count(of: "service_poll")
        await waitUntil { queue.count(of: "service_poll") >= before + 3 }
        #expect(queue.count(of: "service_poll") >= before + 3)
        await engine.leave()
    }

    @Test("Live Follow hosting: a new code that fails leaves the heartbeat running")
    func goLiveAgainFails() async throws {
        let queue = ActionResponseQueue()
        queue.enqueue(action: "live_follow_create", body: Self.createBody("AAAAAA"))
        queue.enqueue(action: "live_follow_create", status: 500, body: Self.refused)
        queue.enqueue(action: "live_follow_heartbeat", body: Self.ok)
        queue.enqueue(action: "live_follow_leave", body: Self.ok)
        let engine = follower(queue, looping: true)

        _ = try await engine.goLive(songId: nil, componentIndex: nil)
        await #expect(throws: (any Error).self) { _ = try await engine.goLive(songId: nil, componentIndex: nil) }
        let before = queue.count(of: "live_follow_heartbeat")
        await waitUntil { queue.count(of: "live_follow_heartbeat") >= before + 3 }
        #expect(queue.count(of: "live_follow_heartbeat") >= before + 3)
        await engine.endHosting()
    }

    @Test("Service Mode: coming to the front while Leave waits asks for nothing")
    func foregroundDuringLeave() async throws {
        let queue = ActionResponseQueue()
        queue.enqueue(action: "service_join", body: Self.followBody())
        queue.enqueue(action: "service_poll", body: Self.changed)
        queue.enqueue(action: "service_leave", body: Self.ok)
        let revoke = HeldReply("service_leave")
        let engine = service(queue, looping: false, held: [revoke])

        _ = try await engine.join(code: "ABC123")
        let leaving = Task { await engine.leave() }
        await waitUntil { revoke.hasArrived }
        #expect(revoke.hasArrived)
        await engine.setScenePhaseActive(true)
        #expect(queue.count(of: "service_poll") == 0)
        revoke.release()
        await leaving.value
    }

    @Test("Service Mode: joining again while Leave waits is kept")
    func joinDuringLeave() async throws {
        let queue = ActionResponseQueue()
        queue.enqueue(action: "service_join", body: Self.followBody(token: "first"))
        queue.enqueue(action: "service_join", body: Self.followBody(token: "second"))
        queue.enqueue(action: "service_poll", body: Self.unchanged)
        queue.enqueue(action: "service_leave", body: Self.ok)
        let revoke = HeldReply("service_leave")
        let engine = service(queue, looping: false, held: [revoke])
        let collector = EventCollector<ServiceModeEvent>()
        await collector.start(engine.events)

        _ = try await engine.join(code: "ABC123")
        let leaving = Task { await engine.leave() }
        await waitUntil { revoke.hasArrived }
        #expect(revoke.hasArrived)
        _ = try await engine.join(code: "ABC456")
        revoke.release()
        await leaving.value
        try await Task.sleep(for: .milliseconds(100))

        #expect(await engine.phase == .following)
        let received = await collector.received
        #expect(!received.contains(.left(.userLeft)), "got \(received)")
        // The new session polls when the app comes to the front.
        await engine.setScenePhaseActive(true)
        #expect(queue.count(of: "service_poll") == 1)
        await engine.leave()
    }

    @Test("Hosting: a late 'session ended' heartbeat does not end a newer session")
    func lateHeartbeat() async throws {
        let queue = ActionResponseQueue()
        queue.enqueue(action: "live_follow_create", body: Self.createBody("AAAAAA"))
        queue.enqueue(action: "live_follow_create", body: Self.createBody("BBBBBB"))
        queue.enqueue(action: "live_follow_heartbeat", body: Self.dead)
        let beat = HeldReply("live_follow_heartbeat")
        let engine = LiveFollowEngine(apiClient: client(queue, held: [beat]), configuration: config(looping: false), persistence: persistence)

        _ = try await engine.goLive(songId: nil, componentIndex: nil)
        let beating = Task { await engine.performHeartbeat() }
        await waitUntil { beat.hasArrived }
        #expect(beat.hasArrived)
        _ = try await engine.goLive(songId: nil, componentIndex: nil)
        beat.release()
        await beating.value

        #expect(await engine.role == .hosting(code: "BBBBBB"))
    }

    @Test("Hosting: a late broadcast answer does not end or mark a newer session", arguments: [200, 409])
    func lateBroadcast(status: Int) async throws {
        let queue = ActionResponseQueue()
        queue.enqueue(action: "live_follow_create", body: Self.createBody("AAAAAA"))
        queue.enqueue(action: "live_follow_create", body: Self.createBody("BBBBBB"))
        queue.enqueue(action: "live_follow_update", status: status, body: status == 200 ? Data(#"{"ok":true,"revision":1}"#.utf8) : Self.refused)
        let update = HeldReply("live_follow_update")
        let engine = LiveFollowEngine(apiClient: client(queue, held: [update]), configuration: config(looping: false), persistence: persistence)

        _ = try await engine.goLive(songId: nil, componentIndex: nil)
        let sending = Task { await engine.broadcast(songId: "MP-0031", componentIndex: 0) }
        await waitUntil { update.hasArrived }
        #expect(update.hasArrived)
        _ = try await engine.goLive(songId: nil, componentIndex: nil)
        update.release()
        await sending.value

        #expect(await engine.role == .hosting(code: "BBBBBB"))
        #expect(await engine.lastBroadcastKey == nil)
    }

    @Test("Hosting: going live again while End waits is kept")
    func goLiveDuringEnd() async throws {
        let queue = ActionResponseQueue()
        queue.enqueue(action: "live_follow_create", body: Self.createBody("AAAAAA"))
        queue.enqueue(action: "live_follow_create", body: Self.createBody("BBBBBB"))
        queue.enqueue(action: "live_follow_leave", body: Self.ok)
        let leave = HeldReply("live_follow_leave")
        let engine = LiveFollowEngine(apiClient: client(queue, held: [leave]), configuration: config(looping: false), persistence: persistence)

        _ = try await engine.goLive(songId: nil, componentIndex: nil)
        let ending = Task { await engine.endHosting() }
        await waitUntil { leave.hasArrived }
        #expect(leave.hasArrived)
        _ = try await engine.goLive(songId: nil, componentIndex: nil)
        leave.release()
        await ending.value

        #expect(await engine.role == .hosting(code: "BBBBBB"))
    }
}
