// IHRPSignInRequestTests.swift
// IHLiveTests
//
// ELI5: Checks the TV's "please approve my sign-in" message: it carries only the short code, only
// goes to phones the TV already trusts that understand it, and an older phone simply isn't asked.
//
// DETAILED: S2 (#2334). Pure encode/decode and pure policy: no network, no identity and no
// Keychain (rule #60).
import Foundation
import Testing
@testable import IHLive

@Suite("IHRP signInRequest (S2, #2334)")
struct IHRPSignInRequestTests {
    private func frame(_ message: IHRPMessage) -> IHRPFrame {
        IHRPFrame(seq: 3, timestamp: Date(timeIntervalSince1970: 1_700_000_000), message: message)
    }

    @Test("Round-trips, and the wire carries the code and nothing else of its own")
    func roundTripAndShape() throws {
        let original = frame(.signInRequest(userCode: "WXYZ-1234"))
        let data = try JSONEncoder().encode(original)
        #expect(try JSONDecoder().decode(IHRPFrame.self, from: data) == original)
        let json = try #require(try JSONSerialization.jsonObject(with: data) as? [String: Any])
        #expect(Set(json.keys) == ["v", "seq", "ts", "t", "userCode"])
        #expect(json["t"] as? String == "signInRequest")
    }

    @Test("A request with no code is a decoding failure, not a blank request")
    func missingCode() {
        let json = #"{"v":"IHRP/1","seq":1,"ts":1700000000,"t":"signInRequest"}"#
        #expect(throws: IHRPDecodingError.self) { try JSONDecoder().decode(IHRPFrame.self, from: Data(json.utf8)) }
    }

    @Test("It needs the feature, is announced by this build, and is not a phone-to-TV control")
    func gating() {
        #expect(IHRPMessage.signInRequest(userCode: "WXYZ-1234").requiredFeature == .signInRequest)
        #expect(IHRPFeatures.announced.contains("signInRequest"))
        #expect(!IHRPMessage.signInRequest(userCode: "WXYZ-1234").isControlIntent)
    }

    @Test("Only PAIRED phones that announced the feature are asked")
    func audience() {
        let capable: Set<String>? = ["signInRequest", "stateBackdrop"]
        let paired = UUID(), pairing = UUID(), unpaired = UUID(), oldPhone = UUID(), otherFeatures = UUID()
        let all = [
            IHRPSignInAudience.Candidate(id: paired, isPaired: true, features: capable),
            IHRPSignInAudience.Candidate(id: pairing, isPaired: false, features: capable),
            IHRPSignInAudience.Candidate(id: unpaired, isPaired: false, features: capable),
            IHRPSignInAudience.Candidate(id: oldPhone, isPaired: true, features: nil),
            IHRPSignInAudience.Candidate(id: otherFeatures, isPaired: true, features: ["stateBackdrop"]),
        ]
        #expect(IHRPSignInAudience.recipients(among: all) == [paired])
        #expect(IHRPSignInAudience.recipients(among: []).isEmpty)
    }

    @Test("The short code has one shape; anything else is dropped")
    func codeShape() {
        #expect(IHRPSignInCode.isWellFormed("WXYZ-1234"))
        #expect(IHRPSignInCode.isWellFormed("wxyz1234"))
        #expect(IHRPSignInCode.display("wxyz1234") == "WXYZ-1234")
        #expect(!IHRPSignInCode.isWellFormed(""))
        #expect(!IHRPSignInCode.isWellFormed("WXYZ-123"))
        #expect(!IHRPSignInCode.isWellFormed("WXYZ_1234"))
        #expect(!IHRPSignInCode.isWellFormed(String(repeating: "A", count: 64)))
        #expect(!IHRPSignInCode.isWellFormed("WXYZ-12 4"))
        #expect(!IHRPSignInCode.isWellFormed("WXYZ-12３４"))
        #expect(IHRPSignInCode.display("nope") == nil)
    }
}
