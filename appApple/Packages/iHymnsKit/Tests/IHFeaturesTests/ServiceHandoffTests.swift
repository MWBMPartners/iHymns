// ServiceHandoffTests.swift
// IHFeaturesTests
//
// ELI5: Handing a service to another device carries only the set list id and the slot; the other
// device finds the song in its OWN copy, and never starts anything it cannot find. (#2305 phase A6)
import Foundation
import Testing
@testable import IHFeatures
@testable import IHModels

@Suite("Service handoff (#2305 A6)")
struct ServiceHandoffTests {
    private func entry(_ id: String) -> SetlistSongEntry {
        SetlistSongEntry(songId: SongID(rawValue: id)!, title: "Secret title", songbookAbbreviation: "MP", number: 1)
    }

    private func list(_ id: String, _ songs: [String]) -> Setlist {
        Setlist(id: id, name: "Sunday", songs: songs.map(entry), createdAt: nil, updatedAt: nil)
    }

    @Test func userInfoCarriesOnlyIdAndSlot() {
        let info = ServiceHandoff.userInfo(setlistId: "slist-4f9a2c1b", slot: 2)
        #expect(Set(info.keys) == ["setlistId", "slot"])
    }

    @Test func roundTrips() {
        let info = ServiceHandoff.userInfo(setlistId: "slist-4f9a2c1b", slot: 2)
        #expect(ServiceHandoff.target(from: info) == .init(setlistId: "slist-4f9a2c1b", slot: 2))
    }

    @Test func refusesOddData() {
        #expect(ServiceHandoff.target(from: nil) == nil)
        #expect(ServiceHandoff.target(from: [:]) == nil)
        #expect(ServiceHandoff.target(from: ["setlistId": "a b", "slot": 1]) == nil)
        #expect(ServiceHandoff.target(from: ["setlistId": "../x", "slot": 1]) == nil)
        #expect(ServiceHandoff.target(from: ["setlistId": "", "slot": 1]) == nil)
        #expect(ServiceHandoff.target(from: ["setlistId": String(repeating: "a", count: 65), "slot": 1]) == nil)
        #expect(ServiceHandoff.target(from: ["setlistId": "slist-1", "slot": -1]) == nil)
        #expect(ServiceHandoff.target(from: ["setlistId": "slist-1", "slot": 10_000]) == nil)
        #expect(ServiceHandoff.target(from: ["setlistId": "slist-1", "slot": "2"]) == nil)
        #expect(ServiceHandoff.target(from: ["setlistId": 5, "slot": 2]) == nil)
    }

    @Test func placesBySlotEvenWhenASongRepeats() {
        let lists = [list("slist-1", ["MP-1", "MP-2", "MP-1"])]
        let r = ServiceHandoff.resolve(.init(setlistId: "slist-1", slot: 2), in: lists)
        #expect(r == .openService(songId: SongID(rawValue: "MP-1")!, slot: 2))
    }

    @Test func honoursAReorderMadeOnThisDevice() {
        let lists = [list("slist-1", ["MP-3", "MP-2", "MP-1"])]
        let r = ServiceHandoff.resolve(.init(setlistId: "slist-1", slot: 0), in: lists)
        #expect(r == .openService(songId: SongID(rawValue: "MP-3")!, slot: 0))
    }

    @Test func slotNoLongerThereOpensTheSetListOnly() {
        let r = ServiceHandoff.resolve(.init(setlistId: "slist-1", slot: 5), in: [list("slist-1", ["MP-1"])])
        #expect(r == .openSetlist("slist-1"))
    }

    @Test func missingOrSignedOutStartsNothing() {
        #expect(ServiceHandoff.resolve(.init(setlistId: "slist-9", slot: 0), in: []) == .missing)
        #expect(ServiceHandoff.resolve(.init(setlistId: "slist-9", slot: 0), in: [list("slist-1", ["MP-1"])]) == .missing)
    }
}
