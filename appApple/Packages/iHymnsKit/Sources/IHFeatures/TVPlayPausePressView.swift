// TVPlayPausePressView.swift
// IHFeatures
//
// ELI5: The one little piece of Apple-TV-only code that watches the Play/Pause button and tells a
// quick press from a long hold. Everything on the Project screen sits inside it, so a press that
// nothing else wants reaches it. One press is counted once: quick OR long, never both.
//
// DETAILED: #2339 (D-043 choice 5). It replaces SwiftUI's `.onPlayPauseCommand`, which fires on
// the press only and cannot see a hold. It is a view controller that holds the SwiftUI screen as
// a child, so presses from whatever has focus travel up to it. While the one-time help picture is
// showing, any button only closes the picture (`isHelpShowing`) and does nothing else.
// The timing rules are `PlayPausePressTracker` (tested); this file only connects them to UIKit.
// https://developer.apple.com/documentation/uikit/uiresponder/pressesbegan(_:with:)
import SwiftUI

#if os(tvOS)
import UIKit

struct TVPlayPausePressView<Content: View>: UIViewControllerRepresentable {
    var isEnabled: Bool
    var isHelpShowing: Bool
    var onPress: (PlayPausePress) -> Void
    var onHelpDismiss: () -> Void
    @ViewBuilder var content: Content

    func makeUIViewController(context: Context) -> PressHostController<Content> {
        PressHostController(rootView: content)
    }

    func updateUIViewController(_ controller: PressHostController<Content>, context: Context) {
        controller.host.rootView = content
        controller.isEnabled = isEnabled
        controller.isHelpShowing = isHelpShowing
        controller.onPress = onPress
        controller.onHelpDismiss = onHelpDismiss
    }
}

final class PressHostController<Content: View>: UIViewController {
    let host: UIHostingController<Content>
    var isEnabled = true
    var isHelpShowing = false
    var onPress: (PlayPausePress) -> Void = { _ in }
    var onHelpDismiss: () -> Void = {}
    private var tracker = PlayPausePressTracker()
    private var holdTask: Task<Void, Never>?

    init(rootView: Content) {
        host = UIHostingController(rootView: rootView)
        super.init(nibName: nil, bundle: nil)
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { nil }

    override func viewDidLoad() {
        super.viewDidLoad()
        addChild(host)
        host.view.backgroundColor = .clear
        host.view.translatesAutoresizingMaskIntoConstraints = false
        view.addSubview(host.view)
        NSLayoutConstraint.activate([
            host.view.leadingAnchor.constraint(equalTo: view.leadingAnchor),
            host.view.trailingAnchor.constraint(equalTo: view.trailingAnchor),
            host.view.topAnchor.constraint(equalTo: view.topAnchor),
            host.view.bottomAnchor.constraint(equalTo: view.bottomAnchor)
        ])
        host.didMove(toParent: self)
    }

    override func pressesBegan(_ presses: Set<UIPress>, with event: UIPressesEvent?) {
        if isHelpShowing { return } // swallowed: the help picture closes on release
        guard isEnabled, presses.contains(where: { $0.type == .playPause }) else {
            super.pressesBegan(presses, with: event)
            return
        }
        tracker.down()
        holdTask?.cancel()
        holdTask = Task { [weak self] in
            try? await Task.sleep(for: PlayPausePressTracker.holdDuration)
            guard !Task.isCancelled, let self else { return }
            if let press = tracker.holdElapsed() { onPress(press) }
        }
    }

    override func pressesEnded(_ presses: Set<UIPress>, with event: UIPressesEvent?) {
        if isHelpShowing { onHelpDismiss(); return }
        guard presses.contains(where: { $0.type == .playPause }) else {
            super.pressesEnded(presses, with: event)
            return
        }
        holdTask?.cancel()
        if let press = tracker.up() { onPress(press) }
    }

    override func pressesCancelled(_ presses: Set<UIPress>, with event: UIPressesEvent?) {
        holdTask?.cancel()
        tracker.cancel()
        super.pressesCancelled(presses, with: event)
    }
}
#else
/// Other platforms have no Siri Remote: the content is shown as it is.
struct TVPlayPausePressView<Content: View>: View {
    var isEnabled: Bool
    var isHelpShowing: Bool
    var onPress: (PlayPausePress) -> Void
    var onHelpDismiss: () -> Void
    @ViewBuilder var content: Content

    var body: some View { content }
}
#endif
