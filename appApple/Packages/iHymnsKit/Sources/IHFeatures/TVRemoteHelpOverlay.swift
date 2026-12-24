// TVRemoteHelpOverlay.swift
// IHFeatures
//
// ELI5: A one-time picture of the Siri Remote that says what each part does on the Project
// screen. Any button closes it. It is shown the first time someone projects, and again whenever
// Settings asks for it.
//
// DETAILED: #2339 (D-043 choice 5). "Seen" is saved on THIS TV only (`TVRemoteHelpStore`, plain
// UserDefaults on the device). To let Settings offer "Show remote help" without this file knowing
// about the Settings screen, the store has `requestShow()`: it clears "seen" and posts
// `.tvRemoteHelpRequested`, and the Project screen shows the picture. Colours come from the
// projection palette; no animation, so Reduce Motion needs nothing special. VoiceOver reads the
// whole picture as one description, because the drawing is only decoration.
import Foundation
import IHDesign
import SwiftUI

extension Notification.Name {
    /// Posted by `TVRemoteHelpStore.requestShow()`.
    public static let tvRemoteHelpRequested = Notification.Name("app.ihymns.tvRemoteHelpRequested")
}

/// Remembers, on this TV, whether the remote help picture has been shown.
public struct TVRemoteHelpStore: @unchecked Sendable {
    static let key = "app.ihymns.tv.remoteHelpSeen"
    private let defaults: UserDefaults

    public init(defaults: UserDefaults = .standard) { self.defaults = defaults }

    public var hasSeen: Bool { defaults.bool(forKey: Self.key) }
    public func markSeen() { defaults.set(true, forKey: Self.key) }

    /// The hook for Settings' "Show remote help": call this from the button. The Project screen
    /// shows the picture the next time it is on screen, or straight away if it already is.
    public func requestShow() {
        defaults.set(false, forKey: Self.key)
        NotificationCenter.default.post(name: .tvRemoteHelpRequested, object: nil)
    }
}

/// What each remote control does on the Project screen; the words the picture and VoiceOver use.
enum TVRemoteHelpText {
    static let title = "Using the remote"
    static let swipeSideways = "Swipe left or right: previous or next section"
    static let swipeVertical = "Swipe up or down: previous or next line"
    static let click = "Click the middle: show or hide the buttons"
    static let playPause = "Press Play/Pause: next section"
    static let hold = "Hold Play/Pause: blank the screen. Press it again to bring the words back"
    static let dismiss = "Press any button to close"
    static var spoken: String {
        [title, swipeSideways, swipeVertical, click, playPause, hold, dismiss].joined(separator: ". ")
    }
}

struct TVRemoteHelpOverlay: View {
    var onClose: () -> Void
    private let palette = IHProjectionPalette.palette(for: .standard)

    var body: some View {
        HStack(spacing: 80) {
            remoteDrawing
            VStack(alignment: .leading, spacing: 28) {
                Text(TVRemoteHelpText.title).font(.largeTitle.bold())
                ForEach([TVRemoteHelpText.swipeSideways, TVRemoteHelpText.swipeVertical, TVRemoteHelpText.click,
                         TVRemoteHelpText.playPause, TVRemoteHelpText.hold], id: \.self) { line in
                    Text(line).font(.title3)
                }
                Text(TVRemoteHelpText.dismiss).font(.headline).foregroundStyle(palette.caption.color)
                Button("Got it", action: onClose)
            }
        }
        .foregroundStyle(palette.lyric.color)
        .padding(80)
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .background(palette.background.color.opacity(0.96))
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(TVRemoteHelpText.spoken)
        .accessibilityAddTraits(.isModal)
        .accessibilityAction(named: "Close", onClose)
        #if os(tvOS)
        .onMoveCommand { _ in onClose() }
        #endif
    }

    /// A simple drawing of the remote: touch surface on top, Play/Pause lower down.
    private var remoteDrawing: some View {
        let line = palette.lyric.color
        return ZStack {
            RoundedRectangle(cornerRadius: 60).stroke(line, lineWidth: 4).frame(width: 220, height: 560)
            VStack(spacing: 70) {
                ZStack {
                    Circle().stroke(line, lineWidth: 4).frame(width: 170, height: 170)
                    Image(systemName: "arrow.left.and.right").font(.title2)
                    Image(systemName: "arrow.up.and.down").font(.title2)
                }
                ZStack {
                    Circle().stroke(palette.highlight.color, lineWidth: 6).frame(width: 90, height: 90)
                    Image(systemName: "playpause.fill").font(.title2).foregroundStyle(palette.highlight.color)
                }
            }
        }
        .accessibilityHidden(true)
    }
}
