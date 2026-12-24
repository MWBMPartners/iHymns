// RemoteWordSearchTests.swift
// IHFeaturesTests
//
// ELI5: Checks the phone remote's word search: it waits for enough letters, and a server answer is
// shown only for songs the phone's own (already filtered) list holds. (#2346, rule #57)
import Foundation
import Testing
@testable import IHFeatures
@testable import IHModels

@Suite("RemoteWordSearch (#2346)")
struct RemoteWordSearchTests {
    private func song(_ n: Int, _ title: String) -> SongSummary {
        SongSummary(songId: SongID(songbookAbbreviation: "MP", number: n), title: title, songbookAbbreviation: "MP", number: n, songbookName: "MP")
    }

    @Test("the server is asked only after three characters")
    func minimum() {
        #expect(!RemoteWordSearch.shouldAskServer("ab"))
        #expect(!RemoteWordSearch.shouldAskServer("  a "))
        #expect(RemoteWordSearch.shouldAskServer("how"))
    }

    @Test("a server hit the catalogue does not hold is never shown, and local hits are not repeated")
    func filtered() {
        let visible = song(1, "Amazing Grace"), alsoVisible = song(2, "Other"), hidden = song(3, "Hidden")
        let merged = RemoteWordSearch.merge(local: [visible], server: [visible, hidden, alsoVisible], catalogue: [visible, alsoVisible])
        #expect(merged.map(\.songId) == [alsoVisible.songId])
    }
}
