// ShowOnTVViews.swift
// IHFeatures
//
// ELI5: The "Show on TV" button, the right-click / long-press menu item for song rows, and the
// questions the phone may ask afterwards (which TV? replace the song someone else chose? the TV may
// not show it).
//
// DETAILED: R1 (#2345). Every button calls `RemoteLinkController.shared.showOnTV(_:)`; nothing here
// sends a message itself, so the "read first, send once" rules live in `ShowOnTVFlow` alone. The
// button is ALWAYS there (D-075, #2381): with no TV paired it explains in two lines and opens the
// pairing screen, so nobody has to find the TV Remote section first; a device-only switch in
// Settings hides it for people with no TV. The "may not show it" answer explains the TV's own sign-in
// (S2): the TV shows a code, and the phone is asked to approve it.
import IHDesign
import IHModels
import SwiftUI

/// A "Show on TV" button for toolbars and menus.
public struct ShowOnTVButton: View {
    /// The device-only Settings switch that hides the button (D-075). On unless turned off.
    public static let showButtonKey = "ihShowTVButton"

    let songId: SongID
    private let link = RemoteLinkController.shared
    @Environment(\.ihPromptWindow) private var window
    @AppStorage(ShowOnTVButton.showButtonKey) private var showButton = true

    public init(songId: SongID) { self.songId = songId }

    public var body: some View {
        if showButton {
            Button { link.showOnTV(songId, from: window) } label: {
                Label("Show on TV", systemImage: "appletv")
            }
            .disabled(link.isShowing)
            .accessibilityHint(link.hasPairedTV ? "Shows this song on your paired TV" : "Explains how to pair a TV, then shows this song on it")
            .accessibilityIdentifier("song.showOnTV")
        }
    }
}

extension View {
    /// Adds "Show on TV" to a song row's long-press menu.
    @ViewBuilder
    public func showOnTVContextMenu(songId: SongID, isOffered: Bool = true) -> some View {
        #if os(tvOS) || os(watchOS)
        self
        #else
        if isOffered { contextMenu { ShowOnTVButton(songId: songId) } } else { self }
        #endif
    }

    /// The questions "Show on TV" may ask. Applied at the app root AND inside each sheet that can show a
    /// song; only the newest one on screen asks (review S5).
    func remoteLinkPrompts(rootViewModel: AppRootViewModel) -> some View { modifier(RemoteLinkPrompts(rootViewModel: rootViewModel)) }
}

private struct RemoteLinkPrompts: ViewModifier {
    let rootViewModel: AppRootViewModel
    private let link = RemoteLinkController.shared
    /// "Pair a TV" from the no-TV question opens the pairing screen in a sheet (D-075).
    @State private var isPairing = false
    /// This screen's place in the list of screens that can ask (`RemoteLinkController.promptHostsByWindow`).
    @State private var hostId = UUID()
    /// The window this screen is in; the question is asked in the window that was tapped.
    @Environment(\.ihPromptWindow) private var window

    func body(content: Content) -> some View {
        content
            .onAppear { link.registerPromptHost(hostId, window: window) }
            .onDisappear { link.unregisterPromptHost(hostId, window: window) }
            .sheet(isPresented: $isPairing) { TVRemoteSheet(rootViewModel: rootViewModel) }
            .confirmationDialog(
                title, isPresented: isShowing, titleVisibility: .visible, presenting: link.prompt
            ) { prompt in
                actions(for: prompt)
            } message: { prompt in
                Text(message(for: prompt))
            }
    }

    private var isShowing: Binding<Bool> {
        Binding(get: { link.prompt != nil && link.isPromptHost(hostId, window: window) }, set: { if !$0 { link.dismissPrompt() } })
    }

    private var title: String {
        switch link.prompt {
        case .chooseTV: return "Which TV?"
        case .confirmReplace: return "Replace what is on the TV?"
        case .notAvailable: return "The TV may not show this song"
        case .unreachable, .notConfirmed: return "The TV did not answer"
        case .noTV: return "Show on TV"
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
            Button("Try again") { link.dismissPrompt(); link.showOnTV(songId, from: window) }
            Button("Cancel", role: .cancel) { link.dismissPrompt() }
        case .noTV:
            Button("Pair a TV") { link.dismissPrompt(); isPairing = true }
            Button("Not Now", role: .cancel) { link.dismissPrompt() }
        case .notAvailable, .unreachable:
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
        case .noTV: return RemoteLinkController.noTVExplanation
        }
    }
}

/// The full TV remote (and pairing) in a sheet, reachable from a song or from the "now showing" bar.
struct TVRemoteSheet: View {
    let rootViewModel: AppRootViewModel
    @Environment(\.dismiss) private var dismiss

    var body: some View {
        NavigationStack {
            RemoteControlView(rootViewModel: rootViewModel)
                .toolbar {
                    ToolbarItem(placement: .confirmationAction) { Button("Done") { dismiss() } }
                }
        }
        .ihSheetScope()
    }
}

// MARK: - Which window a screen is in

private struct PromptWindowKey: EnvironmentKey { static let defaultValue: UUID? = nil }

extension EnvironmentValues {
    /// One id per window (set at the app root of each window), so a "Show on TV" question is asked in the
    /// window that was tapped (review round 2).
    var ihPromptWindow: UUID? {
        get { self[PromptWindowKey.self] }
        set { self[PromptWindowKey.self] = newValue }
    }
}
