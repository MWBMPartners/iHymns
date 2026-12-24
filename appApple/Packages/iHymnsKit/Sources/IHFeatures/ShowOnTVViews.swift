// ShowOnTVViews.swift
// IHFeatures
//
// ELI5: The "Show on TV" button, the right-click / long-press menu item for song rows, and the
// questions the phone may ask afterwards (which TV? replace the song someone else chose? the TV may
// not show it).
//
// DETAILED: R1 (#2345). Every button calls `RemoteLinkController.shared.showOnTV(_:)`; nothing here
// sends a message itself, so the "read first, send once" rules live in `ShowOnTVFlow` alone. The
// buttons exist only when a TV is paired. The "may not show it" answer explains the TV's own sign-in
// (S2): the TV shows a code, and the phone is asked to approve it.
import IHModels
import SwiftUI

/// A "Show on TV" button for toolbars and menus.
public struct ShowOnTVButton: View {
    let songId: SongID
    private let link = RemoteLinkController.shared

    public init(songId: SongID) { self.songId = songId }

    public var body: some View {
        if link.hasPairedTV {
            Button { link.showOnTV(songId) } label: {
                Label("Show on TV", systemImage: "appletv")
            }
            .disabled(link.isShowing)
            .accessibilityHint("Shows this song on your paired TV")
        }
    }
}

extension View {
    /// Adds "Show on TV" to a song row's long-press menu when a TV is paired.
    @ViewBuilder
    public func showOnTVContextMenu(songId: SongID) -> some View {
        #if os(tvOS) || os(watchOS)
        self
        #else
        contextMenu { ShowOnTVButton(songId: songId) }
        #endif
    }

    /// The questions "Show on TV" may ask. Applied ONCE, at the app root.
    func remoteLinkPrompts() -> some View { modifier(RemoteLinkPrompts()) }
}

private struct RemoteLinkPrompts: ViewModifier {
    private let link = RemoteLinkController.shared

    func body(content: Content) -> some View {
        content
            .confirmationDialog(
                title, isPresented: isShowing, titleVisibility: .visible, presenting: link.prompt
            ) { prompt in
                actions(for: prompt)
            } message: { prompt in
                Text(message(for: prompt))
            }
    }

    private var isShowing: Binding<Bool> {
        Binding(get: { link.prompt != nil }, set: { if !$0 { link.dismissPrompt() } })
    }

    private var title: String {
        switch link.prompt {
        case .chooseTV: return "Which TV?"
        case .confirmReplace: return "Replace what is on the TV?"
        case .notAvailable: return "The TV may not show this song"
        case .unreachable, .notConfirmed: return "The TV did not answer"
        case .noTV: return "No TV paired"
        case nil: return ""
        }
    }

    @ViewBuilder
    private func actions(for prompt: RemoteLinkController.Prompt) -> some View {
        switch prompt {
        case .chooseTV(let choices, let songId):
            ForEach(choices) { choice in
                Button(choice.name) { link.choose(choice, songId: songId) }
            }
            Button("Cancel", role: .cancel) { link.dismissPrompt() }
        case .confirmReplace(_, let songId):
            Button("Replace") { link.confirmReplace(songId: songId) }
            Button("Cancel", role: .cancel) { link.dismissPrompt() }
        case .notConfirmed(_, let songId):
            Button("Try again") { link.dismissPrompt(); link.showOnTV(songId) }
            Button("Cancel", role: .cancel) { link.dismissPrompt() }
        case .notAvailable, .unreachable, .noTV:
            Button("OK", role: .cancel) { link.dismissPrompt() }
        }
    }

    private func message(for prompt: RemoteLinkController.Prompt) -> String {
        switch prompt {
        case .chooseTV: return "More than one TV is paired. Choose the one to show this song on."
        case .confirmReplace(let tv, _): return "\(tv) is showing a song that was not chosen from this phone. Replace it?"
        case .notAvailable(let tv):
            return "\(tv) is not signed in for this song. On the TV open Settings, then Account, then Sign in. It shows a code, and this phone will ask you to approve it."
        case .unreachable(let tv): return "Could not reach \(tv ?? "the TV"). Check that it is on and on the same Wi-Fi."
        case .notConfirmed(let tv, _): return "\(tv) did not confirm the song. It was sent once and was not sent again."
        case .noTV: return "Pair a TV first, in the Live tab under TV Remote."
        }
    }
}
