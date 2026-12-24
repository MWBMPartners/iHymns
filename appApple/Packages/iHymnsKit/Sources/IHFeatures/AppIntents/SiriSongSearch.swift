// SiriSongSearch.swift
// IHFeatures/AppIntents
//
// ELI5: How Siri and Shortcuts find a song from words you say. The song's own title, number and book come
// first; songs that only contain the words in their lyrics come after, in the order the server gives them.
// If there is no signal, or the server is slow, you still get the title/number/book answers.
//
// DETAILED (#2347, V1; D-044). Pure functions, no `AppDependencyManager`, so the whole rule is unit-tested
// (`SiriSongSearchTests`). Hidden songs are never offered (rule #57): the local list comes from the
// already-scoped catalogue index, and the server's own search is scoped by `includes/pd_scope.php`. As a
// second wall, when the local catalogue is known, a server hit that is NOT in it is dropped, so a server
// that answered with a wider scope than this device's could not leak a song into Siri. This file does not
// know about any tier or licence; it only trusts the two scoped sources.
#if os(iOS) || os(macOS) || os(visionOS)
import Foundation
import IHModels

enum SiriSongSearch {
    /// Siri and the Shortcuts picker show a short list, never a screenful.
    static let resultLimit = 8
    /// How long the server search may take before we answer from the device alone.
    static let serverTimeout: Duration = .seconds(3)

    /// What to do with the answers.
    enum Outcome: Equatable {
        /// Exactly one match: open that song.
        case openSong(SongID)
        /// Zero or several: show our own search screen with the words filled in, so the person picks.
        case showSearch
    }

    static func outcome(for results: [SongSummary]) -> Outcome {
        results.count == 1 ? .openSong(results[0].songId) : .showSearch
    }

    /// Title (and number, book) matches first, best title match first; then server hits (lyrics) in server order.
    /// - Parameters:
    ///   - local: the device's own list, already matched by title/number/book (`songsMatching`).
    ///   - catalogue: the whole scoped list on the device; empty means "unknown" (nothing to check against).
    ///   - server: hits from the server search, in the server's order; empty when offline or too slow.
    static func merge(words: String, local: [SongSummary], catalogue: [SongSummary], server: [SongSummary],
                      limit: Int = resultLimit) -> [SongSummary] {
        let needle = words.trimmingCharacters(in: .whitespacesAndNewlines).lowercased()
        let rankedLocal = local.enumerated().sorted { a, b in
            let ra = titleRank(a.element.title, needle), rb = titleRank(b.element.title, needle)
            return ra != rb ? ra < rb : a.offset < b.offset
        }.map(\.element)

        let known = Set(catalogue.map(\.songId))
        var seen = Set<SongID>()
        var out: [SongSummary] = []
        for song in rankedLocal where seen.insert(song.songId).inserted { out.append(song) }
        for song in server where (known.isEmpty || known.contains(song.songId)) && seen.insert(song.songId).inserted {
            out.append(song)
        }
        return Array(out.prefix(limit))
    }

    /// 0 exact title, 1 title starts with the words, 2 anything else (number, book, or title contains them).
    private static func titleRank(_ title: String, _ needle: String) -> Int {
        let t = title.lowercased()
        if t == needle { return 0 }
        if t.hasPrefix(needle) { return 1 }
        return 2
    }

    /// The whole search: the device first (instant, offline), then the server with a short time-out.
    /// `serverSearch` is a closure so a test can make it fail, hang, or return hidden songs.
    static func search(words: String, catalogue: [SongSummary],
                       serverSearch: @escaping @Sendable (String) async throws -> [SongSummary],
                       timeout: Duration = serverTimeout) async -> [SongSummary] {
        let trimmed = words.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !trimmed.isEmpty else { return [] }
        let local = AppRootViewModel.songsMatching(trimmed, in: catalogue)
        let server = await withTimeout(timeout) { try await serverSearch(trimmed) } ?? []
        return merge(words: trimmed, local: local, catalogue: catalogue, server: server)
    }

    /// Runs `operation`; gives `nil` if it throws or takes longer than `limit`.
    static func withTimeout<T: Sendable>(_ limit: Duration, _ operation: @escaping @Sendable () async throws -> T) async -> T? {
        await withTaskGroup(of: T?.self) { group in
            group.addTask { try? await operation() }
            group.addTask { try? await Task.sleep(for: limit); return nil }
            let first = await group.next() ?? nil
            group.cancelAll()
            return first
        }
    }
}
#endif
