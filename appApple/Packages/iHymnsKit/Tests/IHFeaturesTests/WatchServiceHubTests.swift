// WatchServiceHubTests.swift
// IHFeaturesTests
//
// ELI5: A watch Next/Previous moves the phone's set-list pager, the answer already shows the new place, and a
// watch never learns a title the build may not show. (#2305 phase A4; D-017..D-020)
import Foundation
import Testing
@testable import IHFeatures
@testable import IHLive
@testable import IHModels

@MainActor
@Suite("RemoteControlRelayHub — set-list service (#2305 A4)")
struct WatchServiceHubTests {
    private func pager() throws -> ServicePaging {
        let ids = ["MP-1", "MP-2", "MP-3"].compactMap { SongID(rawValue: $0) }
        return try #require(ServicePaging(songIds: ids, songId: ids[0], slot: 0))
    }

    /// A stand-in for the pager view: keeps a ServicePaging and publishes after each step, as the real one does.
    private func wire(_ hub: RemoteControlRelayHub, paging start: ServicePaging, titles: [Int: String]) -> Box {
        let box = Box(paging: start)
        func publish() { hub.publishService(box.paging.watchRun(nextTitle: titles[box.paging.index + 1])) }
        hub.registerServiceStepper { step in
            let result = box.paging.step(step == .next ? .next : .previous)
            publish()
            return result
        }
        publish()
        return box
    }

    final class Box { var paging: ServicePaging; init(paging: ServicePaging) { self.paging = paging } }

    @Test("Next moves the pager and the reply already carries the new place")
    func nextMoves() async throws {
        let hub = RemoteControlRelayHub()
        let box = wire(hub, paging: try pager(), titles: [1: "Amazing Grace", 2: "How Great"])
        let reply = await hub.handle(.serviceNext)
        #expect(reply.outcome == .forwarded)
        #expect(box.paging.index == 1)
        #expect(reply.snapshot.service?.position == 2)
        #expect(reply.snapshot.service?.nextLine == "Next: How Great")
    }

    @Test("At the ends the watch is told honestly and nothing moves")
    func edges() async throws {
        let hub = RemoteControlRelayHub()
        let box = wire(hub, paging: try pager(), titles: [:])
        let back = await hub.handle(.servicePrevious)
        #expect(back.outcome == .failed && back.reason == .atStart && box.paging.index == 0)
        _ = await hub.handle(.serviceNext)
        let last = await hub.handle(.serviceNext)
        #expect(last.outcome == .forwarded)
        let past = await hub.handle(.serviceNext)
        #expect(past.reason == .atEnd && box.paging.index == 2)
        #expect(past.snapshot.service?.nextLine == "Last song")
    }

    @Test("With no title given (a limited build) the watch only ever sees 'Next: song N of M'")
    func noTitleReachesTheWatch() async throws {
        let hub = RemoteControlRelayHub()
        _ = wire(hub, paging: try pager(), titles: [:])
        let line = hub.lastMerged.service?.nextLine
        #expect(line == "Next: song 2 of 3")
    }

    @Test("Closing the pager clears the place, and a later step says no service is open")
    func closeClears() async throws {
        let hub = RemoteControlRelayHub()
        _ = wire(hub, paging: try pager(), titles: [:])
        hub.clearService()
        #expect(hub.lastMerged.service == nil)
        let reply = await hub.handle(.serviceNext)
        #expect(reply.outcome == .failed && reply.reason == .noService)
    }

    @Test("A service step never reaches a TV: it works with no TV paired")
    func worksWithoutTV() async throws {
        let hub = RemoteControlRelayHub()
        _ = wire(hub, paging: try pager(), titles: [:])
        #expect(hub.lastMerged.phase == .noSavedTV)
        let reply = await hub.handle(.serviceNext)
        #expect(reply.outcome == .forwarded)
    }
}
