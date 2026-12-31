// MockURLProtocol.swift
// IHAPITestSupport
//
// ELI5: A pretend network — instead of `APIClient` actually calling the
// real iHymns server, it hands the request to a little Swift closure THIS
// test file controls, and gets back whatever fake (or real, fixture-backed)
// response that closure decides to hand back.
//
// DETAILED: The standard `URLProtocol`-stubbing technique for testing
// `URLSession`-based code without touching the network (Apple's own
// guidance: https://developer.apple.com/documentation/foundation/urlprotocol).
// `requestHandler` is a `nonisolated(unsafe) static var` rather than
// actor-isolated state — `URLProtocol`'s override points
// (`canInit(with:)`/`startLoading()`/...) are plain, non-async, non-actor
// -isolated class/instance methods mandated by the `URLProtocol` API
// itself, so there's no way to route them through an `actor`. Safety here
// comes from EVERY test suite that mutates `requestHandler` marking itself
// `.serialized` (see `IHAPITests/NetworkedAPIClientTests.swift` and
// `IHAuthTests/SessionControllerTests.swift`) — Swift Testing then
// guarantees at most one test in that suite runs at a time, so there is
// never a genuinely concurrent read/write of this static var, only a
// sequential handoff across a `URLSession` queue hop (which itself provides
// the needed memory barrier).
//
// #1398/#1399 UPDATE — originally lived inside `IHAPITests` only. Moved to
// this dedicated, non-test `.target` (mirroring `IHTestFixtures`'s existing
// precedent, `Tests/Fixtures/`) so `IHAuthTests` (`SessionController`'s
// `auth_login`/`auth_logout` tests) and `IHFeaturesTests`
// (`AppRootViewModel`'s catalogue-load tests) can `import IHAPITestSupport`
// and reuse the SAME mock instead of each hand-rolling — or worse,
// copy-pasting — their own. A `.testTarget` cannot itself be depended on by
// another `.testTarget` in SwiftPM, which is exactly why this is a plain
// `.target` under `Tests/` rather than a fourth test target.
import Foundation

public final class MockURLProtocol: URLProtocol {
    /// What to hand back for the next request this protocol intercepts.
    /// Set it, run one `await client.someRead()` call, then reset it to
    /// `nil` in a `defer` — see any test in `NetworkedAPIClientTests.swift`.
    public nonisolated(unsafe) static var requestHandler: (@Sendable (URLRequest) throws -> (HTTPURLResponse, Data))?

    /// Builds a `URLSession` wired to route every request through
    /// `requestHandler` instead of a real socket.
    public static func makeSession() -> URLSession {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [MockURLProtocol.self]
        return URLSession(configuration: configuration)
    }

    /// A session with its OWN handler. Use this where a background loop can leave a request in flight:
    /// a late request from a finished test then still reaches that test's handler, not the next one's.
    public static func makeSession(
        handler: @escaping @Sendable (URLRequest) throws -> (HTTPURLResponse, Data)
    ) -> URLSession {
        let id = UUID().uuidString
        handlersLock.lock()
        handlers[id] = handler
        handlersLock.unlock()
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [MockURLProtocol.self]
        configuration.httpAdditionalHeaders = [sessionHeader: id]
        return URLSession(configuration: configuration)
    }

    private static let sessionHeader = "X-Mock-Session"
    private static let handlersLock = NSLock()
    private nonisolated(unsafe) static var handlers: [String: @Sendable (URLRequest) throws -> (HTTPURLResponse, Data)] = [:]

    private static func handler(for request: URLRequest) -> (@Sendable (URLRequest) throws -> (HTTPURLResponse, Data))? {
        guard let id = request.value(forHTTPHeaderField: sessionHeader) else { return requestHandler }
        handlersLock.lock()
        defer { handlersLock.unlock() }
        return handlers[id]
    }

    override public static func canInit(with request: URLRequest) -> Bool { true }
    override public static func canonicalRequest(for request: URLRequest) -> URLRequest { request }

    override public func startLoading() {
        guard let handler = MockURLProtocol.handler(for: request) else {
            client?.urlProtocol(self, didFailWithError: URLError(.unknown))
            return
        }
        // Each request is answered on its own background thread, so one slow answer never holds up another request.
        nonisolated(unsafe) let me = self
        let pending = request
        DispatchQueue.global().async { me.answer(handler, pending) }
    }

    private func answer(_ handler: @Sendable (URLRequest) throws -> (HTTPURLResponse, Data), _ request: URLRequest) {
        do {
            let (response, data) = try handler(request)
            client?.urlProtocol(self, didReceive: response, cacheStoragePolicy: .notAllowed)
            client?.urlProtocol(self, didLoad: data)
            client?.urlProtocolDidFinishLoading(self)
        } catch {
            client?.urlProtocol(self, didFailWithError: error)
        }
    }

    override public func stopLoading() {
        // No cleanup needed — `requestHandler` is reset by the calling
        // test's own `defer`, not by this protocol instance.
    }
}

/// A small, manually-synchronized mutable counter — used by retry/call-count
/// tests to count how many times the mock transport was hit, without
/// capturing a bare `var` in the `@Sendable requestHandler` closure (which
/// Swift 6 strict concurrency correctly refuses to compile).
public final class LockedCounter: @unchecked Sendable {
    private let lock = NSLock()
    private var value = 0

    public init() {}

    @discardableResult
    public func increment() -> Int {
        lock.lock()
        defer { lock.unlock() }
        value += 1
        return value
    }

    public var current: Int {
        lock.lock()
        defer { lock.unlock() }
        return value
    }
}
