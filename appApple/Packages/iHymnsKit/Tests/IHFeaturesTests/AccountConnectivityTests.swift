// AccountConnectivityTests.swift
// IHFeaturesTests
//
// ELI5: Checks that when the connection comes back, what was waiting is sent without the person doing anything. A
// pretend connection monitor stands in for Apple's, so the test decides when "the connection came back".
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

private final class FakeConnectivityMonitor: ConnectivityMonitoring, @unchecked Sendable {
    private let lock = NSLock()
    private var callback: (@Sendable () -> Void)?
    private(set) var startCount = 0
    func start(onRestored: @escaping @Sendable () -> Void) { lock.lock(); callback = onRestored; startCount += 1; lock.unlock() }
    func stop() { lock.lock(); callback = nil; lock.unlock() }
    func restore() { lock.lock(); let call = callback; lock.unlock(); call?() }
}

@Suite("Account connectivity", .serialized)
struct AccountConnectivityTests {
    @Test("a change made offline is sent when the connection comes back")
    func sendsWhenConnectionReturns() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let online = RequestFlag(false)
            let vm = try await RequestHarness.makeViewModel(handler: { name in
                if name == "favorites_sync" { return online.value ? (200, Data(#"{"favorites":[{"id":"MP-9","tags":[]}]}"#.utf8)) : (503, Data("{}".utf8)) }
                if name == "favorites" { return (200, Data((online.value ? #"{"favorites":[{"id":"MP-9","tags":[]}]}"# : #"{"favorites":[]}"#).utf8)) }
                return RequestHarness.okEmpty(name)
            })
            let monitor = FakeConnectivityMonitor()
            vm.connectivityMonitor = monitor
            vm.startWatchingConnection()
            #expect(monitor.startCount == 1)
            let id = try #require(SongID(rawValue: "MP-9"))
            await vm.toggleFavorite(songId: id, title: "Nine", songbookAbbreviation: "MP", number: 9)
            #expect(await vm.countUnsentChanges().favourites == 1)
            online.value = true
            monitor.restore()
            var left = 1
            for _ in 0..<100 where left != 0 {
                try await Task.sleep(for: .milliseconds(30))
                left = await vm.countUnsentChanges().favourites
            }
            #expect(left == 0)
        }
    }

    @Test("a connection coming back while signed out sends nothing")
    func nothingWhenSignedOut() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let log = RequestLog()
            let vm = try await RequestHarness.makeViewModel(handler: { name in log.add(name); return RequestHarness.okEmpty(name) })
            let monitor = FakeConnectivityMonitor()
            vm.connectivityMonitor = monitor
            vm.startWatchingConnection()
            try await vm.sessionController.signOut()
            await vm.resetLocalUserState()
            try await Task.sleep(for: .milliseconds(200))
            let before = log.all.count
            monitor.restore()
            try await Task.sleep(for: .milliseconds(300))
            #expect(log.all.count == before)
        }
    }
}
