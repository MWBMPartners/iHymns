// ServiceKeepAwake.swift
// IHAppSupport
//
// ELI5: While a church service is running, the screen must not go dark in the
// leader's hand. This small helper turns "stay awake" on when the service
// starts and off when it ends or the app goes to the background.
//
// DETAILED (#2305 phase A1): one tiny type holds the whole rule; the actual
// platform call is INJECTED as `KeepAwakeControlling`, so the rule is testable
// with a fake. The real implementations are `UIKitKeepAwake` (iOS and tvOS:
// `UIApplication.isIdleTimerDisabled`) and `ProcessInfoKeepAwake` (macOS:
// `ProcessInfo.beginActivity(.idleDisplaySleepDisabled)`). watchOS has no
// equivalent and gets a no-op. `begin()` and `end()` are idempotent, so a
// double start or a double stop never leaks an activity or turns it off early.
import Foundation

/// The one platform call: switch "do not sleep the display" on or off.
public protocol KeepAwakeControlling: AnyObject {
    func setKeepAwake(_ enabled: Bool)
}

public final class ServiceKeepAwake {
    private let controller: KeepAwakeControlling
    public private(set) var isActive = false

    public init(controller: KeepAwakeControlling) {
        self.controller = controller
    }

    /// The keep-awake rule wired to this platform's real call (watchOS has none: a no-op).
    public static func forThisPlatform() -> ServiceKeepAwake {
        #if os(iOS) || os(tvOS)
        ServiceKeepAwake(controller: UIKitKeepAwake())
        #elseif os(macOS)
        ServiceKeepAwake(controller: ProcessInfoKeepAwake())
        #else
        ServiceKeepAwake(controller: NoKeepAwake())
        #endif
    }

    /// Service started (or resumed in the foreground): keep the screen on.
    public func begin() {
        guard !isActive else { return }
        isActive = true
        controller.setKeepAwake(true)
    }

    /// Service ended: let the screen sleep again.
    public func end() {
        guard isActive else { return }
        isActive = false
        controller.setKeepAwake(false)
    }

    /// The app is going to the background: always release (the system would
    /// anyway, but a held macOS activity or a stale flag must not survive).
    public func appDidEnterBackground() {
        end()
    }

    /// Back in the foreground. Does NOT restart by itself: the caller calls
    /// `begin()` again only if a service is still running.
    public func appWillEnterForeground(serviceStillRunning: Bool) {
        if serviceStillRunning { begin() }
    }
}

/// Platforms with no way to hold the display awake (watchOS, visionOS).
public final class NoKeepAwake: KeepAwakeControlling {
    public init() {}
    public func setKeepAwake(_ enabled: Bool) {}
}

#if os(iOS) || os(tvOS)
import UIKit

/// iOS and tvOS: `isIdleTimerDisabled` must be set on the main thread.
public final class UIKitKeepAwake: KeepAwakeControlling {
    public init() {}
    public func setKeepAwake(_ enabled: Bool) {
        let apply = { UIApplication.shared.isIdleTimerDisabled = enabled }
        if Thread.isMainThread { apply() } else { DispatchQueue.main.async(execute: apply) }
    }
}
#elseif os(macOS)
/// macOS: hold a `ProcessInfo` activity that stops the display sleeping.
public final class ProcessInfoKeepAwake: KeepAwakeControlling {
    private var token: NSObjectProtocol?
    public init() {}
    public func setKeepAwake(_ enabled: Bool) {
        if enabled, token == nil {
            token = ProcessInfo.processInfo.beginActivity(
                options: [.idleDisplaySleepDisabled, .userInitiated],
                reason: "iHymns service in progress")
        } else if !enabled, let held = token {
            ProcessInfo.processInfo.endActivity(held)
            token = nil
        }
    }
}
#endif
