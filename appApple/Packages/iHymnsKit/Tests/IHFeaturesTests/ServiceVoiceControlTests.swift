// ServiceVoiceControlTests.swift
// IHFeaturesTests
//
// ELI5: Siri / Shortcuts "next", "previous" and "what is next" move the SAME pager the buttons move, say
// "no service is open" when there is none (and move nothing), and never speak a title the build may not show.
// (#2305 phase A5; D-017..D-020)
import Foundation
import Testing
@testable import IHFeatures
@testable import IHLive
@testable import IHModels

@MainActor
@Suite("Service voice controls (#2305 A5)")
struct ServiceVoiceControlTests {
    private func pager() throws -> ServicePaging {
        let ids = ["MP-1", "MP-2", "MP-3"].compactMap { SongID(rawValue: $0) }
        return try #require(ServicePaging(songIds: ids, songId: ids[0], slot: 0))
    }

    /// Same wiring the real pager does: one stepper that moves a ServicePaging and publishes the place.
    private func wire(_ hub: RemoteControlRelayHub, titles: [Int: String]) throws -> WatchServiceHubTests.Box {
        let box = WatchServiceHubTests.Box(paging: try pager())
        func publish() { hub.publishService(box.paging.watchRun(nextTitle: titles[box.paging.index + 1])) }
        hub.registerServiceStepper { step in
            let result = box.paging.step(step == .next ? .next : .previous)
            publish()
            return result
        }
        publish()
        return box
    }

    @Test("With no service open a step moves nothing and says so")
    func noService() {
        let hub = RemoteControlRelayHub()
        #expect(hub.performServiceStep(.next) == .noService)
        #expect(hub.performServiceStep(.previous) == .noService)
        #expect(ServiceVoiceControl.reply(forStep: .noService) == .noService)
        #expect(ServiceVoiceControl.reply(forLook: nil) == .noService)
    }

    @Test("Next goes through the same stepper and answers with the new place")
    func nextMoves() throws {
        let hub = RemoteControlRelayHub()
        let box = try wire(hub, titles: [1: "Amazing Grace", 2: "How Great"])
        let reply = ServiceVoiceControl.reply(forStep: hub.performServiceStep(.next))
        #expect(box.paging.index == 1)
        #expect(reply == .place(position: 2, total: 3, nextLine: "Next: How Great"))
    }

    @Test("Previous goes back; at the ends nothing moves and it says why")
    func edges() throws {
        let hub = RemoteControlRelayHub()
        let box = try wire(hub, titles: [:])
        #expect(ServiceVoiceControl.reply(forStep: hub.performServiceStep(.previous)) == .atStart)
        #expect(box.paging.index == 0)
        _ = hub.performServiceStep(.next)
        _ = hub.performServiceStep(.next)
        #expect(ServiceVoiceControl.reply(forStep: hub.performServiceStep(.next)) == .atEnd)
        #expect(box.paging.index == 2)
        #expect(ServiceVoiceControl.reply(forStep: hub.performServiceStep(.previous)) == .place(position: 2, total: 3, nextLine: "Next: song 3 of 3"))
    }

    @Test("A title that may not be shown is never spoken: the line says song N of M")
    func hiddenTitle() throws {
        let hub = RemoteControlRelayHub()
        _ = try wire(hub, titles: [:])   // the pager passes nil for a title it may not show
        let reply = ServiceVoiceControl.reply(forLook: hub.serviceRun)
        #expect(reply == .place(position: 1, total: 3, nextLine: "Next: song 2 of 3"))
    }

    @Test("What is next looks without moving")
    func lookDoesNotMove() throws {
        let hub = RemoteControlRelayHub()
        let box = try wire(hub, titles: [1: "Amazing Grace"])
        let reply = ServiceVoiceControl.reply(forLook: hub.serviceRun)
        #expect(reply == .place(position: 1, total: 3, nextLine: "Next: Amazing Grace"))
        #expect(box.paging.index == 0)
    }

    @Test("A move whose place is not yet published still answers honestly")
    func unknownPlace() {
        #expect(ServiceVoiceControl.reply(forStep: .moved(nil)) == .movedUnknownPlace)
    }

    @Test("Closing the pager clears the stepper, so a later request says no service")
    func closedPager() throws {
        let hub = RemoteControlRelayHub()
        _ = try wire(hub, titles: [:])
        hub.clearService()
        #expect(hub.performServiceStep(.next) == .noService)
        #expect(ServiceVoiceControl.reply(forLook: hub.serviceRun) == .noService)
    }
}
