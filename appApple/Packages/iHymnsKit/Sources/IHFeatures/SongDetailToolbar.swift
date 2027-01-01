// SongDetailToolbar.swift
// IHFeatures
//
// ELI5: The buttons along the bottom of a song (the top of the window on a Mac). Four stay in view:
// "Aa" (text size and style), Favourite, Add to Set List and Show on TV. Everything else (Compare,
// Share, Save for Offline, Show on Screen, Open in New Window) is one tap away under the "..." menu.
//
// DETAILED: D-080 (the four visible buttons), D-078 (one "Aa" button opens the panel; the two small
// "A" size buttons are gone), D-075 (Show on TV is always visible). #2380 found why the old size
// buttons went unnoticed: they were two identical-looking icon-only "A" glyphs among up to eleven icon
// buttons in one bottom bar (size x2, chords, favourite, set list, TV, offline, share, compare, plus a
// separate "More" menu), and on iOS 27 whole groups drop into the system overflow when the bar is
// full. One labelled "Aa" button is hard to miss and always kept (high priority).
//
// History kept from the earlier versions: #180 floating glass toolbar; #181 the favourite and
// set-list buttons are `.disabled` with an explanatory `.help` while signed out (favourites and set
// lists need an account server-side); #187 saving a song offline needs no account, so it is never
// disabled by sign-in; #186 the Share button carries a `SharePreview`; #2283 groups carry a priority
// so a full side strip on the iPhone Duo keeps the reading controls (`DuoToolbarSupport.swift`).
// Placement: `.bottomBar` on iOS, iPadOS, tvOS and visionOS; macOS has no floating bottom bar, so it
// uses `.primaryAction` there.
import IHModels
import SwiftUI

/// The song toolbar. The "..." menu is `SongMoreMenu`.
struct SongDetailToolbarContent: ToolbarContent {
    @Binding var isPresentingReadingOptions: Bool
    let isFavorite: Bool
    let isSignedIn: Bool
    let onToggleFavorite: () -> Void
    @Binding var isPresentingAddToSetlist: Bool
    /// R1 (#2345): the song this page shows, for the "Show on TV" button.
    let songId: SongID
    let more: SongMoreMenu

    #if os(iOS)
    @Environment(\.horizontalSizeClass) private var horizontalSizeClass
    @Environment(\.verticalSizeClass) private var verticalSizeClass
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    #endif

    private var placement: ToolbarItemPlacement {
        #if os(macOS)
        .primaryAction
        #elseif os(iOS)
        // S3 (#2403, D-130): wide and short (a large iPhone sideways) keeps the tab bar over the bottom, so the buttons go up.
        SongButtonPlan.usesBottomBar(widthIsRegular: horizontalSizeClass == .regular, heightIsCompact: verticalSizeClass == .compact, tabBarAtBottom: navigationState?.tabBarAtBottom ?? false) ? .bottomBar : .primaryAction
        #else
        .bottomBar
        #endif
    }

    var body: some ToolbarContent {
        group(.high) {
            Button {
                isPresentingReadingOptions = true
            } label: {
                Text("Aa").font(.headline)
            }
            .accessibilityLabel("Text Size and Style")
            .accessibilityInputLabels(["Aa", "Text Size and Style", "Text Size"])
            .accessibilityIdentifier("song.readingOptions")
            .help("Text size and style")
        }
        group(.medium) {
            Button {
                onToggleFavorite()
            } label: {
                Label(
                    isFavorite ? "Remove from Favourites" : "Add to Favourites",
                    systemImage: isFavorite ? "heart.fill" : "heart"
                )
            }
            .disabled(!isSignedIn)
            .help(isSignedIn
                ? (isFavorite ? "Remove from Favourites" : "Add to Favourites")
                : "Sign in to save favourites.")

            Button {
                isPresentingAddToSetlist = true
            } label: {
                Label("Add to Setlist", systemImage: "text.badge.plus")
            }
            .disabled(!isSignedIn)
            .help(isSignedIn ? "Add to Setlist" : "Sign in to use setlists.")

            ShowOnTVButton(songId: songId)
        }
        // D-104: on a Mac or an iPad Compare, Share and Save for Offline are shown directly too.
        if more.showsExtrasInBar {
            group(.medium) { more.extraButtons }
        }
        if SongButtonPlan.showsMoreMenu(on: SongButtonPlan.current, extrasInBar: more.showsExtrasInBar) {
            group(.low) { more }
        }
    }

    /// A toolbar group at `placement`, carrying a priority on iOS 27+ (a plain group elsewhere).
    @ToolbarContentBuilder
    private func group<C: View>(_ priority: SongToolbarPriority, @ViewBuilder content: @escaping () -> C) -> some ToolbarContent {
        #if os(iOS)
        PrioritisedToolbarGroup(priority: priority, placement: placement, content: content)
        #else
        ToolbarItemGroup(placement: placement, content: content)
        #endif
    }
}

/// The "..." menu: everything that is not one of the four everyday buttons (and, on a Mac or an iPad, not a
/// button already shown in the bar, D-104).
struct SongMoreMenu: View {
    let isLoaded: Bool
    let songId: SongID
    let shareURL: URL?
    let shareTitle: String?
    let isSavedOffline: Bool
    let onToggleOfflineSave: () -> Void
    let onCompare: () -> Void
    let presentation: SongPresentationState
    /// D-104: Compare, Share and Save for Offline are drawn in the bar (Mac, iPad), so the menu leaves them out.
    let showsExtrasInBar: Bool

    var body: some View {
        #if os(watchOS)
        // The Watch never shows this screen, but the package compiles for it; `Menu` does not exist there.
        EmptyView()
        #else
        Menu {
            items
        } label: {
            Label("More", systemImage: "ellipsis.circle")
        }
        .accessibilityIdentifier("song.more")
        #endif
    }

    /// Compare, Save for Offline and Share: the same buttons whether they sit in the bar or in the menu.
    /// Waiting for the song to load disables them (a tap before then did nothing, review 15 and 16).
    @ViewBuilder
    var extraButtons: some View {
        Button(action: onCompare) {
            Label("Compare With…", systemImage: "rectangle.split.2x1")
        }
        .disabled(!isLoaded)
        .help("Compare with another song")

        Button(action: onToggleOfflineSave) {
            Label(
                isSavedOffline ? "Remove Downloaded Copy" : "Save for Offline",
                systemImage: isSavedOffline ? "checkmark.circle.fill" : "arrow.down.circle"
            )
        }
        .disabled(!isLoaded)
        .help(isSavedOffline ? "Remove the downloaded copy" : "Save for offline")

        #if !os(tvOS)
        if let shareURL {
            if let shareTitle {
                ShareLink(item: shareURL, preview: SharePreview(shareTitle)) {
                    Label("Share", systemImage: "square.and.arrow.up")
                }
                .help("Share")
            } else {
                ShareLink(item: shareURL) {
                    Label("Share", systemImage: "square.and.arrow.up")
                }
                .help("Share")
            }
        } else {
            // Kept in place (greyed out) while the song loads, so the bar does not shift when the link arrives (review round 2).
            Button {} label: { Label("Share", systemImage: "square.and.arrow.up") }
                .disabled(true)
                .help("Share")
        }
        #endif
    }

    @ViewBuilder
    private var items: some View {
        if !showsExtrasInBar { extraButtons }
        #if os(iOS) || os(visionOS)
        Button { presentation.isEnteringNumber = true } label: { Label("Go to Number…", systemImage: "number") }
            .accessibilityIdentifier("song.goToNumber")
        Button { presentation.shuffleRequests += 1 } label: { Label("Another Random Song", systemImage: "shuffle") }
            .accessibilityIdentifier("song.shuffle")
        #endif
        SongPresentationMenuItems(songId: songId, isLoaded: isLoaded, state: presentation)
    }
}
