// IHOpeningPolicy.swift
// iHymns — IHDesign
//
// Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: the rules for WHEN the opening plays, and the two switches in Settings.
//
// DETAILED: D-051 (plays once per cold start; a Settings switch; sound is off unless chosen).
//   * "Show opening" is ON by default; "Opening sound" is OFF by default.
//   * The opening plays at most once for each launch of the app. A second window, coming back from the
//     background or a state restore never plays it again: the first time the gate is asked, it answers
//     for the whole launch.
//   * If the app was launched in the background (no screen to show it on), the answer is "no", and it
//     stays "no" for this launch.
//   * When VoiceOver is running the opening is skipped entirely, for the whole launch (a safe default
//     chosen from the owner's accessibility principles, not a recorded owner decision; it is only a
//     picture, and it would delay a screen-reader user for nothing). Everyone else still gets it.
import Foundation
#if os(macOS)
import AppKit
#elseif os(watchOS)
import WatchKit
#else
import UIKit
#endif

/// The two Settings switches. Their keys are shared by every platform's Settings screen and by the
/// opening itself, so they cannot drift apart.
public enum IHOpeningSettings {
    /// Whether the opening plays at all. On by default.
    public static let showKey = "ihShowOpening"
    /// Whether the opening plays its sound. Off by default.
    public static let soundKey = "ihOpeningSound"
    public static let showDefault = true
    public static let soundDefault = false

    public static func showOpening(defaults: UserDefaults = .standard) -> Bool {
        defaults.object(forKey: showKey) as? Bool ?? showDefault
    }

    public static func openingSound(defaults: UserDefaults = .standard) -> Bool {
        defaults.object(forKey: soundKey) as? Bool ?? soundDefault
    }
}

/// Asks the system whether a screen reader (VoiceOver) is running right now.
public enum IHOpeningAccessibility {
    public static var isVoiceOverRunning: Bool {
        #if os(macOS)
        NSWorkspace.shared.isVoiceOverEnabled
        #elseif os(watchOS)
        WKAccessibilityIsVoiceOverRunning()
        #else
        UIAccessibility.isVoiceOverRunning
        #endif
    }
}

/// Answers "should the opening play now?" once per launch.
@MainActor
public final class IHOpeningGate {
    /// The one gate for this launch of the app.
    public static let shared = IHOpeningGate()

    private var answered = false

    public init() {}

    /// The first call decides for the whole launch; every later call answers `false`.
    /// - Parameters:
    ///   - isEnabled: the "Show opening" switch.
    ///   - isInForeground: false when the app was started in the background.
    ///   - isVoiceOverRunning: true when a screen reader is running; the opening is then skipped.
    public func claim(isEnabled: Bool, isInForeground: Bool, isVoiceOverRunning: Bool = false) -> Bool {
        guard !answered else { return false }
        answered = true
        return isEnabled && isInForeground && !isVoiceOverRunning
    }
}
