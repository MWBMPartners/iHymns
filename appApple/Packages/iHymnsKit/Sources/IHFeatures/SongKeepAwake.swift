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
import SwiftUI

extension View {
    /// Keeps the screen awake while this view is on screen and the app is in the foreground.
    func keepScreenAwakeWhileOpen() -> some View { modifier(SongKeepAwakeModifier()) }
}

private struct SongKeepAwakeModifier: ViewModifier {
    @State private var owner = "song-" + UUID().uuidString
    @Environment(\.scenePhase) private var scenePhase

    func body(content: Content) -> some View {
        content
            .onAppear { sync() }
            .onDisappear { KeepAwakeLedger.shared.release(owner) }
            .onChange(of: scenePhase) { sync() }
            .onReceive(NotificationCenter.default.publisher(for: .ihContentScopeDidReset)) { _ in
                KeepAwakeLedger.shared.release(owner)
            }
    }

    private func sync() {
        if scenePhase == .active {
            KeepAwakeLedger.shared.hold(owner)
        } else {
            KeepAwakeLedger.shared.release(owner)
        }
    }
}
