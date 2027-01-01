// ShakeSupport.swift
// IHFeatures
//
// ELI5: Hears a shake on iPhone or iPad and, when the rules allow it, shuffles.
//
// DETAILED: #2580, D-082. SwiftUI's own app delegate swallows the motion event (proved on a simulator:
// it never reaches an adaptor delegate), but the event does pass through the window, so `UIWindow`
// hears it here, and hands it on unchanged so the system's own Shake to Undo still works. The window
// used last gathers the facts, asks `ShakeRules`, and asks for a shuffle exactly as the "Random Song"
// menu does. While anything can be undone, or text is being typed, the shake is left alone.
import SwiftUI
#if os(iOS)
import IHAppSupport
import UIKit

extension Notification.Name {
    static let ihDeviceShaken = Notification.Name("ih.deviceShaken")
}

extension UIWindow {
    /// `UIWindow` has no `motionEnded` of its own, so this adds one rather than replacing one.
    open override func motionEnded(_ motion: UIEvent.EventSubtype, with event: UIEvent?) {
        if motion == .motionShake { NotificationCenter.default.post(name: .ihDeviceShaken, object: self) }
        super.motionEnded(motion, with: event)
    }
}

/// Finds whatever has the keyboard, by asking UIKit to send it a message.
@MainActor
private enum FirstResponder {
    static weak var found: UIResponder?

    static func current() -> UIResponder? {
        found = nil
        UIApplication.shared.sendAction(#selector(UIResponder.ihReportFirstResponder), to: nil, from: nil, for: nil)
        return found
    }
}

extension UIResponder {
    @objc fileprivate func ihReportFirstResponder() { FirstResponder.found = self }
}

/// Listens in one window.
struct ShakeToShuffle: ViewModifier {
    let rootViewModel: AppRootViewModel
    let navigationState: AppNavigationState
    let presenter: PhonePresenter?
    let isActiveWindow: () -> Bool
    @State private var lastShake: Date?

    func body(content: Content) -> some View {
        content.onReceive(NotificationCenter.default.publisher(for: .ihDeviceShaken)) { _ in
            guard isActiveWindow(), ShakeRules.allows(facts()) else { return }
            lastShake = Date()
            navigationState.shuffleRequests += 1
        }
    }

    private func facts() -> ShakeFacts {
        let window = UIApplication.shared.connectedScenes
            .compactMap { $0 as? UIWindowScene }
            .filter { $0.activationState == .foregroundActive }
            .flatMap(\.windows)
            .first(where: \.isKeyWindow)
        let responder = FirstResponder.current()
        let presented = window?.rootViewController?.presentedViewController
        let outsideScreen = presenter?.isOn == true || UIApplication.shared.connectedScenes.contains {
            $0.session.role == .windowExternalDisplayNonInteractive
        }
        return ShakeFacts(
            switchOn: IHSettingsStore().shakeToShuffle,
            systemShakeToUndoOn: UIAccessibility.isShakeToUndoEnabled,
            appActive: UIApplication.shared.applicationState == .active,
            editingText: responder is any UITextInput,
            somethingToUndo: (responder?.undoManager ?? window?.undoManager)?.canUndo == true,
            // A search field that is merely open is not a sheet.
            sheetOrAlertOpen: presented != nil && !(presented is UISearchController),
            inSetlistService: !navigationState.shakeBlockers.isEmpty,
            inLiveSession: rootViewModel.liveState != .idle,
            onOutsideScreen: outsideScreen,
            controllingTV: RemoteLinkController.shared.connectedTVName != nil,
            secondsSinceLast: lastShake.map { Date().timeIntervalSince($0) }
        )
    }
}

/// Settings: "Shake to Shuffle", off until the person turns it on.
struct ShakeToShuffleToggle: View {
    @State private var isOn = IHSettingsStore().shakeToShuffle
    @State private var systemAllows = UIAccessibility.isShakeToUndoEnabled

    var body: some View {
        Group {
            Toggle("Shake to Shuffle", isOn: $isOn)
                .disabled(!systemAllows)
                .accessibilityHint("Shaking opens a random song. The Shuffle button always works too.")
            if !systemAllows {
                Text("Shake to Undo is off on this device. Turn it on in the Settings app, under Accessibility, Touch, to use this.")
                    .font(.footnote).foregroundStyle(.secondary)
            }
        }
        .onChange(of: isOn) { _, value in IHSettingsStore().shakeToShuffle = value }
        .onReceive(NotificationCenter.default.publisher(for: UIAccessibility.shakeToUndoDidChangeNotification)) { _ in
            systemAllows = UIAccessibility.isShakeToUndoEnabled
        }
    }
}
#endif

/// Marks a screen where a shake must do nothing (a set-list service).
private struct BlocksShake: ViewModifier {
    let active: Bool
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @State private var token = UUID()

    func body(content: Content) -> some View {
        content
            .onAppear { if active { navigationState?.shakeBlockers.insert(token) } }
            .onDisappear { navigationState?.shakeBlockers.remove(token) }
    }
}

extension View {
    func blocksShake(when active: Bool) -> some View { modifier(BlocksShake(active: active)) }
}
