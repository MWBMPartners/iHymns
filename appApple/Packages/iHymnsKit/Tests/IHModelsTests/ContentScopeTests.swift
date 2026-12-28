// ContentScopeTests.swift
// IHModelsTests
//
// ELI5: Proves the pure part of the public-domain rule on the device (#2280): which two words the
// server may send, when a change means "empty everything saved", and how the answer is read out of
// `app_status` (an absent or unknown word is "rule off", never an error).
import Foundation
import Testing
@testable import IHModels

@Suite("ContentScope (#2280)")
struct ContentScopeTests {

    @Test("A change in either direction clears")
    func changeClears() {
        #expect(ContentScopeChange.decide(previous: .licensed, next: .publicDomain) == .clear)
        #expect(ContentScopeChange.decide(previous: .publicDomain, next: .licensed) == .clear)
    }

    @Test("The same answer, or no answer (rule off), changes nothing")
    func sameOrOffIsNone() {
        #expect(ContentScopeChange.decide(previous: .licensed, next: .licensed) == .none)
        #expect(ContentScopeChange.decide(previous: .licensed, next: nil) == .none)
        #expect(ContentScopeChange.decide(previous: nil, next: nil) == .none)
    }

    @Test("A first sighting is remembered, not cleared")
    func firstSightingRemembers() {
        #expect(ContentScopeChange.decide(previous: nil, next: .publicDomain) == .remember)
    }

    @Test("The memory round-trips and forgets")
    func memoryRoundTrip() {
        let suite = "test.contentscope.\(UUID().uuidString)"
        let defaults = UserDefaults(suiteName: suite) ?? .standard
        defer { defaults.removePersistentDomain(forName: suite) }
        let memory = ContentScopeMemory(defaults: defaults)
        #expect(memory.load() == nil)
        memory.save(.licensed)
        #expect(memory.load() == .licensed)
        memory.forget()
        #expect(memory.load() == nil)
    }

    @Test("app_status decodes the word, and an absent or unknown word reads as nil")
    func appStatusDecoding() throws {
        let licensed = try JSONDecoder().decode(AppStatus.self, from: Data(#"{"contentScope":"licensed"}"#.utf8))
        #expect(licensed.contentScope == .licensed)
        let pd = try JSONDecoder().decode(AppStatus.self, from: Data(#"{"contentScope":"public-domain"}"#.utf8))
        #expect(pd.contentScope == .publicDomain)
        let absent = try JSONDecoder().decode(AppStatus.self, from: Data(#"{}"#.utf8))
        #expect(absent.contentScope == nil)
        let unknown = try JSONDecoder().decode(AppStatus.self, from: Data(#"{"contentScope":"everything"}"#.utf8))
        #expect(unknown.contentScope == nil)
        let wrongType = try JSONDecoder().decode(AppStatus.self, from: Data(#"{"contentScope":5}"#.utf8))
        #expect(wrongType.contentScope == nil)
    }
}
