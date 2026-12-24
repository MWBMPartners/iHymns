// AuthDeviceCodeAPITests.swift
// IHAPITests
//
// ELI5: Checks the two TV sign-in calls send the right body and read the answers properly.
// DETAILED: S1 (#2333). No network.
import Foundation
import Testing
@testable import IHAPI

@Suite("auth_device_code endpoints")
struct AuthDeviceCodeAPITests {
    @Test("The code request is an anonymous POST with no body and keeps the refusal reason")
    func requestEndpoint() {
        let e = Endpoint.authDeviceCodeRequest
        #expect(e.action == "auth_device_code_request")
        #expect(e.httpMethod == "POST")
        #expect(e.httpBody == nil)
        #expect(!e.requiresAuth && !e.optionalAuth)
        #expect(e.capturesRefusalReason)
    }

    @Test("The poll body carries the device code, the install id and the Apple TV details")
    func pollBody() throws {
        let device = DeviceSignInDetails(installId: "install-1234-abcd", deviceName: "Apple TV", appVersion: "1.2.0")
        let e = try Endpoint.authDeviceCodePoll(deviceCode: String(repeating: "a", count: 64), device: device)
        let body = try #require(e.httpBody)
        let json = try #require(try JSONSerialization.jsonObject(with: body) as? [String: String])
        #expect(json["device_code"] == String(repeating: "a", count: 64))
        #expect(json["deviceInstallId"] == "install-1234-abcd")
        #expect(json["platform"] == "apple")
        #expect(json["deviceName"] == "Apple TV")
        #expect(json["appVersion"] == "1.2.0")
        #expect(!e.requiresAuth)
    }

    @Test("Without details the poll body is the device code alone")
    func pollBodyPlain() throws {
        let e = try Endpoint.authDeviceCodePoll(deviceCode: String(repeating: "a", count: 64), device: nil)
        let raw = try #require(e.httpBody)
        let json = try #require(try JSONSerialization.jsonObject(with: raw) as? [String: String])
        #expect(Set(json.keys) == ["device_code"])
    }

    @Test("Decodes the server's grant and keeps its address")
    func decodeGrant() throws {
        let data = Data(#"{"device_code":"\#(String(repeating: "c", count: 64))","user_code":"ABCD-EFGH","verification_uri":"https://dev.ihymns.app/link","verification_uri_complete":"https://dev.ihymns.app/link?user_code=ABCD-EFGH","expires_in":300,"interval":5}"#.utf8)
        let g = try APIClient.decodeDeviceCodeGrant(from: data)
        #expect(g.userCode == "ABCD-EFGH")
        #expect(g.verificationUri == "https://dev.ihymns.app/link")
        #expect(g.interval == 5 && g.expiresIn == 300)
    }

    @Test("A grant with an empty code is a decoding failure")
    func decodeBad() {
        let data = Data(#"{"device_code":"","user_code":"A","verification_uri":"https://x"}"#.utf8)
        #expect(throws: APIError.self) { try APIClient.decodeDeviceCodeGrant(from: data) }
    }

    @Test("A refusal is judged by status 400 plus the reason word")
    func refusalWords() {
        #expect(DeviceCodePollRefusal(.server(status: 400, message: "slow_down")) == .slowDown)
        #expect(DeviceCodePollRefusal(.server(status: 403, message: "slow_down")) == nil)
        #expect(DeviceCodePollRefusal(.server(status: 400, message: "Please slow down")) == nil)
    }

    @Test("classifyMachineRefusal turns the server's flat reason into the word we branch on")
    func classify() {
        let body = Data(#"{"error":"authorization_pending","reason":"authorization_pending"}"#.utf8)
        let err = APIClient.classifyMachineRefusal(httpStatus: 400, body: body, capturingReason: true)
        #expect(DeviceCodePollRefusal(err ?? .decoding) == .authorizationPending)
        let v2 = Data(#"{"ok":false,"error":{"code":"http_400","message":"slow_down","reason":"slow_down"}}"#.utf8)
        #expect(DeviceCodePollRefusal(APIClient.classifyMachineRefusal(httpStatus: 400, body: v2, capturingReason: true) ?? .decoding) == .slowDown)
    }
}

@Suite("auth_device_code approve calls (S2, #2334)")
struct AuthDeviceCodeApproveAPITests {
    @Test("The look-up is a signed-in GET carrying only the short code")
    func lookupEndpoint() {
        let e = Endpoint.authDeviceCodeLinkLookup(userCode: "WXYZ-1234")
        #expect(e.action == "auth_device_code_link_lookup")
        #expect(e.httpMethod == "GET" && e.requiresAuth && e.httpBody == nil)
        #expect(e.queryItems.count == 1 && e.queryItems[0].name == "user_code" && e.queryItems[0].value == "WXYZ-1234")
    }

    @Test("Approve and deny are signed-in POSTs whose body is the short code alone")
    func decisionEndpoints() throws {
        for (approve, action) in [(true, "auth_device_code_approve"), (false, "auth_device_code_deny")] {
            let e = try Endpoint.authDeviceCodeDecision(userCode: "WXYZ-1234", approve: approve)
            #expect(e.action == action && e.httpMethod == "POST" && e.requiresAuth)
            let raw = try #require(e.httpBody)
            let json = try #require(try JSONSerialization.jsonObject(with: raw) as? [String: String])
            #expect(json == ["user_code": "WXYZ-1234"])
        }
    }

    @Test("Reads a found code and a not-found answer")
    func decodeLookup() throws {
        let found = try APIClient.decodeDeviceCodeLookup(from: Data(#"{"ok":true,"userCode":"WXYZ-1234","expiresIn":240}"#.utf8))
        #expect(found == .found(userCode: "WXYZ-1234", expiresIn: 240))
        let none = try APIClient.decodeDeviceCodeLookup(from: Data(#"{"ok":false,"error":"not_found"}"#.utf8))
        #expect(none == .notFound)
        #expect(throws: APIError.self) { try APIClient.decodeDeviceCodeLookup(from: Data("nope".utf8)) }
        #expect(throws: APIError.self) { try APIClient.decodeDeviceCodeLookup(from: Data(#"{"ok":true}"#.utf8)) }
    }
}
