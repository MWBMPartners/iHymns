// MyRequestsView.swift
// IHFeatures
//
// ELI5: "My requests": the songs you asked us to add, what happened to each, a dot on the ones with news, and
// an "Open song" button once a song has been added.
//
// DETAILED: #2300 phase A4 (mirrors web "Your requests" and W13, `js/modules/my-song-requests.js`). iPhone, iPad,
// Mac and Vision only.
//  - Loads through `AppRootViewModel.loadMySongRequests()`. Problems are worded from `AccountRefusal` through
//    `AccountDataMessages`; the status words and their explanations are the app's own. The curators' message to
//    the person (`messageToRequester`) is their content, shown as written.
//  - The unread dot is the server's `updated` flag, kept for this visit; once the list is shown the app marks
//    those requests as seen (a failure is dropped, the dot just stays until next time).
//  - "Open song" is offered only when the server says `canOpenSong` and gave an id that parses as a song id
//    (never guessed from the status), and only when the app can open songs (`AppNavigationState` present). It
//    closes this sheet and hands the song to the app's one deep-link pipeline (`pendingDeepLink`), so the song
//    opens inside the app, never in the browser.
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import IHAppSupport
import IHModels
import SwiftUI

struct MyRequestsView: View {
    let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss
    @Environment(AppNavigationState.self) private var navigationState: AppNavigationState?

    @State private var requests: [MySongRequest] = []
    @State private var unread: Set<Int> = []
    @State private var isLoading = false
    @State private var hasLoaded = false
    @State private var problem: String?

    var body: some View {
        NavigationStack {
            List {
                if let problem {
                    Section {
                        Text(problem)
                            .foregroundStyle(.red)
                            .ihProblemLabel(problem)
                        Button("Try Again") { Task { await load() } }
                            .accessibilityHint("Loads your requests again.")
                    }
                }
                if isLoading && !hasLoaded {
                    HStack {
                        ProgressView()
                        Text("Loading your requests…").foregroundStyle(.secondary)
                    }
                    .accessibilityElement(children: .combine)
                } else if hasLoaded && requests.isEmpty && problem == nil {
                    Text(AccountDataMessages.noRequests).foregroundStyle(.secondary)
                }
                ForEach(requests) { request in
                    row(request)
                }
            }
            .ihAnnounce(problem)
            .navigationTitle("My Requests")
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Done") { dismiss() }
                }
            }
            .task { await load() }
            .refreshable { await load() }
        }
        .ihProfileSheetSize()
    }

    @ViewBuilder
    private func row(_ request: MySongRequest) -> some View {
        let isUnread = unread.contains(request.id)
        VStack(alignment: .leading, spacing: 4) {
            HStack(alignment: .firstTextBaseline, spacing: 6) {
                if isUnread {
                    Circle().fill(Color.accentColor).frame(width: 8, height: 8).accessibilityHidden(true)
                }
                Text(request.title).font(.headline)
            }
            Text(AccountDataMessages.statusLabel(request.status)).font(.subheadline)
            let explanation = AccountDataMessages.statusExplanation(request)
            if !explanation.isEmpty {
                Text(explanation).font(.footnote).foregroundStyle(.secondary)
            }
            if let detail = detailLine(request) {
                Text(detail).font(.footnote).foregroundStyle(.secondary)
            }
            if let message = request.messageToRequester?.trimmingCharacters(in: .whitespacesAndNewlines), !message.isEmpty {
                Text("Message from the curators: \(message)").font(.footnote)
            }
            if let songId = openableSongId(request) {
                Button("Open Song") { open(songId) }
                    .accessibilityLabel("Open song for \(request.title)")
                    .accessibilityHint("Closes this screen and shows the song.")
            }
        }
        .accessibilityElement(children: .contain)
        .accessibilityLabel(isUnread ? "Updated. \(request.title)" : request.title)
    }

    private func detailLine(_ request: MySongRequest) -> String? {
        var parts: [String] = []
        if let book = request.songbook?.trimmingCharacters(in: .whitespacesAndNewlines), !book.isEmpty { parts.append(book) }
        if let number = request.songNumber?.trimmingCharacters(in: .whitespacesAndNewlines), !number.isEmpty { parts.append("no. \(number)") }
        return parts.isEmpty ? nil : parts.joined(separator: " · ")
    }

    private func openableSongId(_ request: MySongRequest) -> SongID? {
        guard navigationState != nil, request.canOpenSong,
              let raw = request.resolvedSongId?.trimmingCharacters(in: .whitespacesAndNewlines), !raw.isEmpty else { return nil }
        return SongID(rawValue: raw)
    }

    private func open(_ songId: SongID) {
        let state = navigationState
        dismiss()
        state?.pendingDeepLink = .song(songId)
    }

    private func load() async {
        guard !isLoading else { return }
        isLoading = true
        defer { isLoading = false }
        do {
            let loaded = try await rootViewModel.loadMySongRequests()
            problem = nil
            requests = loaded
            unread = Set(loaded.filter(\.updated).map(\.id))
            hasLoaded = true
            await rootViewModel.markSongRequestsSeen(ids: Array(unread))
        } catch {
            problem = AccountDataMessages.requestsFailure(AccountRefusal(error))
        }
    }
}
#endif
