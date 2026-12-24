// AppRootViewModel+SiriSearch.swift
// IHFeatures/AppIntents
//
// ELI5: The one call the Siri/Shortcuts song search makes: "find songs for these words", using the
// device's list and, when there is signal, the server's search that also looks inside lyrics.
//
// DETAILED (#2347, V1). The rule is `SiriSongSearch` (pure); this only supplies the two sources. The
// server call is `APIClient.search`, which sends no `lyrics=` flag, so the server's default for direct
// callers (lyrics ON) applies (`api.php` `case 'search'`). Never throws.
#if os(iOS) || os(macOS) || os(visionOS)
import IHModels

extension AppRootViewModel {
    public func songsForSiriSearch(_ words: String) async -> [SongSummary] {
        let catalogue = await songSummariesForIntents()
        let client = apiClient
        return await SiriSongSearch.search(words: words, catalogue: catalogue) { query in
            try await client.search(query: query, limit: SiriSongSearch.resultLimit)
        }
    }
}
#endif
