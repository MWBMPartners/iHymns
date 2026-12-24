// SearchSongsIntent.swift
// IHFeatures/AppIntents
//
// ELI5: "Search iHymns for how sweet the sound". Siri hears some words, we look for songs with those
// words. One clear match opens that song; otherwise our own search screen opens with the words filled in
// and the person picks.
//
// DETAILED (#2347, V1; D-044). `ShowInAppSearchResultsIntent` is Apple's own "show search results" intent
// (https://developer.apple.com/documentation/appintents/showinappsearchresultsintent): Siri passes the
// words as `criteria.term`. It is the most dependable route because our screen shows the choices. Results
// come ONLY through `songsForSiriSearch` (the filtered search; rule #57). The words are not stored or
// logged here. `perform()` touches `@Dependency`, so it is not unit-tested (folder house rule);
// `SiriSongSearchTests` covers the rule it uses.
#if os(iOS) || os(macOS) || os(visionOS)
import AppIntents

public struct SearchSongsIntent: ShowInAppSearchResultsIntent {
    public static let title: LocalizedStringResource = "Search for a Song"
    public static let searchScopes: [StringSearchScope] = [.general]

    @Parameter(title: "Words")
    public var criteria: StringSearchCriteria

    @Dependency private var navigationState: AppNavigationState
    @Dependency private var rootViewModel: AppRootViewModel

    public init() {}

    @MainActor
    public func perform() async throws -> some IntentResult {
        let words = criteria.term.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !words.isEmpty else { throw AppIntentGateError.songNotFound }
        let results = await rootViewModel.songsForSiriSearch(words)
        switch SiriSongSearch.outcome(for: results) {
        case .openSong(let id):
            navigationState.pendingDeepLink = .song(id)
        case .showSearch:
            rootViewModel.searchText = words
            navigationState.selectedSection = .search
        }
        return .result()
    }
}
#endif
