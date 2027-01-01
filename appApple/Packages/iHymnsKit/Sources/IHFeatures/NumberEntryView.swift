// NumberEntryView.swift
// IHFeatures
//
// ELI5: The Number screen: pick a songbook if you like, type the hymn number, see its title, press Go.
//
// DETAILED: #2580 (plan docs/plans/apple-number-shuffle-tabs.md section 4). The rules live in
// `NumberEntryModel`. SAFETY (rule #57): songs come only from the list the server already filtered
// for this reader (`SongPool`); this screen never asks the server to find or choose one, so a hidden
// number and a made-up number give the same words. With no connection only saved songs can be
// opened. Go works only when exactly one song matches; several matches are listed to choose from.
import IHModels
import SwiftUI

/// The number pad screen. `onOpen` is given the chosen song; `onClose` is set when shown as a sheet.
struct NumberEntryView: View {
    let rootViewModel: AppRootViewModel
    let onOpen: (SongID) -> Void
    var onClose: (() -> Void)?

    @State private var model = NumberEntryModel()
    @State private var pool: SongPool?
    @State private var hasRestoredBook = false
    @Environment(\.verticalSizeClass) private var verticalSizeClass
    @Environment(\.accessibilityVoiceOverEnabled) private var voiceOverRunning
    private let memory = NumberEntryMemory(key: NumberEntryMemory.screenKey)

    /// Read live once loaded, so a list from before a change of reader is never searched.
    private var songs: [SongSummary] {
        if case .loaded(let songs) = rootViewModel.catalogueLoadState { return songs }
        return pool?.songs ?? []
    }

    private var isOffline: Bool {
        if case .error = rootViewModel.catalogueLoadState { return true }
        return false
    }

    private var loadStep: Int {
        switch rootViewModel.catalogueLoadState {
        case .idle: 0
        case .loading: 1
        case .loaded: 2
        case .error: 3
        }
    }

    private func canOpen(_ song: SongSummary) -> Bool {
        !isOffline || pool?.savedSongIDs.contains(song.songId) == true
    }

    var body: some View {
        ScrollView {
            if songs.isEmpty {
                emptyState
            } else if verticalSizeClass == .compact {
                // A phone held sideways: keys on one side, matches on the other.
                HStack(alignment: .top, spacing: 24) { entry; matches }
                    .padding()
            } else {
                VStack(spacing: 16) { entry; matches }
                    .padding()
                    .frame(maxWidth: 480)
                    .frame(maxWidth: .infinity)
            }
        }
        .navigationTitle("Number")
        .shuffleToolbar(rootViewModel: rootViewModel, onPick: onClose == nil ? nil : onOpen)
        .toolbar {
            if let onClose {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Close", action: onClose)
                        #if !os(tvOS) && !os(watchOS)
                        .keyboardShortcut(.cancelAction)
                        #endif
                }
            }
        }
        .task(id: loadStep) {
            await rootViewModel.loadCatalogueIfNeeded()
            pool = await rootViewModel.songPool()
        }
        .onReceive(NotificationCenter.default.publisher(for: .ihContentScopeDidReset)) { _ in
            pool = nil
            model.clear()
        }
        .onChange(of: songs.isEmpty, initial: true) { _, isEmpty in
            guard !isEmpty, !hasRestoredBook else { return }
            hasRestoredBook = true
            model.bookAbbreviation = memory.lastBook(in: songs)
        }
        // Say politely how many songs match as the digits change.
        .onChange(of: matchSummary) { _, text in
            if voiceOverRunning, let text { AccessibilityNotification.Announcement(text).post() }
        }
    }

    @ViewBuilder private var emptyState: some View {
        switch rootViewModel.catalogueLoadState {
        case .idle, .loading:
            ProgressView("Loading songs…").frame(maxWidth: .infinity, minHeight: 200)
        case .loaded, .error:
            ContentUnavailableView {
                Label("No Songs to Search", systemImage: "number")
            } description: {
                Text("Connect to the internet to load the song list.")
            } actions: {
                if isOffline { retryButton.buttonStyle(.borderedProminent) }
            }
        }
    }

    private var retryButton: some View {
        Button("Try Again") { Task { await rootViewModel.loadCatalogue() } }
            .accessibilityHint("Loads the song list again.")
    }

    private var bookSelection: Binding<String?> {
        Binding(get: { model.bookAbbreviation }, set: { model.bookAbbreviation = $0; memory.lastBook = $0 })
    }

    private var entry: some View {
        VStack(spacing: 12) {
            Picker("Songbook", selection: bookSelection) {
                Text("Any book").tag(String?.none)
                ForEach(NumberEntryModel.books(in: songs), id: \.abbreviation) { book in
                    Text(book.name).tag(String?.some(book.abbreviation))
                }
            }
            NumberKeypadDisplay(digits: model.digits)
            NumberKeypad(model: $model, usesKeyboard: true) { goButton }
            if isOffline {
                Text("The song list did not load. Only songs saved on this device can be opened.")
                    .font(.footnote).foregroundStyle(.secondary).multilineTextAlignment(.center)
                retryButton
            }
        }
        .frame(maxWidth: 420)
    }

    private var goButton: some View {
        let target = model.goTarget(in: songs)
        return Button {
            if let target { onOpen(target.songId) }
        } label: {
            Text("Go").font(.title2.weight(.semibold)).numberKeyFrame()
        }
        .disabled(target.map { !canOpen($0) } ?? true)
        .accessibilityLabel(target.map { "Go to song \($0.displayNumber), \($0.title)" } ?? "Go")
        #if !os(tvOS) && !os(watchOS)
        .keyboardShortcut(.defaultAction)
        #endif
    }

    private var matchSummary: String? {
        switch model.result(in: songs) {
        case .empty: nil
        case .none: NumberEntryResult.noneMessage
        case .matches(let found): found.count == 1 ? found[0].title : "\(found.count) songs match"
        }
    }

    @ViewBuilder private var matches: some View {
        switch model.result(in: songs) {
        case .empty:
            Text("Type the number of the song").foregroundStyle(.secondary)
        case .none:
            Text(NumberEntryResult.noneMessage).foregroundStyle(.secondary)
        case .matches(let found):
            VStack(alignment: .leading, spacing: 4) {
                if found.count > 1 { Text("Choose the song").font(.headline) }
                ForEach(found.prefix(8)) { song in
                    Button { onOpen(song.songId) } label: { row(song) }
                        .disabled(!canOpen(song))
                        .accessibilityLabel(spoken(song))
                }
                if found.count > 8 { Text("Add more digits or choose a songbook to narrow this down").font(.footnote) }
            }
        }
    }

    private func row(_ song: SongSummary) -> some View {
        VStack(alignment: .leading, spacing: 2) {
            Text("\(song.songbookAbbreviation) \(song.displayNumber) · \(song.title)")
            if !canOpen(song) { Text("Not saved on this device").font(.footnote).foregroundStyle(.secondary) }
        }
        .frame(maxWidth: .infinity, minHeight: 44, alignment: .leading)
    }

    private func spoken(_ song: SongSummary) -> String {
        canOpen(song)
            ? "Go to song \(song.displayNumber), \(song.title), \(song.songbookName)"
            : "\(song.title), not saved on this device"
    }
}

/// Shows the Number screen as a sheet and opens the chosen song through the app's one link route
/// (`pendingDeepLink`): in place on iPhone and iPad, in the song sheet on Mac and Vision.
private struct NumberEntrySheet: ViewModifier {
    @Binding var isPresented: Bool
    let rootViewModel: AppRootViewModel
    let navigationState: AppNavigationState?
    @Environment(AppNavigationState.self) private var inherited: AppNavigationState?
    @State private var picked: SongID?
    @State private var pickCount = 0

    func body(content: Content) -> some View {
        content
            .sheet(isPresented: $isPresented, onDismiss: openPicked) {
                NavigationStack {
                    NumberEntryView(rootViewModel: rootViewModel, onOpen: { id in
                        picked = id
                        pickCount += 1
                        isPresented = false
                    }, onClose: { isPresented = false })
                }
            }
            #if !os(tvOS)
            .sensoryFeedback(.impact(weight: .light), trigger: pickCount) // one light tick
            #endif
    }

    private func openPicked() {
        guard let picked else { return }
        self.picked = nil
        (navigationState ?? inherited)?.pendingDeepLink = .song(picked)
    }
}

extension View {
    func numberEntrySheet(isPresented: Binding<Bool>, rootViewModel: AppRootViewModel,
                          navigationState: AppNavigationState? = nil) -> some View {
        modifier(NumberEntrySheet(isPresented: isPresented, rootViewModel: rootViewModel, navigationState: navigationState))
    }
}
