// ShuffleButton.swift
// IHFeatures
//
// ELI5: The Shuffle button. Tap it for any song; touch and hold it to shuffle one songbook. A song's
// "..." menu has "Another Random Song".
//
// DETAILED: #2580, D-082 (a visible button, so shaking is never the only way). From a list screen the
// song opens through `AppNavigationState.openSong`. From a song page the new song is put ON
// TOP, so Back returns to the song being read, and shuffling again from it replaces it rather than
// piling up (`ihReplaceShuffledSong`). No dice or spinning effects, so Reduce Motion needs nothing
// more than the system's own page transition. Not on Apple TV (its Home has a tile) or Watch.
import IHModels
import SwiftUI

private struct ReplaceShuffledSongKey: EnvironmentKey {
    static let defaultValue: (@MainActor @Sendable (SongID) -> Void)? = nil
}

extension EnvironmentValues {
    /// Set on a page that a shuffle put on top: the next shuffle swaps that page's song.
    var ihReplaceShuffledSong: (@MainActor @Sendable (SongID) -> Void)? {
        get { self[ReplaceShuffledSongKey.self] }
        set { self[ReplaceShuffledSongKey.self] = newValue }
    }
}

#if os(iOS) || os(macOS) || os(visionOS)
/// Adds the Shuffle button to a screen's top bar, with its "nothing to shuffle" message.
private struct ShuffleToolbar: ViewModifier {
    let rootViewModel: AppRootViewModel
    /// Where the song goes. `nil` uses the app's link route.
    let onPick: ((SongID) -> Void)?
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @State private var message: String?
    @State private var pickCount = 0

    func body(content: Content) -> some View {
        content
            .toolbar {
                ToolbarItem(placement: .primaryAction) {
                    Menu {
                        Section("From a songbook") {
                            ForEach(rootViewModel.availableSongbookAbbreviations, id: \.abbreviation) { book in
                                Button(book.name) { shuffle(book: book.abbreviation) }
                            }
                        }
                    } label: {
                        Label("Shuffle", systemImage: "shuffle")
                    } primaryAction: {
                        shuffle(book: nil)
                    }
                    .accessibilityHint("Opens a random song. Touch and hold to choose a songbook.")
                    .accessibilityIdentifier("shuffle.button")
                }
            }
            .alert("Shuffle", isPresented: Binding(get: { message != nil }, set: { if !$0 { message = nil } })) {
                Button("OK", role: .cancel) {}
            } message: { Text(message ?? "") }
            .sensoryFeedback(.impact(weight: .light), trigger: pickCount)
    }

    private func shuffle(book: String?) {
        Task {
            let outcome = await rootViewModel.shuffle(book: book, current: navigationState?.lastShuffledSong)
            if case .song(let song) = outcome {
                navigationState?.lastShuffledSong = song.songId
                pickCount += 1
                if let onPick { onPick(song.songId) } else { navigationState?.openSong(song.songId) }
            }
            if let spoken = outcome.spoken { AccessibilityNotification.Announcement(spoken).post() }
            message = outcome.message
        }
    }
}
#endif

/// The song page's half: acts on the "..." menu's "Another Random Song".
struct SongPageShuffle: ViewModifier {
    let songId: SongID
    let rootViewModel: AppRootViewModel
    let state: SongPresentationState
    @Environment(\.ihReplaceShuffledSong) private var replace
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?
    @State private var token = UUID()
    @State private var pushed: SongID?
    @State private var message: String?
    @State private var pickCount = 0

    func body(content: Content) -> some View {
        #if os(iOS) || os(macOS) || os(visionOS)
        content
            .onChange(of: state.shuffleRequests) { _, _ in shuffle() }
            .onChange(of: navigationState?.shuffleRequests) { _, _ in
                if navigationState?.shufflePages.contains(token) == true { shuffle() }
            }
            .onScreenPresence(of: true) { present in
                // Not `onAppear`/`onDisappear`: they can fire for a song that stays on screen (#2580).
                guard navigationState?.shufflePages.contains(token) != present else { return }
                if present { navigationState?.shufflePages.insert(token) } else { navigationState?.shufflePages.remove(token) }
            }
            .navigationDestination(item: $pushed) { id in
                SongDetailView(songId: id, rootViewModel: rootViewModel)
                    .id(id)
                    .environment(\.ihReplaceShuffledSong) { pushed = $0 }
            }
            .alert("Shuffle", isPresented: Binding(get: { message != nil }, set: { if !$0 { message = nil } })) {
                Button("OK", role: .cancel) {}
            } message: { Text(message ?? "") }
            .sensoryFeedback(.impact(weight: .light), trigger: pickCount)
        #else
        content
        #endif
    }

    private func shuffle() {
        Task {
            let outcome = await rootViewModel.shuffle(current: songId)
            if case .song(let song) = outcome {
                pickCount += 1
                if let replace { replace(song.songId) } else { pushed = song.songId }
            }
            if let spoken = outcome.spoken { AccessibilityNotification.Announcement(spoken).post() }
            message = outcome.message
        }
    }
}

/// Acts on the Mac menu's "Random Song".
struct MenuShuffle: ViewModifier {
    let rootViewModel: AppRootViewModel
    let navigationState: AppNavigationState
    @State private var message: String?

    func body(content: Content) -> some View {
        content
            .onChange(of: navigationState.shuffleRequests) { _, _ in
                // A song page on screen answers for itself.
                guard navigationState.shufflePages.isEmpty else { return }
                Task {
                    let outcome = await rootViewModel.shuffle(current: navigationState.lastShuffledSong)
                    if case .song(let song) = outcome {
                        navigationState.lastShuffledSong = song.songId
                        // The waiting link route, not `openSong`: this runs off an `.onChange`, and a move
                        // made straight from here showed no song on iPhone (#2580).
                        navigationState.pendingDeepLink = .song(song.songId)
                    }
                    if let spoken = outcome.spoken { AccessibilityNotification.Announcement(spoken).post() }
                    message = outcome.message
                }
            }
            .alert("Shuffle", isPresented: Binding(get: { message != nil }, set: { if !$0 { message = nil } })) {
                Button("OK", role: .cancel) {}
            } message: { Text(message ?? "") }
    }
}

extension View {
    /// The Shuffle button in this screen's top bar (nothing on Apple TV and Watch).
    @ViewBuilder
    func shuffleToolbar(rootViewModel: AppRootViewModel, onPick: ((SongID) -> Void)? = nil) -> some View {
        #if os(iOS) || os(macOS) || os(visionOS)
        modifier(ShuffleToolbar(rootViewModel: rootViewModel, onPick: onPick))
        #else
        self
        #endif
    }
}
