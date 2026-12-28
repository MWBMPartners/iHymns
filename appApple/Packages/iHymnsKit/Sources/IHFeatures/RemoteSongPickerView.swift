// RemoteSongPickerView.swift
// IHFeatures
//
// ELI5: The "which song should the TV show?" sheet — search or scroll the
// same catalogue you'd see on the Search tab, tap a song to put it on the
// TV screen right now, or long-press → "Prepare on TV" to warm it up in the
// background while the current song is still showing (so switching to it
// later feels instant).
//
// DETAILED: #1422 (`.claude/apple-phase2-pr7-spec.md` §6.3). Reuses the
// EXTRACTED shared matcher `AppRootViewModel.songsMatching(_:in:)`
// (`AppRootViewModel+Search.swift`) rather than re-forking the number/
// substring search ladder — the same number-then-substring behaviour the
// Search tab's `filteredSongs` gets, over this sheet's OWN `@State query`
// (deliberately NOT `rootViewModel.searchText`, which would clobber the
// Search tab's own live state the moment this sheet opens). `.selectSong`
// (tap) vs `.prepare` (context menu "Prepare on TV") is Decision D-9:
// sending both on the same tap would hide no round-trip and is cargo-cult
// prefetch — `prepare` is the real "cue the NEXT hymn while THIS one is
// still up" worship-flow move, deliberately a SEPARATE action.
import IHModels
import SwiftUI

/// The song-picker sheet the control surface's "Choose Song…" button opens.
public struct RemoteSongPickerView: View {
    private let rootViewModel: AppRootViewModel
    /// `sendIntent(.selectSong(songId:, componentIndex: nil, lineIndex: nil))`
    /// — the caller also dismisses the sheet.
    let onSelect: (SongID) -> Void
    /// `sendIntent(.prepare(songId:))` — the sheet stays open.
    let onPrepare: (SongID) -> Void

    @State private var query = ""
    /// R2 (#2346): the sheet now has two ways in: search (titles, numbers, then words) or a number pad.
    @State private var mode: Mode = .search
    @State private var wordMatches: [SongSummary] = []
    @State private var isSearchingWords = false

    private enum Mode: String, CaseIterable, Identifiable {
        case search = "Search"
        case number = "Number"
        var id: String { rawValue }
    }
    @Environment(\.dismiss) private var dismiss

    public init(rootViewModel: AppRootViewModel, onSelect: @escaping (SongID) -> Void, onPrepare: @escaping (SongID) -> Void) {
        self.rootViewModel = rootViewModel
        self.onSelect = onSelect
        self.onPrepare = onPrepare
    }

    public var body: some View {
        NavigationStack {
            VStack(spacing: 0) {
                modePicker
                if mode == .number { numberContent } else { content.searchable(text: $query, prompt: "Search titles, numbers or words") }
            }
                .navigationTitle("Choose Song")
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) {
                        Button("Cancel") { dismiss() }
                    }
                }
                .task { await rootViewModel.loadCatalogueIfNeeded() }
                .task(id: query) { await searchWords() }
        }
    }

    private var modePicker: some View {
        Picker("Find a song by", selection: $mode) {
            ForEach(Mode.allCases) { Text($0.rawValue).tag($0) }
        }
        #if os(watchOS)
        .pickerStyle(.automatic)
        #else
        .pickerStyle(.segmented)
        #endif
        .padding(.horizontal)
        .padding(.vertical, 8)
    }

    /// The number pad, over the catalogue the phone already holds.
    @ViewBuilder
    private var numberContent: some View {
        if case .loaded(let songs) = rootViewModel.catalogueLoadState {
            ScrollView {
                PhoneNumberPadView(catalogue: songs) { songId in
                    onSelect(songId)
                    dismiss()
                }
            }
        } else {
            ProgressView("Loading songs…").frame(maxHeight: .infinity)
        }
    }

    /// After a short pause in typing, asks the server to match the WORDS. The result is shown only
    /// where the phone's own song list also holds the song (`RemoteWordSearch.merge`).
    private func searchWords() async {
        wordMatches = []
        guard RemoteWordSearch.shouldAskServer(query) else { return }
        try? await Task.sleep(for: RemoteWordSearch.pause)
        guard !Task.isCancelled else { return }
        isSearchingWords = true
        defer { isSearchingWords = false }
        guard let found = try? await rootViewModel.searchSongsByWords(query), !Task.isCancelled,
              case .loaded(let songs) = rootViewModel.catalogueLoadState else { return }
        wordMatches = RemoteWordSearch.merge(
            local: AppRootViewModel.songsMatching(query, in: songs), server: found, catalogue: songs
        )
    }

    @ViewBuilder
    private var content: some View {
        switch rootViewModel.catalogueLoadState {
        case .idle, .loading:
            ProgressView("Loading songs…")
        case .error(let message):
            ContentUnavailableView("Couldn't Load Songs", systemImage: "exclamationmark.triangle", description: Text(message))
        case .loaded(let songs):
            let matches = AppRootViewModel.songsMatching(query, in: songs)
            if matches.isEmpty && wordMatches.isEmpty && !isSearchingWords {
                ContentUnavailableView.search(text: query)
            } else {
                List {
                    ForEach(matches) { songRow($0) }
                    if !wordMatches.isEmpty {
                        Section("Matches in the words") {
                            ForEach(wordMatches) { songRow($0) }
                        }
                    } else if isSearchingWords {
                        ProgressView("Searching the words…")
                    }
                }
            }
        }
    }

    private func songRow(_ song: SongSummary) -> some View {
        Button {
            onSelect(song.songId)
            dismiss()
        } label: {
            SongSummaryRow(song, offersShowOnTV: false)
        }
        .buttonStyle(.plain)
        .accessibilityHint("Shows this song on the TV")
        .contextMenu {
            Button {
                onPrepare(song.songId)
            } label: {
                Label("Prepare on TV", systemImage: "arrow.triangle.2.circlepath")
            }
        }
    }
}
