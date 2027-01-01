// ViewingHistoryView.swift
// IHFeatures
//
// ELI5: "Viewing history": the songs you opened lately, from your account. Take one off the list, or clear the lot. The
// "Pause history" switch lives just above, in Settings.
//
// DETAILED: #2300 phase A7 (the web's W14 history controls). iPhone, iPad, Mac and Vision only. The list is read from the
// account (`loadViewingHistory()`), so it is the same list every device shows. "Remove" and "Clear History" go to the
// account first and change this device's own copy only once the account has taken the change
// (`removeFromHistory(_:)`, `clearViewingHistory()`); offline, nothing changes and the screen says so (no second queue).
// Clearing asks first, and says what it does and does not remove (songs still count the visit, just not the name).
// Problems are worded from status plus reason word (`HistoryControlsMessages`). Every control has a label and a hint.
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import IHModels
import SwiftUI

struct ViewingHistoryView: View {
    let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss

    @State private var model: ViewingHistoryModel
    @State private var isConfirmingClear = false
    @State private var isPresentingLogin = false

    @Environment(\.ihShelfTitle) private var shelfTitle

    init(rootViewModel: AppRootViewModel) {
        self.rootViewModel = rootViewModel
        _model = State(initialValue: ViewingHistoryModel(rootViewModel: rootViewModel))
    }

    var body: some View {
        if shelfTitle == nil {
            NavigationStack {
                list.toolbar { ToolbarItem(placement: .cancellationAction) { Button("Done") { dismiss() } } }
            }
            .ihProfileSheetSize()
        } else {
            list
        }
    }

    /// Signed out, this asks the person to sign in, as Favourites does. The list is emptied when the
    /// person changes or the songs they may see change: as a shelf of My Library this screen stays
    /// alive, and must not go on showing an earlier person's titles (#2580).
    private var list: some View {
        Group {
            if rootViewModel.sessionState.isSignedIn {
                signedInList
            } else {
                signedOutView
            }
        }
        .navigationTitle(shelfTitle ?? "Viewing History")
        .task(id: owner) { await model.load() }
        .onReceive(NotificationCenter.default.publisher(for: .ihContentScopeDidReset)) { _ in
            model.reset()
            Task { await model.load() }
        }
        .sheet(isPresented: $isPresentingLogin) {
            LoginView(rootViewModel: rootViewModel).ihSheetScope()
        }
    }

    /// Who is signed in, so the load runs again when that changes.
    private var owner: String {
        "\(rootViewModel.sessionState.isSignedIn)-\(rootViewModel.currentUser?.id ?? 0)"
    }

    private var signedOutView: some View {
        ContentUnavailableView {
            Label("Sign In to See Your History", systemImage: "clock")
        } description: {
            Text("Your viewing history is kept with your account.")
        } actions: {
            Button("Sign In") { isPresentingLogin = true }
                .buttonStyle(.borderedProminent)
                .accessibilityHint("Opens the sign-in screen so your history can show.")
        }
    }

    private var signedInList: some View {
            List {
                if let problem = model.problem {
                    Section {
                        Text(problem).foregroundStyle(.red).ihProblemLabel(problem)
                        Button("Try Again") { Task { await model.load() } }
                            .accessibilityHint("Loads your viewing history again.")
                    }
                }
                if model.isLoading && !model.hasLoaded {
                    HStack {
                        ProgressView()
                        Text("Loading your history…").foregroundStyle(.secondary)
                    }
                    .accessibilityElement(children: .combine)
                } else if model.hasLoaded && model.songs.isEmpty {
                    Text("Nothing in your viewing history.").foregroundStyle(.secondary)
                }
                Section {
                    ForEach(model.songs) { song in row(song) }
                }
                if !model.songs.isEmpty {
                    Section {
                        Button("Clear History", role: .destructive) { isConfirmingClear = true }
                            .disabled(model.busy)
                            .accessibilityHint("Asks you to confirm, then removes every song from your history on all your devices.")
                    }
                }
            }
            .ihAnnounce(model.problem)
            .refreshable { await model.load() }
            .confirmationDialog(HistoryControlsMessages.clearTitle, isPresented: $isConfirmingClear, titleVisibility: .visible) {
                Button("Clear History", role: .destructive) { Task { await model.clear() } }
                Button("Cancel", role: .cancel) {}
            } message: {
                Text(HistoryControlsMessages.clearMessage)
            }
    }

    @ViewBuilder
    private func row(_ song: ViewedSong) -> some View {
        HStack(alignment: .firstTextBaseline) {
            ShelfSongRow(songId: song.songId) {
                VStack(alignment: .leading, spacing: 2) {
                    Text(song.title).font(.headline)
                    if let detail = detail(song) { Text(detail).font(.footnote).foregroundStyle(.secondary) }
                }
            }
            Spacer(minLength: 8)
            Button("Remove", role: .destructive) { Task { await model.remove(song) } }
                .buttonStyle(.bordered)
                .disabled(model.busy)
                .accessibilityLabel("Remove \(song.title) from history")
                .accessibilityHint("Takes this song off your viewing history on all your devices.")
        }
        .accessibilityElement(children: .contain)
        .swipeActions(edge: .trailing) {
            Button("Remove", role: .destructive) { Task { await model.remove(song) } }
                .accessibilityHint("Takes this song off your viewing history on all your devices.")
        }
    }

    private func detail(_ song: ViewedSong) -> String? {
        var parts: [String] = []
        if let book = (song.songbookName ?? song.songbookAbbreviation)?.trimmingCharacters(in: .whitespacesAndNewlines), !book.isEmpty { parts.append(book) }
        if let number = song.number { parts.append("no. \(number)") }
        return parts.isEmpty ? nil : parts.joined(separator: " · ")
    }
}

/// What the history screen shows. Kept apart from the view so the rules for emptying it can be run.
@MainActor
@Observable
final class ViewingHistoryModel {
    private(set) var songs: [ViewedSong] = []
    private(set) var isLoading = false
    private(set) var hasLoaded = false
    private(set) var problem: String?
    private(set) var busy = false

    @ObservationIgnored private let rootViewModel: AppRootViewModel
    /// Moves on every reset, so an answer asked for before it is ignored.
    @ObservationIgnored private var generation = 0
    /// Whose history `songs` is.
    @ObservationIgnored private var owner: Int?

    init(rootViewModel: AppRootViewModel) {
        self.rootViewModel = rootViewModel
    }

    func reset() {
        generation += 1
        songs = []
        problem = nil
        isLoading = false
        hasLoaded = false
        busy = false
    }

    func load() async {
        guard rootViewModel.sessionState.isSignedIn else { return reset() }
        if owner != rootViewModel.currentUser?.id {
            reset()
            owner = rootViewModel.currentUser?.id
        }
        guard !isLoading else { return }
        isLoading = true
        let asked = generation
        do {
            let answer = try await rootViewModel.loadViewingHistory()
            guard asked == generation else { return }
            songs = answer
            problem = nil
        } catch {
            guard asked == generation else { return }
            let refusal = AccountRefusal(error)
            if refusal.status == 401 { songs = [] }
            problem = HistoryControlsMessages.loadFailure(refusal)
        }
        isLoading = false
        hasLoaded = true
    }

    func remove(_ song: ViewedSong) async {
        let asked = generation
        busy = true
        var rejected = false
        let failure = await rootViewModel.removeFromHistory(song.songId) { rejected = true }
        guard asked == generation else { return }
        busy = false
        problem = failure
        if failure == nil { songs.removeAll { $0.songId == song.songId } }
        if rejected { songs = [] }
    }

    func clear() async {
        let asked = generation
        busy = true
        var rejected = false
        let failure = await rootViewModel.clearViewingHistory { rejected = true }
        guard asked == generation else { return }
        busy = false
        problem = failure
        if failure == nil || rejected { songs = [] }
    }
}
#endif
