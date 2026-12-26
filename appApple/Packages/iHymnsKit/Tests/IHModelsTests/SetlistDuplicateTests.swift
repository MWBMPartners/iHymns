// SetlistDuplicateTests.swift
// IHModelsTests
//
// ELI5: Checks a copy of a set list has a new id, a "Copy of ..." name, the same songs, and nothing else.
//
// DETAILED: #2300 phase A5 (web #2291 rules). The extras (where the server keeps a share link, collaborators,
// the schedule, an expiry date and the service plan) must NOT be copied; a song's own extras (the leader's
// private notes) are the person's own and ARE copied.
import Foundation
import Testing
@testable import IHModels

@Suite("Duplicating a set list (#2300 A5)")
struct SetlistDuplicateTests {
    private func original() throws -> Setlist {
        let id = try #require(SongID(rawValue: "MP-1"))
        let entry = SetlistSongEntry(songId: id, title: "One", songbookAbbreviation: "MP", number: 1, arrangement: [0, 1], extras: ["notes": .string("slow")])
        return Setlist(
            id: "slist-orig", name: "Sunday", songs: [entry], createdAt: "2026-01-01 00:00:00", updatedAt: "2026-01-02 00:00:00",
            extras: ["shareId": .string("abcd1234"), "collaborators": .array([.string("x")]), "schedule": .string("weekly"), "expiresAt": .string("2027-01-01 00:00:00"), "plan": .string("p")]
        )
    }

    @Test("The copy has a new id, a copied name, the songs, and no extras or times")
    func copyCarriesOnlyNameAndSongs() throws {
        let source = try original()
        let copy = source.duplicate(existingNames: [source.name])
        #expect(copy.id != source.id)
        #expect(copy.id.hasPrefix("slist-"))
        #expect(copy.name == "Copy of Sunday")
        #expect(copy.songs == source.songs)
        #expect(copy.songs.first?.extras["notes"] != nil)
        #expect(copy.extras.isEmpty)
        #expect(copy.createdAt == nil && copy.updatedAt == nil)
        // The encoded copy never mentions a share link, helpers, schedule or expiry.
        let text = String(decoding: try JSONEncoder().encode(copy), as: UTF8.self)
        for word in ["shareId", "collaborators", "schedule", "expiresAt"] { #expect(!text.contains(word)) }
        // The original is untouched.
        #expect(source.extras.count == 5)
    }

    @Test("Names count up until unused, ignoring capitals, and stay within 200 characters")
    func copyNames() {
        #expect(Setlist.copyName(of: "A", existingNames: ["A"]) == "Copy of A")
        #expect(Setlist.copyName(of: "A", existingNames: ["A", "copy of a"]) == "Copy of A 2")
        #expect(Setlist.copyName(of: "A", existingNames: ["Copy of A", "Copy of A 2"]) == "Copy of A 3")
        #expect(Setlist.copyName(of: "  ", existingNames: []) == "Copy of Untitled")
        let long = String(repeating: "x", count: 300)
        #expect(Setlist.copyName(of: long, existingNames: []).count <= Setlist.maximumNameLength)
        #expect(Setlist.copyName(of: long, existingNames: [Setlist.copyName(of: long, existingNames: [])]).count <= Setlist.maximumNameLength)
    }
}
