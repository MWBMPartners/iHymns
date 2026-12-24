// IHRPMixedVersionTests.swift
// IHLiveTests
//
// ELI5: Checks that a NEW phone and an OLD TV (and an old phone and a new TV)
// still understand each other, because the new bits are optional extras.
//
// DETAILED: Apple TV programme T0 (#2332). The "old" side is simulated with the
// exact JSON an older build wrote (no `features`, no `textScale`, `backdrop` or
// `sectionCount`). Pure encode/decode: no network and no Keychain (rule #60).
import Foundation
import IHModels
import Testing
@testable import IHLive

@Suite("IHRP mixed app versions")
struct IHRPMixedVersionTests {

    private static let song = SongID(songbookAbbreviation: "MP", number: 1008)

    private func decode(_ json: String) throws -> IHRPFrame {
        try JSONDecoder().decode(IHRPFrame.self, from: Data(json.utf8))
    }

    @Test("An old phone's hello (no features) decodes on a new TV as 'older app'")
    func oldPhoneHello() throws {
        let frame = try decode(#"{"v":"IHRP/1","seq":1,"ts":1700000000,"t":"hello","kind":"phone"}"#)
        guard case .hello(_, _, let features) = frame.message else { Issue.record("not hello"); return }
        #expect(features == nil)
        #expect(IHRPFeatures.parse(features) == nil)
    }

    @Test("A new phone's hello carries the features and round-trips")
    func newPhoneHello() throws {
        let original = IHRPFrame(
            seq: 1, timestamp: Date(timeIntervalSince1970: 1_700_000_000),
            message: .hello(token: nil, kind: .phone, capabilities: IHRPFeatures.announced)
        )
        let decoded = try JSONDecoder().decode(IHRPFrame.self, from: JSONEncoder().encode(original))
        #expect(decoded == original)
        guard case .hello(_, _, let features) = decoded.message else { Issue.record("not hello"); return }
        #expect(Set(features ?? []) == Set(IHRPFeature.allCases.map(\.rawValue)))
    }

    @Test("A new phone's hello is still readable by an old TV: unknown key is ignored, kind survives")
    func newPhoneHelloToOldTV() throws {
        let frame = IHRPFrame(
            seq: 1, timestamp: Date(timeIntervalSince1970: 1_700_000_000),
            message: .hello(token: nil, kind: .phone, capabilities: IHRPFeatures.announced)
        )
        let json = try #require(String(data: JSONEncoder().encode(frame), encoding: .utf8))
        // The old TV reads these keys only; all are present and unchanged.
        #expect(json.contains(#""t":"hello""#))
        #expect(json.contains(#""kind":"phone""#))
        #expect(json.contains(#""v":"IHRP\/1""#) || json.contains(#""v":"IHRP/1""#))
    }

    @Test("An old TV's capabilities and state (no new fields) decode on a new phone as 'older TV'")
    func oldTVCapabilities() throws {
        let json = """
        {"v":"IHRP/1","seq":2,"ts":1700000000,"t":"capabilities","capabilities":\
        {"protocolVersion":"IHRP/1","maxFrameBytes":4096,\
        "currentState":{"displayState":"lyrics","revision":3}}}
        """
        let frame = try decode(json)
        guard case .capabilities(let caps) = frame.message else { Issue.record("not capabilities"); return }
        #expect(caps.features == nil)
        #expect(caps.currentState.textScale == nil)
        #expect(caps.currentState.backdrop == nil)
        #expect(caps.currentState.sectionCount == nil)
        #expect(!IHRPFeatures.peerSupports(IHRPFeatures.parse(caps.features), .stateTextScale))
    }

    @Test("A new TV's state round-trips with the optional fields")
    func newTVState() throws {
        let state = IHRPState(
            songId: Self.song, componentIndex: 1, lineIndex: 0, displayState: .lyrics, revision: 9,
            textScale: 1.3, backdrop: "warm", sectionCount: 5
        )
        let original = IHRPFrame(seq: 4, timestamp: Date(timeIntervalSince1970: 1_700_000_000), message: .state(state))
        let decoded = try JSONDecoder().decode(IHRPFrame.self, from: JSONEncoder().encode(original))
        #expect(decoded == original)
    }

    @Test("An old phone ignores the new state fields: the old fields still decode from a new TV's JSON")
    func newTVStateToOldPhone() throws {
        let state = IHRPState(
            songId: Self.song, componentIndex: 1, lineIndex: 0, displayState: .blackout, revision: 9,
            textScale: 1.3, backdrop: "warm", sectionCount: 5
        )
        let data = try JSONEncoder().encode(state)
        // An old IHRPState had exactly these five keys and nothing else required.
        struct OldState: Decodable {
            let songId: SongID?
            let componentIndex: Int?
            let lineIndex: Int?
            let displayState: IHRPDisplayState
            let revision: UInt64
        }
        let old = try JSONDecoder().decode(OldState.self, from: data)
        #expect(old.songId == Self.song)
        #expect(old.displayState == .blackout)
        #expect(old.revision == 9)
    }

    @Test("A new state never carries a title or words: only ids and numbers")
    func stateHasNoWords() throws {
        let state = IHRPState(
            songId: Self.song, componentIndex: 0, lineIndex: 0, displayState: .lyrics, revision: 1,
            textScale: 1.1, backdrop: "default", sectionCount: 3
        )
        // Check the KEYS (the display state's own value is the word "lyrics", which is fine).
        let object = try #require(JSONSerialization.jsonObject(with: JSONEncoder().encode(state)) as? [String: Any])
        for key in object.keys {
            for banned in ["title", "lyric", "words", "token"] {
                #expect(!key.lowercased().contains(banned))
            }
        }
    }

    @Test("Every baseline message needs no feature, so an older app still gets it")
    func baselineNeedsNoFeature() {
        let samples: [IHRPMessage] = [
            .hello(token: nil, kind: .phone), .prepare(songId: Self.song),
            .selectSong(songId: Self.song, componentIndex: nil, lineIndex: nil),
            .nextComponent, .prevComponent, .nextLine, .prevLine, .jumpLine(index: 1),
            .setDisplayState(.blackout), .scroll(delta: 1),
            .setAppearance(theme: "default", textScale: 1.2), .endControl, .ping,
            .state(.initial), .ack(ackSeq: 1), .error(.internalError, message: nil), .pong,
            .capabilities(IHRPCapabilities(currentState: .initial)),
            .pairChallenge(nonce: "n"), .pairConfirm(proof: "p", deviceName: nil), .pairSuccess(token: "t")
        ]
        for message in samples { #expect(message.requiredFeature == nil) }
    }

    @Test("A missing feature list means no feature is supported")
    func missingListMeansOlder() {
        for feature in IHRPFeature.allCases {
            #expect(!IHRPFeatures.peerSupports(nil, feature))
            #expect(IHRPFeatures.peerSupports(Set(IHRPFeatures.announced), feature))
        }
        // An unknown name from a newer app is kept, not an error.
        #expect(IHRPFeatures.parse(["somethingNew"]) == ["somethingNew"])
    }
}
