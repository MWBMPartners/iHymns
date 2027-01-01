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

    @State private var songs: [ViewedSong] = []
    @State private var isLoading = false
    @State private var hasLoaded = false
    @State private var problem: String?
    @State private var busy = false
    @State private var isConfirmingClear = false

    @Environment(\.ihShelfTitle) private var shelfTitle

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

    private var list: some View {
            List {
                if let problem {
                    Section {
                        Text(problem).foregroundStyle(.red).ihProblemLabel(problem)
                        Button("Try Again") { Task { await load() } }
                            .accessibilityHint("Loads your viewing history again.")
                    }
                }
                if isLoading && !hasLoaded {
                    HStack {
                        ProgressView()
                        Text("Loading your history…").foregroundStyle(.secondary)
                    }
                    .accessibilityElement(children: .combine)
                } else if hasLoaded && songs.isEmpty {
                    Text("Nothing in your viewing history.").foregroundStyle(.secondary)
                }
                Section {
                    ForEach(songs) { song in row(song) }
                }
                if !songs.isEmpty {
                    Section {
                        Button("Clear History", role: .destructive) { isConfirmingClear = true }
                            .disabled(busy)
                            .accessibilityHint("Asks you to confirm, then removes every song from your history on all your devices.")
                    }
                }
            }
            .ihAnnounce(problem)
            .navigationTitle(shelfTitle ?? "Viewing History")
            .task { await load() }
            .refreshable { await load() }
            .confirmationDialog(HistoryControlsMessages.clearTitle, isPresented: $isConfirmingClear, titleVisibility: .visible) {
                Button("Clear History", role: .destructive) { Task { await clear() } }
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
            Button("Remove", role: .destructive) { Task { await remove(song) } }
                .buttonStyle(.bordered)
                .disabled(busy)
                .accessibilityLabel("Remove \(song.title) from history")
                .accessibilityHint("Takes this song off your viewing history on all your devices.")
        }
        .accessibilityElement(children: .contain)
        .swipeActions(edge: .trailing) {
            Button("Remove", role: .destructive) { Task { await remove(song) } }
                .accessibilityHint("Takes this song off your viewing history on all your devices.")
        }
    }

    private func detail(_ song: ViewedSong) -> String? {
        var parts: [String] = []
        if let book = (song.songbookName ?? song.songbookAbbreviation)?.trimmingCharacters(in: .whitespacesAndNewlines), !book.isEmpty { parts.append(book) }
        if let number = song.number { parts.append("no. \(number)") }
        return parts.isEmpty ? nil : parts.joined(separator: " · ")
    }

    private func load() async {
        guard !isLoading else { return }
        isLoading = true
        defer { isLoading = false }
        do {
            songs = try await rootViewModel.loadViewingHistory()
            problem = nil
        } catch {
            problem = HistoryControlsMessages.loadFailure(AccountRefusal(error))
        }
        hasLoaded = true
    }

    private func remove(_ song: ViewedSong) async {
        busy = true
        defer { busy = false }
        if let failure = await rootViewModel.removeFromHistory(song.songId) {
            problem = failure
        } else {
            problem = nil
            songs.removeAll { $0.songId == song.songId }
        }
    }

    private func clear() async {
        busy = true
        defer { busy = false }
        if let failure = await rootViewModel.clearViewingHistory() {
            problem = failure
        } else {
            problem = nil
            songs = []
        }
    }
}
#endif
