// WindowRegistryTests.swift
// IHFeaturesTests
//
// ELI5: Proves two windows keep separate places, that Siri / Shortcuts requests reach the window used
// last, and that a request made before any window exists is not lost (#2283 step 14).
import Foundation
import Testing
@testable import IHAppSupport
@testable import IHFeatures
@testable import IHModels

@Suite("WindowRegistry (#2283 step 14)")
@MainActor
struct WindowRegistryTests {

    private func twoWindows() -> (WindowRegistry, UUID, AppNavigationState, UUID, AppNavigationState) {
        let registry = WindowRegistry()
        let (a, b) = (UUID(), UUID())
        let (sa, sb) = (AppNavigationState(), AppNavigationState())
        registry.register(id: a, state: sa)
        registry.register(id: b, state: sb)
        return (registry, a, sa, b, sb)
    }

    @Test("each window has its own place: moving one leaves the other alone")
    func windowsAreIndependent() throws {
        let (_, _, sa, _, sb) = twoWindows()
        let id = try #require(SongID(rawValue: "MP-0001"))
        sa.show(.song(id), in: .search)
        sa.setSpread(true, in: .search)
        #expect(sa.selection[.search] == .song(id))
        #expect(sb.selection[.search] == nil)
        #expect(sb.selectedSection == .home)
        #expect(!sb.isSpread(in: .search))
    }

    @Test("the first window is active; marking another makes it active")
    func activeTracking() {
        let (registry, a, _, b, _) = twoWindows()
        #expect(registry.isActive(id: a))
        registry.markActive(id: b)
        #expect(registry.isActive(id: b))
        #expect(!registry.isActive(id: a))
    }

    @Test("a deep link written to the mailbox goes to the active window only, and the mailbox empties")
    func mailboxGoesToActiveWindow() throws {
        let (registry, a, sa, b, sb) = twoWindows()
        registry.markActive(id: b)
        let id = try #require(SongID(rawValue: "MP-0007"))
        registry.mailbox.pendingDeepLink = .song(id)
        registry.drainMailbox()
        #expect(sb.pendingDeepLink == .song(id))
        #expect(sa.pendingDeepLink == nil)
        #expect(registry.mailbox.pendingDeepLink == nil)
        _ = a
    }

    @Test("an intent that asks for the Live tab changes the active window's tab, not the others")
    func mailboxSection() {
        let (registry, _, sa, b, sb) = twoWindows()
        registry.markActive(id: b)
        registry.mailbox.selectedSection = .live
        registry.drainMailbox()
        #expect(sb.selectedSection == .live)
        #expect(sa.selectedSection == .home)
        #expect(registry.mailbox.selectedSection == .home)
    }

    @Test("a request that arrives before any window exists waits and is delivered to the first window")
    func requestWaitsForFirstWindow() throws {
        let registry = WindowRegistry()
        let id = try #require(SongID(rawValue: "MP-0003"))
        registry.mailbox.pendingDeepLink = .song(id)
        registry.drainMailbox()
        #expect(registry.mailbox.pendingDeepLink == .song(id))
        let state = AppNavigationState()
        registry.register(id: UUID(), state: state)
        #expect(state.pendingDeepLink == .song(id))
        #expect(registry.mailbox.pendingDeepLink == nil)
    }

    @Test("closing the active window hands activity to a remaining one; closing all leaves requests waiting")
    func unregister() throws {
        let (registry, a, sa, b, _) = twoWindows()
        registry.markActive(id: b)
        registry.unregister(id: b)
        #expect(registry.isActive(id: a))
        #expect(registry.activeState === sa)
        registry.unregister(id: a)
        #expect(registry.activeState == nil)
        #expect(registry.windowCount == 0)
        let id = try #require(SongID(rawValue: "MP-0009"))
        registry.mailbox.pendingDeepLink = .song(id)
        registry.drainMailbox()
        #expect(registry.mailbox.pendingDeepLink == .song(id))
    }

    @Test("the pure routing rule: nothing to do without a window or without a request")
    func routeRule() {
        #expect(WindowRegistry.route(.init(section: .live), hasWindow: false) == nil)
        #expect(WindowRegistry.route(.init(), hasWindow: true) == nil)
        #expect(WindowRegistry.route(.init(section: .live), hasWindow: true) == .init(section: .live))
    }
}
