// IHAccessibility.swift
// IHFeatures
//
// ELI5: Small helpers so every screen speaks up the same way: read a problem
// aloud when it appears, and keep a button's name while it is busy.
//
// DETAILED: #2300 phase A1 (VoiceOver labels and hints on the account, settings,
// favourites, set-list and sign-in screens). One place, so the screens do not
// each write their own version (modularity rule). `AccessibilityNotification
// .Announcement` is the SwiftUI way to have VoiceOver read a message without
// moving focus (iOS, macOS, tvOS, watchOS and visionOS 26 here). Reading order
// is a separate job (#2329) and is not touched.
// https://developer.apple.com/documentation/swiftui/accessibilitynotification
import SwiftUI

extension View {
    /// Has VoiceOver read `message` aloud when it appears or changes. Nothing is said for nil or empty.
    func ihAnnounce(_ message: String?) -> some View {
        onChange(of: message) { _, new in
            if let new, !new.isEmpty { AccessibilityNotification.Announcement(new).post() }
        }
    }

    /// Marks a problem line so VoiceOver says it is a problem, not just more text.
    func ihProblemLabel(_ message: String) -> some View {
        accessibilityLabel("Problem: \(message)")
    }

    /// Keeps a button's name while a spinner replaces its words, and says it is working.
    func ihBusyName(_ title: String, isBusy: Bool) -> some View {
        accessibilityElement(children: .ignore)
            .accessibilityLabel(isBusy ? "\(title), working" : title)
    }
}
