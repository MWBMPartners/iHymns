// NowSingingServiceRunTests.swift
// IHLiveActivityTests
//
// ELI5: The Lock Screen card can now say "Song 3 of 7 · Next: Amazing Grace" while a leader pages through a
// set list (#2305 phase A3). These tests check the little pieces: the numbers must make sense, the line is
// left out of the shared message when there is no service, and the card-building code carries it through.
//
// Whether a title may be shown at all (public-domain scope, D-017..D-020) is decided BEFORE this type, by
// `ServicePaging.visibleTitle`; see `ServicePagingTests` and `tests/test-apple-live-activity-service.js`.

import Foundation
import Testing
@testable import IHLiveActivity

@Suite("Live Activity service line (#2305 A3)")
struct NowSingingServiceRunTests {

    @Test("a valid place gives the plain 'Song 3 of 7' text")
    func positionText() throws {
        let run = try #require(NowSingingActivityAttributes.ServiceRun(position: 3, total: 7, nextLine: "Next: Amazing Grace"))
        #expect(run.positionText == "Song 3 of 7")
    }

    @Test("numbers that make no sense give no service line", arguments: [(0, 7), (8, 7), (1, 0), (-1, 3)])
    func rejectsBadNumbers(position: Int, total: Int) {
        #expect(NowSingingActivityAttributes.ServiceRun(position: position, total: total, nextLine: "x") == nil)
    }

    @Test("with no service the encoded message has no 'service' key at all")
    func absentWhenNil() throws {
        let state = NowSingingActivityAttributes.ContentState(
            songId: "MP-1", songTitle: "t", componentIndex: nil, displayState: "live", revision: 1, isLive: true
        )
        let json = try #require(JSONSerialization.jsonObject(with: JSONEncoder().encode(state)) as? [String: Any])
        #expect(json["service"] == nil)
    }

    @Test("a service line survives encode then decode")
    func roundTrips() throws {
        let run = try #require(NowSingingActivityAttributes.ServiceRun(position: 2, total: 5, nextLine: "Last song"))
        let state = NowSingingActivityAttributes.ContentState(
            songId: "MP-1", songTitle: "t", componentIndex: nil, displayState: "live", revision: 2, isLive: true, service: run
        )
        let back = try JSONDecoder().decode(NowSingingActivityAttributes.ContentState.self, from: JSONEncoder().encode(state))
        #expect(back == state)
        #expect(back.service?.nextLine == "Last song")
    }

    @Test("the reducer puts the service line on both a start and an update, and clears it when it goes")
    func reducerCarriesService() throws {
        let run = try #require(NowSingingActivityAttributes.ServiceRun(position: 1, total: 3, nextLine: "Next: song 2 of 3"))
        var ctx = NowSingingHostContext(sessionCode: "ABC", sessionId: 1, songId: "MP-1", songTitle: nil, componentIndex: nil, revision: 0)
        ctx.service = run
        guard case .start(_, let started) = NowSingingActivityReducer.command(previous: nil, current: ctx) else {
            Issue.record("expected start"); return
        }
        #expect(started.service == run)

        var cleared = ctx
        cleared.service = nil
        guard case .update(let updated) = NowSingingActivityReducer.command(previous: ctx, current: cleared) else {
            Issue.record("expected update"); return
        }
        #expect(updated.service == nil)
    }
}
