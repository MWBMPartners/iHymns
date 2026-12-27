// SetlistUndoStoreTests.swift
// IHPersistenceTests
//
// ELI5: Checks that deleting a set list is saved at once, and that Undo puts back exactly what was there, and only
// when the delete has not been sent or replaced since.
//
// DETAILED: #2300, D-065 rule A, store half. Each test names the change that must turn it red.
import Foundation
import Testing
@testable import IHPersistence
import IHModels

@Suite("Set-list delete and Undo in the store (#2300, D-065)")
struct SetlistUndoStoreTests {
    private func seed(_ store: OfflineStore, owner: SavedOwner, id: String = "slist-a") async throws {
        let song = try #require(SongID(rawValue: "MP-1"))
        _ = try await store.editSetlist(owner: owner, setlistId: id) { _ in
            .save(Setlist(id: id, name: "Sunday", songs: [SetlistSongEntry(songId: song, title: "One", songbookAbbreviation: "MP", number: 1)]))
        }
    }

    @Test("a delete is saved at once as a marked removal and gives a receipt (red if the removal is not marked)")
    func removalIsMarked() async throws {
        let store = try OfflineStore(path: nil)
        let owner = SavedOwner.account(7)
        try await seed(store, owner: owner)
        let result = try await store.removeSetlistForUndo(owner: owner, setlistId: "slist-a")
        #expect(result.receipt != nil)
        #expect(result.snapshot.setlists.isEmpty)
        let rows = try await store.savedSetlistRows(owner: owner)
        #expect(rows.count == 1 && rows[0].isRemoved && rows[0].isMarked)
    }

    @Test("a list that does not exist gives no receipt")
    func noRowNoReceipt() async throws {
        let store = try OfflineStore(path: nil)
        let result = try await store.removeSetlistForUndo(owner: .account(7), setlistId: "slist-none")
        #expect(result.receipt == nil)
    }

    @Test("Undo restores content, mark and time, so nothing is sent (red if Undo saves a new edit)")
    func undoRestoresExactly() async throws {
        let store = try OfflineStore(path: nil)
        let owner = SavedOwner.account(7)
        try await seed(store, owner: owner)
        let before = try #require(try await store.savedSetlistRows(owner: owner).first)
        let receipt = try #require(try await store.removeSetlistForUndo(owner: owner, setlistId: "slist-a").receipt)
        let snapshot = try #require(try await store.restoreSetlist(receipt))
        #expect(snapshot.setlists.map(\.id) == ["slist-a"])
        let after = try #require(try await store.savedSetlistRows(owner: owner).first)
        #expect(after.isRemoved == false)
        #expect(after.changeId == before.changeId)
        #expect(after.editedAt == before.editedAt)
        #expect(after.setlist == before.setlist)
    }

    @Test("Undo changes nothing once the removal was sent or replaced (red if the mark check is dropped)")
    func undoRefusedAfterChange() async throws {
        let store = try OfflineStore(path: nil)
        let owner = SavedOwner.account(7)
        try await seed(store, owner: owner)
        let receipt = try #require(try await store.removeSetlistForUndo(owner: owner, setlistId: "slist-a").receipt)
        // A later edit gives the removed row a new mark (as a re-created list with the same id would).
        _ = try await store.editSetlist(owner: owner, setlistId: "slist-a") { _ in .save(Setlist(id: "slist-a", name: "New")) }
        #expect(try await store.restoreSetlist(receipt) == nil)
        #expect(try await store.savedSetlistRows(owner: owner).first?.setlist.name == "New")
        // The re-created list is deleted again: a different removal, so the first receipt still must not apply.
        _ = try await store.editSetlist(owner: owner, setlistId: "slist-a") { _ in .remove }
        #expect(try await store.restoreSetlist(receipt) == nil)
        #expect(try await store.savedSetlistRows(owner: owner).first?.isRemoved == true)
    }

    @Test("a device-only list has no row after a delete, and Undo inserts it again if the id is free")
    func deviceOnly() async throws {
        let store = try OfflineStore(path: nil)
        try await seed(store, owner: .device)
        let receipt = try #require(try await store.removeSetlistForUndo(owner: .device, setlistId: "slist-a").receipt)
        #expect(try await store.savedSetlistRows(owner: .device).isEmpty)
        #expect(try await store.restoreSetlist(receipt) != nil)
        #expect(try await store.savedSetlistRows(owner: .device).count == 1)
        // Taken again by a new list: Undo leaves it alone.
        let again = try #require(try await store.removeSetlistForUndo(owner: .device, setlistId: "slist-a").receipt)
        try await seed(store, owner: .device)
        #expect(try await store.restoreSetlist(again) == nil)
    }
}
