// Checks real LAN Remote transport deadlines with disposable loopback peers.
// Copyright © 2026 MWBM Partners. All rights reserved.
import Foundation
import Network
import Testing
@testable import IHLive

@Suite(
    "LAN remote — TLS transport deadlines",
    .enabled(if: ProcessInfo.processInfo.environment["IHYMNS_LAN_LOOPBACK_TESTS"] == "1")
)
struct LANRemoteDeadlineLoopbackTests {
    /// Creates a TCP listener that leaves each accepted socket silent during
    /// TLS negotiation. No identity or credentials are needed.
    private func makeSilentPeer() throws -> (NWListener, AsyncStream<NWConnection>) {
        let parameters = NWParameters.tcp
        parameters.requiredLocalEndpoint = .hostPort(host: "127.0.0.1", port: .any)
        let listener = try NWListener(using: parameters)
        let (connections, continuation) = AsyncStream.makeStream(of: NWConnection.self)
        listener.newConnectionHandler = { connection in
            continuation.yield(connection)
        }
        listener.start(queue: DispatchQueue(label: "ihymns.test.silent-tcp-listener"))
        return (listener, connections)
    }

    /// Records connect completion on a stream so a lost continuation fails
    /// the test within its deadline, including when cancellation is broken.
    private func startAttempt(
        remote: RemoteSessionActor, port: NWEndpoint.Port
    ) -> (Task<Void, Never>, AsyncStream<Result<Void, any Error>>) {
        let (results, continuation) = AsyncStream.makeStream(of: Result<Void, any Error>.self)
        let task = Task {
            defer { continuation.finish() }
            do {
                try await remote.connect(
                    to: .hostPort(host: "127.0.0.1", port: port), expectedFingerprint: "unused", token: nil
                )
                continuation.yield(.success(()))
            } catch {
                continuation.yield(.failure(error))
            }
        }
        return (task, results)
    }

    @Test("A TCP peer that never negotiates TLS is disconnected at the pinned handshake deadline")
    func silentPeerTimesOut() async throws {
        let (listener, connections) = try makeSilentPeer()
        defer { listener.cancel() }
        try await waitForCondition { listener.state == .ready }
        let port = try #require(listener.port)
        var config = RemoteSessionActor.Configuration(kind: .phone)
        config.connectTimeout = .seconds(3)
        let remote = RemoteSessionActor(configuration: config)
        defer { Task { await remote.disconnect() } }

        let (attempt, results) = startAttempt(remote: remote, port: port)
        defer { attempt.cancel() }
        let socket = try await nextLANEvent(connections)
        defer { socket.cancel() }
        socket.start(queue: DispatchQueue(label: "ihymns.test.silent-tcp-socket"))

        let timedOut = RemoteSessionError.transport("TLS handshake timed out")
        let result = try await nextLANEvent(results)
        #expect(throws: timedOut) { try result.get() }
        #expect(await remote.phase == .failed(timedOut))
        #expect(await remote.connectionID == nil)
    }

    @Test("Cancelling a pending handshake releases the socket and the same remote can connect again")
    func cancelledHandshakeDoesNotPoisonNextConnection() async throws {
        let (listener, connections) = try makeSilentPeer()
        defer { listener.cancel() }
        try await waitForCondition { listener.state == .ready }
        let port = try #require(listener.port)
        let remote = RemoteSessionActor(configuration: .init(kind: .phone))
        defer { Task { await remote.disconnect() } }

        let (attempt, results) = startAttempt(remote: remote, port: port)
        defer { attempt.cancel() }
        let socket = try await nextLANEvent(connections)
        defer { socket.cancel() }
        socket.start(queue: DispatchQueue(label: "ihymns.test.cancelled-tcp-socket"))
        attempt.cancel()
        let result = try await nextLANEvent(results)
        #expect(throws: CancellationError.self) { try result.get() }
        #expect(await remote.connectionID == nil)

        let (listenerActor, identity) = try await RemoteControlSessionLoopbackTests().makeListener()
        defer { Task { await listenerActor.stop() } }
        let tvPort = try #require(await listenerActor.boundPort)
        try await remote.connect(
            to: .hostPort(host: "127.0.0.1", port: tvPort), expectedFingerprint: identity.fingerprint, token: nil
        )
        _ = try await waitFor(remote.incomingMessages) {
            if case .pairChallenge = $0.message { return true }
            return false
        }
        #expect(await remote.phase == .awaitingPairing)
    }

    @Test("A client that connects via TCP without TLS cannot hold the TV's unpaired slot")
    func tvDropsSilentHandshake() async throws {
        let identity = try LANRemoteIdentityFactory.generateSelfSigned()
        var config = TVListenerActor.Configuration(
            port: .any, advertiseViaBonjour: false, pairingAuthority: InMemoryLANRemotePairingAuthority()
        )
        config.handshakeTimeout = .seconds(3)
        let listenerActor = TVListenerActor(identity: identity, configuration: config)
        defer { Task { await listenerActor.stop() } }
        try await listenerActor.start()
        try await listenerActor.waitUntilReady()
        let port = try #require(await listenerActor.boundPort)
        let socket = NWConnection(host: "127.0.0.1", port: port, using: .tcp)
        defer { socket.cancel() }
        socket.start(queue: DispatchQueue(label: "ihymns.test.silent-tcp-client"))

        try await waitForCondition { await listenerActor.unpairedConnectionCount == 1 }
        try await waitForCondition { await listenerActor.unpairedConnectionCount == 0 }
        #expect(await listenerActor.pairedConnectionCount == 0)
    }

    @Test("A TLS remote that stops receiving complete IHRP frames closes its socket")
    func remoteReadTimesOut() async throws {
        let (listenerActor, identity) = try await RemoteControlSessionLoopbackTests().makeListener()
        defer { Task { await listenerActor.stop() } }
        let port = try #require(await listenerActor.boundPort)
        var config = RemoteSessionActor.Configuration(kind: .phone)
        config.frameTimeout = .seconds(2)
        let remote = RemoteSessionActor(configuration: config)
        defer { Task { await remote.disconnect() } }
        try await remote.connect(
            to: .hostPort(host: "127.0.0.1", port: port), expectedFingerprint: identity.fingerprint, token: nil
        )
        _ = try await waitFor(remote.incomingMessages) {
            if case .pairChallenge = $0.message { return true }
            return false
        }
        let phase = try await waitFor(remote.phaseUpdates) {
            if case .failed = $0 { return true }
            return false
        }
        #expect(phase == .failed(.transport("IHRP frame read timed out")))
        try await waitForCondition { await listenerActor.unpairedConnectionCount == 0 }
        #expect(await remote.connectionID == nil)
    }

    @Test("pings do not extend the deadline for proving a pairing")
    func pingCannotHoldSlot() async throws {
        let identity = try LANRemoteIdentityFactory.generateSelfSigned()
        var config = TVListenerActor.Configuration(
            port: .any, advertiseViaBonjour: false, pairingAuthority: InMemoryLANRemotePairingAuthority()
        )
        config.authenticationTimeout = .seconds(2)
        let listenerActor = TVListenerActor(identity: identity, configuration: config)
        defer { Task { await listenerActor.stop() } }
        try await listenerActor.start()
        try await listenerActor.waitUntilReady()
        let port = try #require(await listenerActor.boundPort)
        let remote = RemoteSessionActor(configuration: .init(kind: .phone))
        defer { Task { await remote.disconnect() } }
        try await remote.connect(to: .hostPort(host: "127.0.0.1", port: port), expectedFingerprint: identity.fingerprint, token: nil)
        try await waitForCondition { await listenerActor.unpairedConnectionCount == 1 }
        for _ in 0..<5 {
            try await remote.send(.ping)
            try await Task.sleep(for: .milliseconds(200))
        }
        try await waitForCondition { await listenerActor.unpairedConnectionCount == 0 }
        #expect(await listenerActor.pairedConnectionCount == 0)
    }
}

extension TVListenerActor {
    /// Install an expired socket without scheduling its timer. This makes the
    /// post-verification deadline check the only protection in this test.
    fileprivate func checkLateRegistration() async -> Bool {
        let id = UUID()
        let socket = NWConnection(host: "127.0.0.1", port: 1, using: .tcp)
        let state = TVRemoteConnectionState(id: id, connection: socket, deadline: .now - .seconds(1))
        state.pairingPhase = .pairing
        connections[id] = state
        let allowed = mayAuthenticate(state)
        return !allowed && connections[id] == nil
    }
}

extension LANRemoteDeadlineLoopbackTests {
    @Test("an expired connection is rejected even if its timer has not fired")
    func lateVerification() async throws {
        let identity = try LANRemoteIdentityFactory.generateSelfSigned()
        let config = TVListenerActor.Configuration(
            port: .any, advertiseViaBonjour: false, pairingAuthority: InMemoryLANRemotePairingAuthority()
        )
        let listener = TVListenerActor(identity: identity, configuration: config)
        #expect(await listener.checkLateRegistration())
    }
}
