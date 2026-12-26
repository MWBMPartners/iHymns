// ConnectivityMonitor.swift
// IHLive
//
// ELI5: Tells the app when the device's internet connection comes back, so changes that could not be sent while
// offline are sent without the person having to do anything.
//
// DETAILED: #2300 follow-up (S3). A small protocol (`ConnectivityMonitoring`) so a test can use a pretend monitor, and one
// real implementation built on Apple's Network framework (`NWPathMonitor`,
// https://developer.apple.com/documentation/network/nwpathmonitor), which is available on iOS 12, macOS 10.14, tvOS 12,
// watchOS 6 and visionOS 1 and later; every platform this package supports is at or above those versions. The monitor
// reports only a change from "no usable connection" to "usable connection". The first report after `start` only records
// the starting state and never calls back, so launching with a connection does not trigger anything by itself. Where the
// Network framework cannot be imported, the monitor does nothing.
import Foundation
#if canImport(Network)
import Network
#endif

/// Calls back each time the connection changes from unusable to usable.
public protocol ConnectivityMonitoring: Sendable {
    /// Starts watching. `onRestored` is called each time the connection comes back. Calling `start` again replaces the callback.
    func start(onRestored: @escaping @Sendable () -> Void)
    /// Stops watching.
    func stop()
}

/// Decides when a stream of "usable or not" reports means the connection came back. The first report only records the
/// starting state.
public struct ConnectivityEdge: Sendable, Equatable {
    private var wasUsable: Bool?

    public init() {}

    /// Feeds one report. Returns true when it is a change from unusable to usable.
    public mutating func update(usable: Bool) -> Bool {
        defer { wasUsable = usable }
        return usable && wasUsable == false
    }
}

/// Holds the edge state for the one queue that delivers path updates.
private final class EdgeBox: @unchecked Sendable {
    var edge = ConnectivityEdge()
}

/// The real monitor, built on `NWPathMonitor`.
public final class NetworkPathConnectivityMonitor: ConnectivityMonitoring, @unchecked Sendable {
    private let lock = NSLock()
    #if canImport(Network)
    private var monitor: NWPathMonitor?
    #endif
    private let queue = DispatchQueue(label: "app.ihymns.connectivity")

    public init() {}

    public func start(onRestored: @escaping @Sendable () -> Void) {
        #if canImport(Network)
        stop()
        let path = NWPathMonitor()
        // Touched only from `queue`, where every path update is delivered.
        let box = EdgeBox()
        path.pathUpdateHandler = { update in
            if box.edge.update(usable: update.status == .satisfied) { onRestored() }
        }
        lock.lock()
        monitor = path
        lock.unlock()
        path.start(queue: queue)
        #endif
    }

    public func stop() {
        #if canImport(Network)
        lock.lock()
        let current = monitor
        monitor = nil
        lock.unlock()
        current?.cancel()
        #endif
    }
}
