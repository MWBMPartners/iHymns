// RemoteSessionActor+Connection.swift
// IHLive/LANRemote
//
// ELI5: The "actually connect to one specific TV, prove it's really that
// TV, and then talk to it" half of the remote-device actor — split from
// `RemoteSessionActor.swift`'s discovery half for the same LOC-budget
// reason `TVListenerActor`'s files are split.
//
// DETAILED: #1420. **Pin-before-trust (task brief; strategy §2.4.3) is the
// WHOLE security model here** — this connection NEVER asks the OS to
// validate the TV's self-signed certificate against the system trust store
// (that would fail outright for a self-signed leaf anyway, per
// `LANRemoteIdentityDER.swift`'s header comment). Instead,
// `sec_protocol_options_set_verify_block` below does the ONE check that
// matters: does the presented certificate's SHA-256 fingerprint match the
// value shown out-of-band (QR/manual code, PR-6)? A match completes the
// handshake; ANY mismatch — including "no expected fingerprint was ever
// set" — rejects it outright, logged `.fault` (task brief: "pin mismatch =
// `.fault`" — the single highest-signal LAN-remote log line this whole
// module writes, on par with "local-network-permission-denied" on the
// discovery side).
import Foundation
import IHLog
import Network
import os
import Security

extension RemoteSessionActor {
    /// Connects to `endpoint`, pinning the TV's certificate against
    /// `expectedFingerprint` and sending `hello` once the transport is up.
    /// Resolves once TLS negotiation (and therefore the pin check) has
    /// succeeded; throws if it fails for any reason (transport error OR a
    /// rejected pin).
    ///
    /// ELI5: "Connect to this specific TV, and don't trust it unless its
    /// fingerprint matches the one I was shown."
    ///
    /// - Parameters:
    ///   - endpoint: Either a Bonjour `.service(...)` result from
    ///     `startDiscovery()`, or an explicit `.hostPort(host:port:)` — the
    ///     task brief's required path for both the CI test suite and
    ///     strategy §2.4.5's "manual connect-by-address" v1 rung.
    ///   - expectedFingerprint: The pinned SHA-256 hex fingerprint, from
    ///     `LANRemoteIdentity.fingerprint` shown out-of-band.
    ///   - token: A previously-paired remote's saved token (fast-path
    ///     reconnect), or `nil` for a brand-new pairing attempt.
    public func connect(to endpoint: NWEndpoint, expectedFingerprint: String, token: String?) async throws {
        disconnect()
        self.expectedFingerprint = expectedFingerprint
        self.pairingToken = token
        setPhase(.connecting)

        let signpostID = IHLog.signposter.makeSignpostID()
        let interval = IHLog.signposter.beginInterval("lan.connect", id: signpostID)

        let id = UUID()
        let rejectedPin = OSAllocatedUnfairLock(initialState: false)
        let tlsOptions = NWProtocolTLS.Options()
        sec_protocol_options_set_min_tls_protocol_version(tlsOptions.securityProtocolOptions, .TLSv13)
        sec_protocol_options_set_verify_block(tlsOptions.securityProtocolOptions, { [weak self, expectedFingerprint] _, trustRef, complete in
            let presented = Self.certificateFingerprint(from: trustRef)
            let matches = presented != nil && presented == expectedFingerprint
            if matches {
                IHLog.remote.notice(
                    "lanremote.pin ok fingerprint=\(expectedFingerprint, privacy: .public)"
                )
            } else {
                // The single highest-signal line this file writes — see
                // this file's header comment.
                IHLog.remote.fault(
                    "lanremote.pin mismatch expected=\(expectedFingerprint, privacy: .public) presented=\(presented ?? "none", privacy: .public)"
                )
            }
            if !matches { rejectedPin.withLock { $0 = true } }
            complete(matches)
            // Network.framework can stay in .waiting after verify rejects the peer.
            if !matches {
                Task { await self?.failConnection(id: id, error: .pinMismatch) }
            }
        }, networkQueue)

        let parameters = NWParameters(tls: tlsOptions, tcp: .init())
        let conn = NWConnection(to: endpoint, using: parameters)
        do {
            try await startTLSConnection(conn, id: id, timeout: configuration.connectTimeout) {
                rejectedPin.withLock { $0 } ? .pinMismatch : nil
            }
            try startExchangingFrames(id: id)
            IHLog.signposter.endInterval("lan.connect", interval, "ok")
        } catch {
            IHLog.signposter.endInterval("lan.connect", interval, "failed")
            throw error
        }
    }

    /// Sends a message. Fails fast with `.notConnected` if the transport
    /// isn't up — this actor never silently queues a send for later (a
    /// "reconnect and replay pending commands" policy is PR-7's UI-layer
    /// concern, not this transport actor's).
    public func send(_ message: IHRPMessage) throws {
        guard let connection, phase.isConnected else { throw RemoteSessionError.notConnected }
        // T0 (#2332): never send a newer message to a TV that has not announced it.
        if let needed = message.requiredFeature, !IHRPFeatures.peerSupports(tvFeatures, needed) {
            throw RemoteSessionError.unsupportedByTV
        }
        outgoingSeq += 1
        let frame = IHRPFrame(seq: outgoingSeq, timestamp: configuration.clock.now(), message: message)

        let payload: Data
        let framed: Data
        do {
            payload = try JSONEncoder().encode(frame)
            framed = try IHRPFramer.encode(payload)
        } catch {
            throw RemoteSessionError.encodingFailed
        }

        connection.send(content: framed, completion: .contentProcessed { error in
            if let error {
                IHLog.remote.error("lanremote.send failed error=\(String(describing: error), privacy: .public)")
            }
        })
        IHLog.remote.debug("lanremote.send type=\(message.caseName, privacy: .public)")
    }

    /// Waits for one TLS connection to become ready. A connection that stays
    /// in .waiting can retry within the same deadline. Cancellation and late
    /// callbacks are scoped to this attempt.
    func startTLSConnection(
        _ conn: NWConnection, id: UUID, timeout: Duration,
        verificationFailure: @escaping @Sendable () -> RemoteSessionError? = { nil }
    ) async throws {
        connection = conn
        connectionID = id
        conn.stateUpdateHandler = { [weak self] state in
            Task { await self?.onConnectionStateChanged(id: id, state: state, verificationFailure: verificationFailure) }
        }

        let deadline = ContinuousClock.now + timeout
        let timer = Task { [weak self] in
            do { try await ContinuousClock().sleep(until: deadline) } catch { return }
            await self?.expireHandshake(id: id, verificationFailure: verificationFailure)
        }
        defer { timer.cancel() }

        try await withTaskCancellationHandler {
            try await withCheckedThrowingContinuation { (continuation: CheckedContinuation<Void, Error>) in
                pendingConnectContinuation = continuation
                conn.start(queue: networkQueue)
            }
        } onCancel: { [weak self] in
            Task { await self?.cancelConnect(id: id) }
        }
    }

    /// Starts IHRP only after TLS verification has succeeded on this attempt.
    func startExchangingFrames(id: UUID) throws {
        if Task.isCancelled {
            cancelConnect(id: id)
            throw CancellationError()
        }
        guard connectionID == id, phase.isConnected else { throw RemoteSessionError.notConnected }
        do {
            tvFeatures = nil
            try send(.hello(token: pairingToken, kind: configuration.kind, capabilities: IHRPFeatures.announced))
        } catch let error as RemoteSessionError {
            failConnection(id: id, error: error)
            throw error
        } catch {
            failConnection(id: id, error: .encodingFailed)
            throw error
        }
        armFrameDeadline(id: id)
        scheduleReceive(id: id)
    }

    /// Resolves a handshake that has yet to become ready.
    private func expireHandshake(id: UUID, verificationFailure: @Sendable () -> RemoteSessionError?) {
        guard !Task.isCancelled, connectionID == id, pendingConnectContinuation != nil else { return }
        failConnection(id: id, error: verificationFailure() ?? .transport("TLS handshake timed out"))
    }

    /// Closes only the attempt whose caller was cancelled.
    private func cancelConnect(id: UUID) {
        guard connectionID == id else { return }
        closeConnection(error: CancellationError())
        setPhase(.failed(.transport("TLS connection cancelled")))
    }

    /// Closes the current connection (if any) and returns to .idle.
    public func disconnect() {
        closeConnection(error: RemoteSessionError.notConnected)
        setPhase(.idle)
    }

    /// Releases socket and read state before resuming any handshake waiter.
    private func closeConnection(error: any Error) {
        connectionID = nil
        frameDeadlineTask?.cancel()
        frameDeadlineTask = nil
        connection?.stateUpdateHandler = nil
        connection?.cancel()
        connection = nil
        decoder = IHRPFrameDecoder()
        resolvedRemoteAddress = nil

        let continuation = pendingConnectContinuation
        pendingConnectContinuation = nil
        continuation?.resume(throwing: error)
    }

    /// Drops the current transport and publishes one terminal failure.
    private func failConnection(id: UUID, error: RemoteSessionError) {
        guard connectionID == id else { return }
        closeConnection(error: error)
        setPhase(.failed(error))
    }

    /// Handles Network.framework states belonging to the current socket only.
    private func onConnectionStateChanged(
        id: UUID, state: NWConnection.State, verificationFailure: @Sendable () -> RemoteSessionError?
    ) {
        guard connectionID == id else { return }
        switch state {
        case .ready:
            guard let continuation = pendingConnectContinuation else { return }
            resolvedRemoteAddress = Self.resolvedAddress(from: connection)
            setPhase(.awaitingPairing)
            pendingConnectContinuation = nil
            continuation.resume()
        case .waiting(let error):
            if let rejection = verificationFailure() {
                failConnection(id: id, error: rejection)
            } else if pendingConnectContinuation == nil, case .waiting = connection?.state {
                failConnection(id: id, error: .transport(String(describing: error)))
            }
        case .failed(let error):
            failConnection(id: id, error: verificationFailure() ?? .transport(String(describing: error)))
        case .cancelled:
            failConnection(id: id, error: verificationFailure() ?? .transport("TLS connection cancelled"))
        default:
            break
        }
    }

    /// Bounds the time to the next complete frame. Partial reads cannot
    /// extend this deadline.
    private func armFrameDeadline(id: UUID) {
        frameDeadlineTask?.cancel()
        let deadline = ContinuousClock.now + configuration.frameTimeout
        frameDeadlineTask = Task { [weak self] in
            do { try await ContinuousClock().sleep(until: deadline) } catch { return }
            await self?.expireFrameRead(id: id)
        }
    }

    /// Ignores a timer cancelled while waiting to re-enter the actor.
    private func expireFrameRead(id: UUID) {
        guard !Task.isCancelled else { return }
        failConnection(id: id, error: .transport("IHRP frame read timed out"))
    }

    /// Schedules a read on the current connection.
    private func scheduleReceive(id: UUID) {
        guard connectionID == id, let connection else { return }
        connection.receive(minimumIncompleteLength: 1, maximumLength: 65_536) { [weak self] data, _, isComplete, error in
            Task { await self?.onReceive(id: id, data: data, isComplete: isComplete, error: error) }
        }
    }

    private func onReceive(id: UUID, data: Data?, isComplete: Bool, error: NWError?) {
        guard connectionID == id else { return }

        if let error {
            failConnection(id: id, error: .transport(String(describing: error)))
            return
        }

        if let data, !data.isEmpty {
            let frames: [Data]
            do {
                frames = try decoder.feed(data)
            } catch IHRPFramerError.frameTooLarge(let declared, let cap) {
                IHLog.remote.fault("lanremote.frame oversize declared=\(declared, privacy: .public) cap=\(cap, privacy: .public)")
                failConnection(id: id, error: .transport("Invalid IHRP framing"))
                return
            } catch {
                failConnection(id: id, error: .transport("Invalid IHRP framing"))
                return
            }

            if !frames.isEmpty { armFrameDeadline(id: id) }
            for frameData in frames {
                handleIncomingFrameData(id: id, frameData)
                guard connectionID == id else { return }
            }
        }

        if isComplete {
            failConnection(id: id, error: .transport("Peer closed the connection"))
            return
        }

        scheduleReceive(id: id)
    }

    private func handleIncomingFrameData(id: UUID, _ data: Data) {
        let frame: IHRPFrame
        do {
            frame = try JSONDecoder().decode(IHRPFrame.self, from: data)
        } catch {
            IHLog.remote.error("lanremote.recv malformed-frame")
            failConnection(id: id, error: .transport("Malformed IHRP frame"))
            return
        }

        IHLog.remote.debug("lanremote.recv type=\(frame.message.caseName, privacy: .public)")
        messageContinuation.yield(frame)

        switch frame.message {
        case .capabilities(let capabilities):
            tvFeatures = IHRPFeatures.parse(capabilities.features)
            setPhase(.controlling(capabilities.currentState))
        case .state(let state):
            setPhase(.controlling(state))
        case .pairSuccess(let token):
            // #1421 — the ceremony's freshly-minted raw token; PR-7
            // persists `currentPairingToken` (Keychain, `synchronizable:
            // false`) the moment it observes this. `.capabilities` always
            // follows on the SAME connection (`promoteToPaired`'s send
            // order, `TVListenerActor+Pairing.swift`), so `.controlling`
            // still gets set by that frame arriving next — this case never
            // needs to touch `phase` itself.
            pairingToken = token
        case .error(let code, _):
            if code == .unauthorized {
                failConnection(id: id, error: .transport("Unauthorized IHRP message"))
            }
        default:
            break
        }
    }

    /// Extracts the presented leaf certificate's SHA-256 hex fingerprint
    /// from a TLS verify block's `sec_trust_t` — `nil` if the peer somehow
    /// presented no certificate at all (also treated as a mismatch by the
    /// caller above).
    static func certificateFingerprint(from trustRef: sec_trust_t) -> String? {
        let trust = sec_trust_copy_ref(trustRef).takeRetainedValue()
        guard let chain = SecTrustCopyCertificateChain(trust) as? [SecCertificate], let leaf = chain.first else {
            return nil
        }
        let der = SecCertificateCopyData(leaf) as Data
        return LANRemoteFingerprint.sha256Hex(der)
    }

    /// #1422 (spec §2) — additive helper for `resolvedRemoteAddress`'s
    /// capture above: `NWConnection.currentPath?.remoteEndpoint` reports the
    /// endpoint actually in use, which is a resolved `.hostPort` for a live
    /// connection (as opposed to whatever `NWEndpoint` — a Bonjour
    /// `.service`, say — was originally dialled). `nil` for anything else
    /// (no connection, no current path, or a path shape this isn't).
    static func resolvedAddress(from connection: NWConnection?) -> LANRemoteResolvedAddress? {
        guard case .hostPort(let host, let port) = connection?.currentPath?.remoteEndpoint else { return nil }
        return LANRemoteResolvedAddress(host: "\(host)", port: port.rawValue)
    }
}
