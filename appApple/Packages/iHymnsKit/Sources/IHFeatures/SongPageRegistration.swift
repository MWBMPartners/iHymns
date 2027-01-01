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
// #2580: what counts as "open" comes from `onScreenPresence`, not `onAppear`/`onDisappear`, which can
// fire for a page that stays on screen (see `ScreenPresence.swift`).
#if os(iOS)
import SwiftUI

private struct SongPageRegistration: ViewModifier {
    /// True while this page is drawing its bottom buttons.
    let buttonsShown: Bool
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @Environment(\.isInAdaptiveShell) private var inShell
    @Environment(\.hostSection) private var section
    @State private var token = UUID()

    func body(content: Content) -> some View {
        content
            .onScreenPresence(of: buttonsShown) { present in
                // A page in a sheet is never counted. Only a real change is written, so nothing redraws twice.
                let entry = present && inShell ? buttonsShown : nil
                guard navigationState?.songPages[token] != entry else { return }
                navigationState?.songPageSections[token] = entry == nil ? nil : section
                navigationState?.songPages[token] = entry
            }
    }
}

/// The section whose tab holds this screen (set once per tab by the shell), so a page in a tab that is not showing is
/// never counted (D-125).
private struct HostSectionKey: EnvironmentKey { static let defaultValue: RootSection? = nil }
extension EnvironmentValues {
    var hostSection: RootSection? {
        get { self[HostSectionKey.self] }
        set { self[HostSectionKey.self] = newValue }
    }
}

/// A set-list bar (previous, list, next) tells the shell how tall it is so the strip sits above it (D-125).
private struct BottomBarRegistration: ViewModifier {
    let height: CGFloat
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @Environment(\.isInAdaptiveShell) private var inShell
    @Environment(\.hostSection) private var section
    @State private var token = UUID()

    func body(content: Content) -> some View {
        content
            .onAppear { if inShell { navigationState?.songPageSections[token] = section; navigationState?.pageBottomBars[token] = height } }
            .onChange(of: height) { _, new in if navigationState?.pageBottomBars[token] != nil { navigationState?.pageBottomBars[token] = new } }
            .onDisappear { navigationState?.pageBottomBars[token] = nil; navigationState?.songPageSections[token] = nil }
    }
}

extension View {
    /// Tells the shell this bar sits at the bottom of the page with this measured height (D-125).
    func registersBottomBar(height: CGFloat) -> some View { modifier(BottomBarRegistration(height: height)) }

    /// Adds this page to the open song pages while it is on screen (D-118, D-120).
    func registersAsSongPage(buttonsShown: Bool) -> some View {
        modifier(SongPageRegistration(buttonsShown: buttonsShown))
    }
}
#endif
