// ScreenPresence.swift
// IHFeatures
//
// ELI5: "Is this page really on the screen?" SwiftUI's own appear and disappear messages can lie on
// iPhone, so this asks the system view underneath whether it is in a window.
//
// DETAILED (#2580): iPhone's collapsed split view can send a new song page `onAppear` and then
// `onDisappear` in the same instant while the page stays on screen, and sometimes no second `onAppear`
// follows (traced on the iOS 27.3 simulator). Anything counted from those two messages (the tab bar
// hidden for a song, the screen kept awake, who answers a shuffle) was then wrong for as long as the
// page showed. A small invisible `UIView` is told by UIKit each time it joins or leaves a window, which
// matches what the reader sees. Two copies of one page can exist for a moment and share their SwiftUI
// state, so the answer is "any copy is in a window". Other platforms have no such fault.
// https://developer.apple.com/documentation/uikit/uiview/didmovetowindow()
import SwiftUI

extension View {
    /// Calls `perform(true)` while this view is on screen and `perform(false)` once it has left.
    /// It may be called again with the same answer (when `value` changes), so `perform` must not
    /// mind that.
    func onScreenPresence<Value: Equatable>(of value: Value, perform: @escaping (Bool) -> Void) -> some View {
        #if os(iOS)
        modifier(ScreenPresence(value: value, perform: perform))
        #else
        onAppear { perform(true) }
            .onDisappear { perform(false) }
            .onChange(of: value) { perform(true) }
        #endif
    }
}

#if os(iOS)
import UIKit

private struct ScreenPresence<Value: Equatable>: ViewModifier {
    let value: Value
    let perform: (Bool) -> Void
    @State private var copies = ScreenCopies()

    func body(content: Content) -> some View {
        content
            .background(ScreenProbe(copies: copies) { perform($0) }.allowsHitTesting(false).accessibilityHidden(true))
            .onChange(of: value) { if !copies.inWindow.isEmpty { perform(true) } }
    }
}

/// Which copies of one page are in a window right now.
@MainActor
private final class ScreenCopies {
    var inWindow: Set<ObjectIdentifier> = []
}

private struct ScreenProbe: UIViewRepresentable {
    let copies: ScreenCopies
    let report: (Bool) -> Void

    func makeUIView(context: Context) -> ProbeView { ProbeView() }

    func updateUIView(_ view: ProbeView, context: Context) {
        view.changed = { [copies, report] view, present in
            if present { copies.inWindow.insert(ObjectIdentifier(view)) } else { copies.inWindow.remove(ObjectIdentifier(view)) }
            report(!copies.inWindow.isEmpty)
        }
        view.announce()
    }

    final class ProbeView: UIView {
        var changed: ((ProbeView, Bool) -> Void)?
        private var told: Bool?

        override func didMoveToWindow() {
            super.didMoveToWindow()
            announce()
        }

        /// Told a moment later: this can be called while SwiftUI is drawing, when state must not change.
        func announce() {
            DispatchQueue.main.async { [self] in
                let present = window != nil
                guard let changed, told != present else { return }
                told = present
                changed(self, present)
            }
        }
    }
}
#endif
