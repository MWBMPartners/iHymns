// FavoritesSyncOutcomeTests.swift
// IHAPITests
//
// ELI5: Checks that the answer to a favourites send says whether the site saved it, only read it (saving paused),
// or took only part of it.
import Foundation
import Testing
@testable import IHAPI

@Suite("favorites_sync answer flags")
struct FavoritesSyncOutcomeTests {
    @Test("A normal answer reads as saved and complete")
    func normalAnswer() throws {
        let outcome = try APIClient.decodeFavoritesOutcome(from: Data(#"{"favorites":[{"id":"MP-0001","tags":[]}],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
        #expect(outcome.favorites.count == 1)
        #expect(!outcome.readOnly)
        #expect(!outcome.truncated)
    }

    @Test("A read-only answer is told apart from a saved one")
    func readOnlyAnswer() throws {
        let outcome = try APIClient.decodeFavoritesOutcome(from: Data(#"{"favorites":[],"syncedAt":null,"truncated":false,"cap":500,"readOnly":true}"#.utf8))
        #expect(outcome.readOnly)
    }

    @Test("An answer that took only part of the request says so")
    func truncatedAnswer() throws {
        let outcome = try APIClient.decodeFavoritesOutcome(from: Data(#"{"favorites":[],"truncated":true,"cap":500}"#.utf8))
        #expect(outcome.truncated)
        #expect(FavoritesSyncOutcome.requestLimit == 500)
    }

    @Test("A body with no favourites list is a decoding error")
    func badBody() {
        #expect(throws: APIError.self) { try APIClient.decodeFavoritesOutcome(from: Data(#"{"ok":true}"#.utf8)) }
    }
}
