// SongPresentationActions.swift
// iHymns (IHFeatures)
//
// ELI5: Two items in a song's "..." menu, on iPhone and iPad: "Show on Screen" (put the words
// on a projector, TV or AirPlay screen) and "Open in New Window" (a second window, for example a set list
// in one window and a song in the other). A button only appears when the device can really do it.
//
// DETAILED (#2283 steps 13 and 14): the same single-modifier pattern as `SongCompareEntryModifier`, so
// `SongDetailView` pays one line. The menu is low toolbar priority (it folds into the overflow first, plan 3.4). "Show on Screen" needs the shared `PhonePresenter` in the environment, which the window root
// only supplies on iOS 27.0+ (`PhonePresenter.isSupportedHere`). "Open in New Window" is FAILURE-SAFE (plan
// 6.4): it appears only when the app declares multiple scenes (`supportsMultipleScenes`), and an error from
// the system (the iPhone Duo OUTER screen cannot create windows) lands in a plain-words alert instead of
// doing nothing. The new window opens the song through the ordinary web-link route
// (`NSUserActivityTypeBrowsingWeb` + `CanonicalURL.song`), the same path a Handoff or Spotlight tap uses.
import IHAppSupport
import IHModels
import SwiftUI

/// What the "Show on Screen" and "Open in New Window" menu items need to remember between taps.
@MainActor @Observable
final class SongPresentationState {
    var isShowingControls = false
    var windowProblem: String?
    /// "Go to Number…" (#2580).
    var isEnteringNumber = false
    /// Goes up on each "Another Random Song".
    var shuffleRequests = 0
}

extension View {
    /// Adds what is behind the "..." menu's "Go to Number…", and (iOS only) "Show on Screen" and "Open in New Window".
    func songPresentationActions(songId: SongID, title: String?, state: SongPresentationState,
                                 rootViewModel: AppRootViewModel) -> some View {
        screenAndWindowActions(songId: songId, title: title, state: state)
            .modifier(SongPageShuffle(songId: songId, rootViewModel: rootViewModel, state: state))
            .numberEntrySheet(isPresented: Bindable(state).isEnteringNumber, rootViewModel: rootViewModel)
    }

    @ViewBuilder
    private func screenAndWindowActions(songId: SongID, title: String?, state: SongPresentationState) -> some View {
        #if os(iOS)
        modifier(SongPresentationActionsModifier(songId: songId, title: title, state: state))
        #else
        self
        #endif
    }
}

/// The two menu items themselves. Nothing on platforms that cannot do either.
struct SongPresentationMenuItems: View {
    let songId: SongID
    /// Waiting for the song to load disables both items (review 15).
    let isLoaded: Bool
    let state: SongPresentationState
    #if os(iOS)
    @Environment(PhonePresenter.self) private var presenter: PhonePresenter?
    #endif

    var body: some View {
        #if os(iOS)
        if presenter != nil {
            Button { state.isShowingControls = true } label: { Label("Show on Screen", systemImage: "rectangle.on.rectangle") }
                .disabled(!isLoaded)
                .accessibilityIdentifier("song.showOnScreen")
        }
        if NewWindowRequest.isAvailable {
            Button {
                NewWindowRequest.open(songId: songId) { state.windowProblem = $0 }
            } label: { Label("Open in New Window", systemImage: "macwindow.badge.plus") }
                .disabled(!isLoaded)
                .accessibilityIdentifier("song.openNewWindow")
        }
        #endif
    }
}

#if os(iOS)
import UIKit

/// Opens `songId` in a new window; reports failure in plain words through `onFailure`.
@MainActor
enum NewWindowRequest {
    /// True when the app declares multiple windows and this device allows them.
    static var isAvailable: Bool { UIApplication.shared.supportsMultipleScenes }

    /// Asks the system for a new window showing `songId`. Never throws; failure goes to `onFailure`.
    static func open(songId: SongID, onFailure: @escaping @MainActor (String) -> Void) {
        guard isAvailable else {
            onFailure("This device cannot open another window here.")
            return
        }
        var request = UISceneSessionActivationRequest(role: .windowApplication)
        if let url = CanonicalURL.song(songId) {
            let activity = NSUserActivity(activityType: NSUserActivityTypeBrowsingWeb)
            activity.webpageURL = url
            request.userActivity = activity
        }
        UIApplication.shared.activateSceneSession(for: request) { _ in
            Task { @MainActor in
                onFailure("A new window could not be opened here. Open the app on the inner screen or an iPad to use more than one window.")
            }
        }
    }
}

private struct SongPresentationActionsModifier: ViewModifier {
    let songId: SongID
    let title: String?
    @Bindable var state: SongPresentationState
    @Environment(PhonePresenter.self) private var presenter: PhonePresenter?

    func body(content: Content) -> some View {
        content
            .sheet(isPresented: $state.isShowingControls) {
                if let presenter {
                    PhonePresentControlsView(presenter: presenter, songId: songId, songTitle: title)
                        .presentationDetents([.medium, .large])
                        .ihSheetScope()
                }
            }
            .alert("Could not open a window", isPresented: Binding(get: { state.windowProblem != nil }, set: { if !$0 { state.windowProblem = nil } })) {
                Button("OK", role: .cancel) {}
            } message: { Text(state.windowProblem ?? "") }
    }
}
#endif
