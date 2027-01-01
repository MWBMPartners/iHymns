// WindowRegistry.swift
// iHymns (IHFeatures)
//
// ELI5: When the app has more than one window (an iPad, the open iPhone Duo, a Mac), each window must keep
// its own place: one can be on the set list while the other reads a song. This remembers which windows
// exist and which one you used last, and passes Siri / Shortcuts requests to that window.
//
// DETAILED (#2283 step 14, plan 6.4): before this, ONE `AppNavigationState` was built in `IHymnsApp.init()`
// and every window shared it, so two windows moved together. Now each window builds its OWN state
// (`WindowRootView`), and this registry holds the one thing that must stay app-wide: the "mailbox", the
// single `AppNavigationState` registered with `AppDependencyManager` so App Intents (which resolve a
// `@Dependency` of that type) keep working unchanged. An intent writes its request to the mailbox
// (`pendingDeepLink`, or `selectedSection` for the Live tab); `drainMailbox()` moves it to the window used
// most recently. A request that arrives before any window exists (a cold launch from Siri) waits in the
// mailbox and is delivered when the first window registers. The pure routing rule is `route(...)` so it is
// unit-tested without any UI.
import Foundation
import IHAppSupport
import Observation

@MainActor
@Observable
public final class WindowRegistry {

    /// What the mailbox asked for, as plain values (so the rule is testable).
    public struct Request: Equatable, Sendable {
        public var deepLink: DeepLink?
        public var section: RootSection?
        public init(deepLink: DeepLink? = nil, section: RootSection? = nil) {
            self.deepLink = deepLink
            self.section = section
        }
        public var isEmpty: Bool { deepLink == nil && section == nil }
    }

    /// The state App Intents write to. Registered with `AppDependencyManager` in `IHymnsApp.init()`.
    public let mailbox: AppNavigationState

    @ObservationIgnored private var windows: [UUID: AppNavigationState] = [:]
    @ObservationIgnored private var order: [UUID] = []
    @ObservationIgnored public private(set) var activeId: UUID?

    /// Bumped whenever the set of windows or the active window changes, so views can react.
    public private(set) var changeCount = 0

    public init(mailbox: AppNavigationState = AppNavigationState()) {
        self.mailbox = mailbox
    }

    /// How many windows exist.
    public var windowCount: Int { windows.count }

    /// The state of the window used most recently (or the oldest one if none was marked).
    public var activeState: AppNavigationState? {
        if let activeId, let state = windows[activeId] { return state }
        return order.first.flatMap { windows[$0] }
    }

    /// A window appeared. It becomes the active one if it is the first; anything waiting in the mailbox is delivered.
    public func register(id: UUID, state: AppNavigationState) {
        if windows[id] == nil { order.append(id) }
        windows[id] = state
        if activeId == nil { activeId = id }
        changeCount += 1
        drainMailbox()
    }

    /// A window went away. The most recent remaining window takes over as active.
    public func unregister(id: UUID) {
        windows[id] = nil
        order.removeAll { $0 == id }
        if activeId == id { activeId = order.last }
        changeCount += 1
    }

    /// The reader started using this window.
    public func markActive(id: UUID) {
        guard windows[id] != nil, activeId != id else { return }
        activeId = id
        changeCount += 1
        drainMailbox()
    }

    public func isActive(id: UUID) -> Bool { activeId == id }

    /// The pure rule: take what the mailbox holds and what is waiting for. Returns nothing to do when no window exists yet.
    nonisolated static func route(_ request: Request, hasWindow: Bool) -> Request? {
        guard hasWindow, !request.isEmpty else { return nil }
        return request
    }

    /// Moves a waiting request from the mailbox to the active window and empties the mailbox.
    public func drainMailbox() {
        let waiting = Request(
            deepLink: mailbox.pendingDeepLink,
            section: mailbox.selectedSection == .home ? nil : mailbox.selectedSection
        )
        guard let delivered = Self.route(waiting, hasWindow: activeState != nil), let target = activeState else { return }
        if let link = delivered.deepLink {
            mailbox.pendingDeepLink = nil
            target.pendingDeepLink = link
        }
        if let section = delivered.section {
            mailbox.go(to: .home)
            if section == .library { target.libraryShelf = mailbox.libraryShelf }
            target.go(to: section)
        }
    }
}
