// StripBottomMargin.swift
// IHFeatures
//
// ELI5: A page that scrolls leaves a little empty room at its end, as tall as the now-playing strip, so the last
// thing on the page can be scrolled clear of the strip. Only pages inside the app's own screens have a strip.
//
// DETAILED (D-120, D-125, #2403): the room is `AppNavigationState.bottomStripHeight`, applied only when the page is
// in the adaptive shell (a page in a sheet has no strip below it). Song, Compare and the companion pages share it.
// https://developer.apple.com/documentation/swiftui/view/contentmargins(_:_:for:)
import SwiftUI

private struct StripBottomMargin: ViewModifier {
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @Environment(\.isInAdaptiveShell) private var inShell

    func body(content: Content) -> some View {
        content.contentMargins(.bottom, inShell ? (navigationState?.bottomStripHeight ?? 0) : 0, for: .scrollContent)
    }
}

extension View {
    /// Leaves room at the end of a scroll view for the now-playing strip (only inside the app's own screens).
    func stripBottomMargin() -> some View { modifier(StripBottomMargin()) }
}
