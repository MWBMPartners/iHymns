// SetlistsView.swift
// IHFeatures
//
// ELI5: The "my setlists" screen — every setlist you've made, with a "+" to
// start a new one, swipe-to-rename/delete on each, and tapping one opens it.
// Signed out shows a sign-in prompt instead (setlists need an account, just
// like favourites).
//
// DETAILED: #181's setlists half. Mirrors `FavoritesView.swift`'s exact
// shape (signed-out/empty/loaded states, its own `.navigationDestination`
// for the same "this screen can be hosted in its own `NavigationStack` OR as
// a `NavigationSplitView` content column" reason documented there) — the
// list-of-entities screen pattern this package already establishes, applied
// to setlists instead of favourited songs. Create/rename both use a plain
// `.alert(...) { TextField ... }` (rather than a full sheet, unlike
// `AddToSetlistSheet`'s picker) — a single required text field is exactly
// what `.alert`'s built-in text-field support is for, and keeps this screen
// from needing a second file just for a name-entry form.
import IHModels
import SwiftUI

/// The setlists list: every setlist the signed-in user owns, most-recently
/// -touched first (`AppRootViewModel.setlists`'s own ordering).
public struct SetlistsView: View {
    private let rootViewModel: AppRootViewModel

    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @Environment(\.isInAdaptiveShell) private var inShell
    @State private var isPresentingLogin = false
    @State private var isPresentingCreateAlert = false
    @State private var newSetlistName = ""

    /// The setlist currently being renamed via `.alert(item:)` — `nil` when
    /// no rename is in progress. Carrying the setlist itself (not just its
    /// id) lets the alert's title interpolate the CURRENT name.
    @State private var renamingSetlist: Setlist?
    @State private var renameText = ""

    #if os(iOS) || os(macOS) || os(visionOS)
    @State private var isPresentingRecentlyDeleted = false
    @State private var duplicateNotice: String?
    #endif

    @Environment(\.ihShelfTitle) private var shelfTitle

    public init(rootViewModel: AppRootViewModel) {
        self.rootViewModel = rootViewModel
    }

    public var body: some View {
        content
            .navigationTitle(shelfTitle ?? "Setlists")
            // #2283 — a list screen keeps the tab bar when the side strip is full.
            .ihToolbarPrefers(.tabBar)
            .ihStandaloneDestination(for: Setlist.self) { setlist in
                SetlistDetailView(setlistId: setlist.id, rootViewModel: rootViewModel)
            }
            #if os(iOS) || os(macOS) || os(visionOS)
            .safeAreaInset(edge: .bottom) { SetlistUndoBar(rootViewModel: rootViewModel).padding(.bottom, inShell ? (navigationState?.bottomStripHeight ?? 0) : 0) }
            .sheet(isPresented: $isPresentingRecentlyDeleted) {
                RecentlyDeletedSetlistsView(rootViewModel: rootViewModel).ihSheetScope()
            }
            .ihAnnounce(duplicateNotice)
            #endif
            .toolbar {
                #if os(iOS) || os(macOS) || os(visionOS)
                if rootViewModel.offersSetlistHistory {
                    ToolbarItem(placement: .secondaryAction) {
                        Button {
                            isPresentingRecentlyDeleted = true
                        } label: {
                            Label("Recently Deleted", systemImage: "trash.slash")
                        }
                        .accessibilityHint("Shows set lists you deleted in the last 30 days, so you can bring one back.")
                    }
                }
                #endif
                ToolbarItem(placement: .primaryAction) {
                    Button {
                        newSetlistName = ""
                        isPresentingCreateAlert = true
                    } label: {
                        Label("New Setlist", systemImage: "plus")
                    }
                    .disabled(!rootViewModel.sessionState.isSignedIn)
                    .accessibilityHint(rootViewModel.sessionState.isSignedIn ? "Asks for a name, then makes an empty set list." : "Sign in first to make set lists.")
                }
            }
            .alert("New Setlist", isPresented: $isPresentingCreateAlert) {
                TextField("Setlist Name", text: $newSetlistName)
                Button("Cancel", role: .cancel) {}
                Button("Create") {
                    Task { await rootViewModel.createSetlist(name: newSetlistName) }
                }
            }
            .alert(
                "Rename Setlist",
                isPresented: Binding(get: { renamingSetlist != nil }, set: { if !$0 { renamingSetlist = nil } })
            ) {
                TextField("Setlist Name", text: $renameText)
                Button("Cancel", role: .cancel) {}
                Button("Rename") {
                    if let setlist = renamingSetlist {
                        Task { await rootViewModel.renameSetlist(setlist.id, to: renameText) }
                    }
                }
            }
            .sheet(isPresented: $isPresentingLogin) {
                LoginView(rootViewModel: rootViewModel).ihSheetScope()
            }
            .task {
                await rootViewModel.loadSetlistsIfNeeded()
                await rootViewModel.refreshSetlistsFromServer()
            }
            .safeAreaInset(edge: .top) { SavingPausedBanner(rootViewModel: rootViewModel, padded: true) } // #2300 A6
    }

    @ViewBuilder
    private var content: some View {
        if !rootViewModel.sessionState.isSignedIn {
            signedOutView
        } else if rootViewModel.setlists.isEmpty {
            emptyView
        } else {
            IHSectionList(rootViewModel.setlists) { setlist in
                // `.swipeActions` is UNAVAILABLE on tvOS (D-1, #1504's
                // tvOS-build gate) — no touch/swipe gesture there, so
                // explicit, always-visible Rename/Delete buttons replace the
                // two swipe actions instead of forking a second row view.
                #if os(tvOS)
                HStack {
                    NavigationLink(value: setlist) {
                        setlistRow(setlist)
                    }
                    Button {
                        renameText = setlist.name
                        renamingSetlist = setlist
                    } label: {
                        Label("Rename", systemImage: "pencil")
                    }
                    Button(role: .destructive) {
                        Task { await rootViewModel.deleteSetlist(setlist.id) }
                    } label: {
                        Label("Delete", systemImage: "trash")
                    }
                }
                #else
                IHSectionLink(.setlist(setlist.id), legacy: setlist, kind: .row) {
                    setlistRow(setlist)
                }
                .accessibilityHint("Opens the set list. Use the actions menu to rename or delete it.")
                .accessibilityAction(named: "Rename") {
                    renameText = setlist.name
                    renamingSetlist = setlist
                }
                .accessibilityAction(named: "Duplicate") { duplicate(setlist) }
                .accessibilityAction(named: "Delete") { rootViewModel.requestDeleteSetlist(setlist.id) }
                .swipeActions(edge: .trailing) {
                    Button(role: .destructive) {
                        rootViewModel.requestDeleteSetlist(setlist.id)
                    } label: {
                        Label("Delete", systemImage: "trash")
                    }
                }
                .swipeActions(edge: .leading) {
                    Button {
                        renameText = setlist.name
                        renamingSetlist = setlist
                    } label: {
                        Label("Rename", systemImage: "pencil")
                    }
                    .tint(.orange)
                    Button {
                        duplicate(setlist)
                    } label: {
                        Label("Duplicate", systemImage: "plus.square.on.square")
                    }
                    .tint(.indigo)
                }
                .contextMenu {
                    Button { duplicate(setlist) } label: { Label("Duplicate", systemImage: "plus.square.on.square") }
                    Button {
                        renameText = setlist.name
                        renamingSetlist = setlist
                    } label: { Label("Rename", systemImage: "pencil") }
                    Button(role: .destructive) { rootViewModel.requestDeleteSetlist(setlist.id) } label: { Label("Delete", systemImage: "trash") }
                }
                #endif
            }
            .listStyle(.plain)
            // #185 — pull-to-refresh re-syncs setlists with the server (no
            // `LoadState`/error surface here either — same reasoning as
            // `FavoritesView`'s own `.refreshable` above).
            .refreshable { await rootViewModel.refreshSetlistsFromServer() }
        }
    }

    /// Makes a copy of `setlist` (a new id, a copied name, the songs only) and tells VoiceOver.
    private func duplicate(_ setlist: Setlist) {
        #if os(iOS) || os(macOS) || os(visionOS)
        Task {
            if let copy = await rootViewModel.duplicateSetlist(setlist.id) {
                duplicateNotice = SetlistSafetyMessages.duplicated(copy.name)
            }
        }
        #endif
    }

    /// One setlist's row: name + a small song-count caption, so the list
    /// reads like "Sunday Morning Service — 8 songs" without opening it.
    private func setlistRow(_ setlist: Setlist) -> some View {
        VStack(alignment: .leading, spacing: 2) {
            Text(setlist.name)
                .font(.body)
            Text(songCountText(for: setlist))
                .font(.caption)
                .foregroundStyle(.secondary)
            if rootViewModel.isNotSaved(setlistId: setlist.id) {
                Label(SyncStatusRules.notSavedLabel, systemImage: "exclamationmark.triangle")
                    .font(.caption)
                    .foregroundStyle(.secondary)
                    .fixedSize(horizontal: false, vertical: true)
                    .accessibilityHint(SyncStatusRules.notSavedReason)
            }
        }
        .accessibilityElement(children: .combine)
    }

    private func songCountText(for setlist: Setlist) -> String {
        switch setlist.songs.count {
        case 0: "No songs yet"
        case 1: "1 song"
        default: "\(setlist.songs.count) songs"
        }
    }

    private var signedOutView: some View {
        ContentUnavailableView {
            Label("Sign In to See Setlists", systemImage: "list.bullet.rectangle.portrait")
        } description: {
            Text("Setlists are synced to your account across every device.")
        } actions: {
            Button("Sign In") { isPresentingLogin = true }
                .buttonStyle(.borderedProminent)
                .accessibilityHint("Opens the sign-in screen so your set lists can sync.")
        }
    }

    private var emptyView: some View {
        ContentUnavailableView {
            Label("No Setlists Yet", systemImage: "list.bullet.rectangle.portrait")
        } description: {
            Text("Tap the + button to start your first setlist.")
        } actions: {
            Button("New Setlist") {
                newSetlistName = ""
                isPresentingCreateAlert = true
            }
            .buttonStyle(.borderedProminent)
        }
    }
}
