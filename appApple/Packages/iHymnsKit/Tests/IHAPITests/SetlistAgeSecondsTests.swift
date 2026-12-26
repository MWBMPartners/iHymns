// SetlistAgeSecondsTests.swift
// IHAPITests
//
// ELI5: Checks the set-list sync request says "I changed this one N seconds ago" for the lists that have a
// note, and nothing for the rest.
//
// DETAILED: #2300 phase A5 (web W6). `ageSeconds` is per set list; a list with no note is sent exactly as
// before; a negative age becomes 0; `deleted` is still sent (protocol 2) beside it.
import Foundation
import Testing
@testable import IHAPI
@testable import IHModels

@Suite("Set-list sync ageSeconds (#2300 A5)")
struct SetlistAgeSecondsTests {
    @Test("A list with an age carries ageSeconds, one without carries none, a negative age is 0, deleted is still sent")
    func agesAreSentPerList() throws {
        let a = Setlist(id: "slist-a", name: "A")
        let b = Setlist(id: "slist-b", name: "B")
        let endpoint = try Endpoint.setlistsSync(
            mode: .replace, setlists: [a, b], since: "2026-12-26 10:00:00", deleted: [], ages: ["slist-a": 42, "slist-x": 9]
        )
        let body = try #require(endpoint.httpBody)
        let json = try #require(JSONSerialization.jsonObject(with: body) as? [String: Any])
        let lists = try #require(json["setlists"] as? [[String: Any]])
        #expect(lists[0]["ageSeconds"] as? Int == 42)
        #expect(lists[1]["ageSeconds"] == nil)
        #expect(lists[0]["id"] as? String == "slist-a")
        #expect(json["deleted"] as? [String] == [])
        #expect(json["since"] as? String == "2026-12-26 10:00:00")

        let negative = try Endpoint.setlistsSync(mode: .replace, setlists: [a], since: nil, deleted: [], ages: ["slist-a": -5])
        let negBody = try #require(negative.httpBody)
        let negJson = try #require(JSONSerialization.jsonObject(with: negBody) as? [String: Any])
        let negLists = try #require(negJson["setlists"] as? [[String: Any]])
        #expect(negLists[0]["ageSeconds"] as? Int == 0)
    }

    @Test("Without ages the request is unchanged: no ageSeconds anywhere")
    func noAgesNoKey() throws {
        let endpoint = try Endpoint.setlistsSync(mode: .replace, setlists: [Setlist(id: "slist-a", name: "A")], since: nil, deleted: [])
        let body = try #require(endpoint.httpBody)
        #expect(!String(decoding: body, as: UTF8.self).contains("ageSeconds"))
    }
}
