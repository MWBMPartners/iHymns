// SetlistSingleSendTests.swift
// IHAPITests
//
// ELI5: Checks that sending or removing one set list is always a merge with `since` and `deleted` present, and
// that a "saving is paused" answer is recognised.
//
// DETAILED: #2300 step S2.
import Foundation
import Testing
@testable import IHAPI
@testable import IHModels

@Suite("Single set-list send (#2300 S2)")
struct SetlistSingleSendTests {
    private func json(_ endpoint: Endpoint) throws -> [String: Any] {
        let body = try #require(endpoint.httpBody)
        return try #require(JSONSerialization.jsonObject(with: body) as? [String: Any])
    }

    @Test("readOnly is decoded, and is false when absent")
    func readOnlyDecoded() throws {
        let paused = try APIClient.decodeSetlistSyncResult(from: Data(#"{ "setlists": [], "syncedAt": null, "readOnly": true }"#.utf8))
        #expect(paused.readOnly)
        let normal = try APIClient.decodeSetlistSyncResult(from: Data(#"{ "setlists": [], "syncedAt": "2026-12-26 10:00:00" }"#.utf8))
        #expect(!normal.readOnly)
    }

    @Test("a single send is always a merge with since and deleted present, and a never-confirmed list gets the fixed date")
    func sendIsAlwaysMerge() throws {
        let list = Setlist(id: "slist-a", name: "A")
        let fresh = try json(Endpoint.setlistSend(list, accountUpdatedAt: "", ageSeconds: 12))
        #expect(fresh["mode"] as? String == "merge")
        #expect(fresh["since"] as? String == "2000-01-01 00:00:00")
        #expect(fresh["deleted"] as? [String] == [])
        let lists = try #require(fresh["setlists"] as? [[String: Any]])
        #expect(lists.count == 1)
        #expect(lists[0]["ageSeconds"] as? Int == 12)

        let known = try json(Endpoint.setlistSend(list, accountUpdatedAt: "2026-12-01 08:00:00", ageSeconds: -5))
        #expect(known["since"] as? String == "2026-12-01 08:00:00")
        let knownLists = try #require(known["setlists"] as? [[String: Any]])
        #expect(knownLists[0]["ageSeconds"] as? Int == 0)
    }

    @Test("a removal is a merge that names the one id in deleted and still carries since")
    func removalIsMerge() throws {
        let removal = try json(Endpoint.setlistRemoval(id: "slist-a", accountUpdatedAt: ""))
        #expect(removal["mode"] as? String == "merge")
        #expect(removal["deleted"] as? [String] == ["slist-a"])
        #expect(removal["since"] as? String == "2000-01-01 00:00:00")
        #expect((removal["setlists"] as? [Any])?.isEmpty == true)
    }

    @Test("a conflict's resolution word is decoded, and is nil when the server sends none (#2300 S5)")
    func resolutionDecoded() throws {
        let body = #"""
        { "setlists": [], "conflicts": [
            { "id": "a", "reason": "newer_on_server", "resolution": "account" },
            { "id": "b", "reason": "newer_on_server" } ] }
        """#
        let result = try APIClient.decodeSetlistSyncResult(from: Data(body.utf8))
        #expect(result.conflicts.map(\.resolution) == ["account", nil])
    }
}
