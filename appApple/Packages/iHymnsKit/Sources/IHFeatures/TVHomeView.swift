// TVHomeView.swift
// IHFeatures
//
// ELI5: The Apple TV's first screen. Shelves of big tiles — Continue, Song of the Day, Songbooks,
// Recently projected. Press a song tile and it goes on the big screen.
//
// DETAILED: H1 (#2343, D-043, D-045, plan section H1). Reads songs only through `TVHomeViewModel`, which
// reads only the catalogue the server filtered for this reader (rule #57). Pressing a song tile calls the
// SAME projection path the picker uses (`project`, supplied by `TVRootView`, which calls
// `ProjectionViewModel.selectSong`). If the TV is following a service, the tile asks before leaving it.
// Empty shelves are not drawn. Offline and "nothing shown yet" have their own designed states.
import IHDesign
import IHModels
import SwiftUI

struct TVHomeView: View {
    let viewModel: TVHomeViewModel
    let isFollowingService: Bool
    let leaveService: () async -> Void
    let project: (SongID) async -> ProjectionViewModel.SongResult
    let onProjected: () -> Void

    @AppStorage(TVHomeSettings.ownTVKey) private var ownTV = false
    @State private var pending: SongID?
    @State private var message: String?

    var body: some View {
        NavigationStack {
            content
                .navigationDestination(for: TVBookTile.self) { book in
                    TVSongbookSongsView(book: book, songs: songs(in: book), onPick: request)
                }
        }
        .task { await viewModel.load() }
        .onChange(of: message) { _, text in
            if let text { AccessibilityNotification.Announcement(text).post() }
        }
        .onReceive(NotificationCenter.default.publisher(for: .ihContentScopeDidReset)) { note in
            let reason = note.userInfo?[ContentScopeReset.reasonKey] as? String
            Task { await viewModel.handleScopeReset(reason: reason) }
        }
        .confirmationDialog(
            "This TV is following a service.", isPresented: Binding(get: { pending != nil }, set: { if !$0 { pending = nil } }),
            titleVisibility: .visible
        ) {
            Button("Stop following and show this song") {
                if let id = pending { Task { await leaveService(); await show(id) } }
                pending = nil
            }
            Button("Keep following", role: .cancel) { pending = nil }
        } message: {
            Text("Showing this song will leave the service.")
        }
    }

    @ViewBuilder
    private var content: some View {
        switch viewModel.state {
        case .loading:
            TVHomeStatusView(symbol: "hourglass", title: "Getting your songs ready…", detail: nil, retry: nil)
        case .offline(let reason):
            TVHomeStatusView(symbol: "wifi.slash", title: "Can't reach iHymns",
                             detail: "Check this TV's network. \(reason)", retry: { Task { await viewModel.retry() } })
        case .ready:
            shelfList(viewModel.shelves(ownTV: ownTV))
        }
    }

    private func shelfList(_ shelves: TVHomeShelves) -> some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 48) {
                if let message {
                    Text(message).font(.title3).padding(20)
                        .background(.thinMaterial, in: RoundedRectangle(cornerRadius: 16, style: .continuous))
                        .accessibilityAddTraits(.updatesFrequently)
                }
                if shelves.hasNothingShownYet {
                    Text("Nothing has been shown on this TV yet. Choose a song below, or open Project and press a number.")
                        .font(.title3).foregroundStyle(.secondary)
                }
                if !shelves.continueSongs.isEmpty {
                    TVShelfRow(title: "Continue") { songTiles(shelves.continueSongs) }
                }
                if let sotd = shelves.songOfTheDay {
                    TVShelfRow(title: "Song of the Day") { songTiles([sotd]) }
                }
                if !isFollowingService {
                    // #2580: picked on the TV from the list it already holds (never by the server).
                    TVShelfRow(title: "Shuffle") {
                        Button { Task { await shuffle() } } label: {
                            Label("Random song", systemImage: "shuffle").font(.title3).padding(24)
                        }
                        .buttonStyle(TVTileButtonStyle())
                        .accessibilityHint("Shows a random song on the screen")
                    }
                }
                if !shelves.books.isEmpty {
                    TVShelfRow(title: "Songbooks") {
                        ForEach(shelves.books) { book in
                            NavigationLink(value: book) { TVBookTileView(book: book) }
                                .buttonStyle(TVTileButtonStyle())
                                .accessibilityLabel(book.spokenLabel)
                        }
                    }
                }
                if !shelves.recentlyProjected.isEmpty {
                    TVShelfRow(title: "Recently projected") { songTiles(shelves.recentlyProjected) }
                }
                if !viewModel.isSignedIn {
                    Text(TVSignInText.signedOutSummary + " Open Settings, then Account.")
                        .font(.callout).foregroundStyle(.secondary)
                }
            }
            .padding(60)
        }
    }

    @ViewBuilder
    private func songTiles(_ tiles: [TVSongTile]) -> some View {
        ForEach(tiles) { tile in
            Button { request(tile.songId) } label: { TVSongTileView(tile: tile) }
                .buttonStyle(TVTileButtonStyle())
                .accessibilityLabel(tile.spokenLabel)
                .accessibilityHint("Shows this song on the screen")
        }
    }

    private func shuffle() async {
        let outcome = await viewModel.randomSong()
        if case .song(let song) = outcome { request(song.songId) } else { message = outcome.message }
    }

    private func songs(in book: TVBookTile) -> [TVSongTile] {
        viewModel.songs(inBook: book.abbreviation)
    }

    private func request(_ id: SongID) {
        if isFollowingService { pending = id } else { Task { await show(id) } }
    }

    private func show(_ id: SongID) async {
        message = nil
        switch await project(id) {
        case .shown: onProjected()
        case .unavailable: message = "This song isn't available on this TV."
        case .failed(let text): message = text
        }
    }
}
