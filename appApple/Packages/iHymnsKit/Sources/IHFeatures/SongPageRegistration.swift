// SongPageRegistration.swift
// IHFeatures
//
// ELI5: Every song page (and the Compare page) tells the app "I am open, and my bottom buttons are showing
// (or not)". The app uses that list to lift the now-playing strip above those buttons and to keep the tab
// bar off the page on iPhone.
//
// DETAILED (D-118, D-120, #2403): one entry per page in `AppNavigationState.songPages`, so a page that is
// replaced by another (Next, Previous, a swipe, a pick in the iPad list, a related song and Back) can never
// wipe out the other page's entry. A page inside a sheet does not register (`isInAdaptiveShell` is false
// there, see `ihSheetScope`), because the strip and tab bar belong to the app's own screens.
// https://developer.apple.com/documentation/swiftui/view/onappear(perform:)
#if os(iOS)
import SwiftUI

private struct SongPageRegistration: ViewModifier {
    /// True while this page is drawing its bottom buttons.
    let buttonsShown: Bool
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @Environment(\.isInAdaptiveShell) private var inShell
    @State private var token = UUID()

    func body(content: Content) -> some View {
        content
            .onAppear { if inShell { navigationState?.songPages[token] = buttonsShown } }
            .onDisappear { navigationState?.songPages[token] = nil }
            .onChange(of: buttonsShown) { _, shown in
                // Only a page that is registered updates its entry (a page in a sheet never is).
                if navigationState?.songPages[token] != nil { navigationState?.songPages[token] = shown }
            }
    }
}

extension View {
    /// Adds this page to the open song pages while it is on screen (D-118, D-120).
    func registersAsSongPage(buttonsShown: Bool) -> some View {
        modifier(SongPageRegistration(buttonsShown: buttonsShown))
    }
}
#endif
