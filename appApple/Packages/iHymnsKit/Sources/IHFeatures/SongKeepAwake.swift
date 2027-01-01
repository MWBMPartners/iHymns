// SongKeepAwake.swift
// IHFeatures
//
// ELI5: Keeps the screen from going dark while someone is reading a song, and lets it sleep again as
// soon as they leave the song, put the app away, or sign out.
//
// DETAILED: D-027 (#2380). Uses the app's one shared screen-awake switch (`KeepAwakeLedger`), with one
// owner name per open song screen so two screens never switch each other off. It lets go on
// disappearing, on the app leaving the foreground, and on a sign-out or a change of what this account
// may see (`ihContentScopeDidReset`), the same three rules the Apple TV screens follow
// (`tests/test-apple-tv-idle.js` checks them for every screen that holds the switch).
import IHAppSupport
import IHDesign
import SwiftUI

/// The rules, as plain functions so they are tested without a screen.
enum SongKeepAwakeRules {
    /// Hold the screen awake only with the Settings switch on and the app in the foreground (D-102).
    static func shouldHold(switchOn: Bool, appActive: Bool) -> Bool { switchOn && appActive }

    /// After "what this device may see" changed: a sign-in or a scope change leaves the song on screen,
    /// so the hold is taken again; a sign-out lets the screen sleep (review finding 23).
    /// Only while the song is actually on screen: a song in another tab or under a pushed page must not
    /// take the hold back (review round 2).
    static func holdsAgainAfterReset(reasonRaw: String?, onScreen: Bool) -> Bool {
        onScreen && (reasonRaw == ContentScopeReset.Reason.signedIn.rawValue || reasonRaw == ContentScopeReset.Reason.scopeChanged.rawValue)
    }
}

extension View {
    /// Keeps the screen awake while this view is on screen and the app is in the foreground.
    func keepScreenAwakeWhileOpen() -> some View { modifier(SongKeepAwakeModifier()) }
}

private struct SongKeepAwakeModifier: ViewModifier {
    @State private var owner = "song-" + UUID().uuidString
    @Environment(\.scenePhase) private var scenePhase
    /// D-102: the device-only Settings switch, on by default.
    @AppStorage(IHReadingKeys.keepAwake) private var switchOn = true
    /// True between this song appearing and disappearing.
    @State private var onScreen = false

    func body(content: Content) -> some View {
        content
            // Not `onAppear`/`onDisappear`: they can fire for a song that stays on screen (#2580).
            .onScreenPresence(of: true) { present in
                onScreen = present
                if present { sync() } else { KeepAwakeLedger.shared.release(owner) }
            }
            .onChange(of: scenePhase) { if onScreen { sync() } }
            .onChange(of: switchOn) { if onScreen { sync() } }
            .onReceive(NotificationCenter.default.publisher(for: .ihContentScopeDidReset)) { note in
                KeepAwakeLedger.shared.release(owner)
                if SongKeepAwakeRules.holdsAgainAfterReset(reasonRaw: note.userInfo?[ContentScopeReset.reasonKey] as? String, onScreen: onScreen) { sync() }
            }
    }

    private func sync() {
        if SongKeepAwakeRules.shouldHold(switchOn: switchOn, appActive: scenePhase == .active) {
            KeepAwakeLedger.shared.hold(owner)
        } else {
            KeepAwakeLedger.shared.release(owner)
        }
    }
}
