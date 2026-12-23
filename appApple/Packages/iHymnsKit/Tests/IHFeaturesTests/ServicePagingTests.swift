// ServicePagingTests.swift
// IHFeaturesTests
//
// ELI5: Checks the rules for paging through a set list in a service: "3 of 7",
// the ends, a song that appears twice, a re-ordered or shortened list, the
// public-domain title rule and the "Swipe to change song" default.
import Foundation
import Testing
import IHModels
@testable import IHFeatures

@Suite("ServicePaging (#2305 A2)")
struct ServicePagingTests {
    private func id(_ raw: String) -> SongID { SongID(rawValue: raw)! }
    private var a: SongID { id("HYM-0001") }
    private var b: SongID { id("HYM-0002") }
    private var c: SongID { id("HYM-0003") }

    @Test("label, steps and the two ends")
    func stepsAndEnds() throws {
        var p = try #require(ServicePaging(songIds: [a, b, c], songId: a, slot: 0))
        #expect(p.positionLabel == "1 of 3")
        #expect(p.step(.previous) == .atStart)
        #expect(p.step(.next) == .moved)
        #expect(p.positionLabel == "2 of 3")
        #expect(p.step(.next) == .moved)
        #expect(p.step(.next) == .atEnd)
        #expect(p.nextLine(title: "x") == "Last song")
    }

    @Test("a repeated song opens at the tapped copy, not the first")
    func repeatedSongSlot() throws {
        let p = try #require(ServicePaging(songIds: [a, b, a], songId: a, slot: 2))
        #expect(p.index == 2)
        #expect(p.currentCopy == 1)
        #expect(p.pageKey != ServicePaging(songIds: [a, b, a], songId: a, slot: 0)!.pageKey)
        // A slot that no longer holds the song is not trusted.
        #expect(ServicePaging(songIds: [a, b, a], songId: b, slot: 2)!.index == 1)
        #expect(ServicePaging(songIds: [a, b], songId: c, slot: nil) == nil)
    }

    @Test("stepping through a repeated song visits both copies")
    func repeatedSongSteps() throws {
        var p = try #require(ServicePaging(songIds: [a, a, b], songId: a, slot: 0))
        #expect(p.step(.next) == .moved)
        #expect(p.currentSongId == a && p.index == 1)
    }

    @Test("reorder keeps the person on their own copy")
    func reorderKeepsCopy() throws {
        var p = try #require(ServicePaging(songIds: [a, b, a], songId: a, slot: 2))
        #expect(p.reconcile(to: [a, a, b]) == .moved)
        #expect(p.index == 1)           // the SECOND copy of a, never the first
        #expect(p.currentCopy == 1)
        #expect(p.reconcile(to: [a, a, b]) == .same)
    }

    @Test("a different number of copies uses the copy nearest the old slot")
    func copiesChanged() throws {
        var p = try #require(ServicePaging(songIds: [a, b, c, a], songId: a, slot: 3))
        #expect(p.reconcile(to: [a, b, a, c, a]) == .moved)
        #expect(p.index == 2)           // slots 2 and 4 are equally near slot 3: the earlier one wins
        var q = try #require(ServicePaging(songIds: [a, b, c, a], songId: a, slot: 3))
        #expect(q.reconcile(to: [a, b, c, c, a]) == .moved)  // same number of copies: the second copy, wherever it went
        #expect(q.index == 4)
    }

    @Test("a removed song is never replaced by a guessed neighbour")
    func removedSong() throws {
        var p = try #require(ServicePaging(songIds: [a, b, c], songId: b, slot: 1))
        #expect(p.reconcile(to: [a, c]) == .removed)
        #expect(p.isDetached)
        #expect(p.currentSongId == b)
        #expect(p.songIds == [a, b, c])
    }

    @Test("next line and the changed-order note")
    func lines() throws {
        let p = try #require(ServicePaging(songIds: [a, b, c], songId: a, slot: 0))
        #expect(p.nextLine(title: "Amazing Grace") == "Next: Amazing Grace")
        #expect(p.nextLine(title: nil) == "Next: song 2 of 3")
        #expect(p.orderChangedNote(title: "X") == "Order changed: Next is now X")
        #expect(p.orderChangedNote(title: nil) == "Order changed: Next is now song 2 of 3")
    }

    @Test("public-domain scope hides a title unless the song is in the catalogue this device holds")
    func titleVisibility() {
        #expect(ServicePaging.visibleTitle("T", songId: a, scope: .publicDomain, catalogueIds: [a]) == "T")
        #expect(ServicePaging.visibleTitle("T", songId: a, scope: .publicDomain, catalogueIds: [b]) == nil)
        #expect(ServicePaging.visibleTitle("T", songId: a, scope: .publicDomain, catalogueIds: nil) == nil)
        #expect(ServicePaging.visibleTitle("T", songId: a, scope: .licensed, catalogueIds: nil) == "T")
        #expect(ServicePaging.visibleTitle("T", songId: a, scope: nil, catalogueIds: nil) == "T")
    }

    @Test("Swipe to change song starts on and remembers the choice")
    func swipeSetting() throws {
        let suite = "ServicePagingTests-\(UUID().uuidString)"
        let defaults = try #require(UserDefaults(suiteName: suite))
        defer { defaults.removePersistentDomain(forName: suite) }
        let store = IHSettingsStore(defaults: defaults)
        #expect(store.swipeToChangeSong)
        store.swipeToChangeSong = false
        #expect(!IHSettingsStore(defaults: defaults).swipeToChangeSong)
    }

    @Test("a saved pager request from before slots existed still opens")
    func oldRequestDecodes() throws {
        let request = SongPagerRequest(songId: a, context: SongNavigationContext(songIds: [a]), setlistId: "s", slot: 0)
        var object = try #require(JSONSerialization.jsonObject(with: JSONEncoder().encode(request)) as? [String: Any])
        object.removeValue(forKey: "slot")
        let old = try JSONSerialization.data(withJSONObject: object)
        #expect(try JSONDecoder().decode(SongPagerRequest.self, from: old).slot == nil)
    }
}
