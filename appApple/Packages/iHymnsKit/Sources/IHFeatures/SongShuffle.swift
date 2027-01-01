// SongShuffle.swift
// IHFeatures
//
// ELI5: Picks a song at random from the songs this device may show.
//
// DETAILED: #2580 (plan docs/plans/apple-number-shuffle-tabs.md sections 3 and 4). SAFETY (rule #57):
// the pick is made HERE, from the list the server already filtered for this reader (`SongPool`); the
// server is never asked for a random song. Offline, only saved songs are picked. The languages are
// the ones ticked in Search; songs with no language always count. The same song is not picked twice
// running unless it is the only one.
import IHModels

/// What a shuffle came to.
enum ShuffleOutcome: Equatable {
    case song(SongSummary)
    case noSongsInLanguages
    case nothingSaved
    case noSongs

    /// The words shown when there is no song to give.
    var message: String? {
        switch self {
        case .song: nil
        case .noSongsInLanguages: "No songs available in your chosen languages."
        case .nothingSaved: "Save some songs to shuffle without internet."
        case .noSongs: "There are no songs to shuffle yet. Connect to the internet to load the song list."
        }
    }

    /// What VoiceOver says for the song given.
    var spoken: String? {
        guard case .song(let song) = self else { return message }
        let number = song.number.map { ", number \($0)" } ?? ""
        return "Random song: \(song.title), \(song.songbookName)\(number)"
    }
}

enum SongShuffle {
    /// Tags that mean "no language given".
    private static let noLanguage: Set<String> = ["", "und", "zxx"]

    static func pick(
        from pool: SongPool, languages: Set<String> = [], book: String? = nil, current: SongID? = nil,
        using generator: inout some RandomNumberGenerator
    ) -> ShuffleOutcome {
        var songs = pool.songs
        if let book { songs = songs.filter { $0.songbookAbbreviation == book } }
        guard !songs.isEmpty else { return pool.isOffline && pool.savedSongIDs.isEmpty ? .nothingSaved : .noSongs }
        if !languages.isEmpty {
            songs = songs.filter { noLanguage.contains($0.language) || languages.contains($0.language) }
            guard !songs.isEmpty else { return .noSongsInLanguages }
        }
        songs = songs.filter { pool.canOpen($0.songId) }
        guard !songs.isEmpty else { return .nothingSaved }
        let others = songs.filter { $0.songId != current }
        guard let song = (others.isEmpty ? songs : others).randomElement(using: &generator) else { return .noSongs }
        return .song(song)
    }
}

extension AppRootViewModel {
    /// One shuffle over what is held now, with the languages ticked in Search.
    func shuffle(book: String? = nil, current: SongID? = nil) async -> ShuffleOutcome {
        // Until the first load has ended nothing is known about the connection, and the stored list
        // alone would offer songs that cannot be opened offline. So wait for it (#2580).
        switch catalogueLoadState {
        case .idle, .loading: await loadCatalogue()
        case .loaded, .error: break
        }
        let pool = await songPool()
        var generator = SystemRandomNumberGenerator()
        return SongShuffle.pick(from: pool, languages: selectedLanguages, book: book, current: current, using: &generator)
    }
}
