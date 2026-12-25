// AccountAPITests.swift
// IHAPITests
//
// ELI5: Checks the new account calls (phase A1) build the right requests,
// read the right answers, and tell their refusals apart by status PLUS the
// server's reason word, never by its sentence.
//
// DETAILED: #2300 A1. Shapes come from `api-docs.yaml` (read 2026-12-25).
// Bodies are checked at the request-building level; headers, URL and the
// refusal path are checked end to end over the mock transport. No Keychain is
// touched (rule #60); the in-memory transport is `MockURLProtocol`.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHModels

@Suite("Account endpoint request building")
struct AccountEndpointTests {

    private func json(_ endpoint: Endpoint) throws -> [String: Any] {
        let body = try #require(endpoint.httpBody)
        return try #require(JSONSerialization.jsonObject(with: body) as? [String: Any])
    }

    @Test("Every account endpoint asks for the reason word on 401, 429 and 503 too")
    func allCaptureAuthReasons() throws {
        let all: [Endpoint] = [
            try .authRegister(username: "jane", password: "pw123456", displayName: nil, email: "j@x.co"),
            try .authForgotPassword(usernameOrEmail: "jane"),
            try .authChangePassword(currentPassword: "a", newPassword: "b"),
            try .authUpdateProfile(displayName: "Jane"),
            try .authUpdateAvatarService("gravatar"),
            .avatarUpload(imageData: Data([1, 2, 3]), mimeType: "image/png"),
            .avatarDelete, .accountExport,
            try .accountDelete(proof: .password("x"), when: .now),
            try .deviceSignout(id: "0123456789abcdef"), try .deviceRename(id: "0123456789abcdef", name: "Hall"),
            try .mySongRequestsSeen(), try .setlistRestore(setlistId: "s1"), try .setlistDeleteForever(setlistId: "s1"),
            .setlistVersions(setlistId: "s1"), try .setlistVersionRestore(setlistId: "s1", versionId: 3),
            try .songHistoryRemove(songId: SongID(songbookAbbreviation: "CP", number: 1)), try .songHistoryPause(paused: true),
            .publicProfile(handle: "jane"), .publicProfileSettings, try .publicProfileUpdate(PublicProfileUpdate(isPublic: true))
        ]
        for endpoint in all { #expect(endpoint.capturesAuthReasons, "\(endpoint.action)") }
    }

    @Test("Sign-up and forgot-password need no sign-in; everything about me does")
    func authRequirements() throws {
        #expect(try Endpoint.authRegister(username: "j", password: "p", displayName: nil, email: nil).requiresAuth == false)
        #expect(try Endpoint.authForgotPassword(usernameOrEmail: "j").requiresAuth == false)
        #expect(try Endpoint.authChangePassword(currentPassword: "a", newPassword: "b").requiresAuth)
        #expect(Endpoint.devicesList.requiresAuth && Endpoint.accountExport.requiresAuth && Endpoint.mySongRequests.requiresAuth)
        #expect(Endpoint.publicProfile(handle: "x").requiresAuth == false)
        #expect(Endpoint.publicProfileSettings.requiresAuth)
    }

    @Test("register sends the email, the CAPTCHA answer and the device details under the server's names")
    func registerBody() throws {
        let device = DeviceSignInDetails(installId: "1234abcd-0000-4000-8000-123456789abc", deviceName: "iPhone", appVersion: "1.2.3")
        let body = try json(try .authRegister(username: "jane", password: "pw123456", displayName: "Jane", email: "j@x.co", captchaToken: "tok", device: device))
        #expect(body["display_name"] as? String == "Jane")
        #expect(body["email"] as? String == "j@x.co")
        #expect(body["captcha_token"] as? String == "tok")
        #expect(body["deviceInstallId"] as? String == device.installId)
        #expect(body["platform"] as? String == "apple")
        let bare = try json(try .authRegister(username: "jane", password: "pw123456", displayName: nil, email: nil))
        #expect(Set(bare.keys) == ["username", "password"])
    }

    @Test("change password uses snake_case names")
    func changePasswordBody() throws {
        let body = try json(try .authChangePassword(currentPassword: "old", newPassword: "newer-pass"))
        #expect(body["current_password"] as? String == "old")
        #expect(body["new_password"] as? String == "newer-pass")
    }

    @Test("profile: the name alone sends no proof; an email change carries exactly one proof")
    func profileBody() throws {
        let nameOnly = try json(try .authUpdateProfile(displayName: "Jane"))
        #expect(Set(nameOnly.keys) == ["display_name"])
        let withPassword = try json(try .authUpdateProfile(displayName: "Jane", email: "n@x.co", proof: .password("pw")))
        #expect(withPassword["password"] as? String == "pw")
        #expect(withPassword["email_code"] == nil && withPassword["identityToken"] == nil)
        let withCode = try json(try .authUpdateProfile(displayName: "Jane", email: "n@x.co", proof: .emailCode("123456")))
        #expect(withCode["email_code"] as? String == "123456" && withCode["password"] == nil)
        let apple = try json(try .authUpdateProfile(displayName: "J", email: "n@x.co", proof: .apple(identityToken: "t", nonce: "n", authorizationCode: nil)))
        #expect(apple["identityToken"] as? String == "t" && apple["nonce"] as? String == "n" && apple["authorizationCode"] == nil)
    }

    @Test("avatar service: a choice is sent, and no choice is a real null")
    func avatarServiceBody() throws {
        #expect(try json(try .authUpdateAvatarService("dicebear"))["avatar_service"] as? String == "dicebear")
        let none = try json(try .authUpdateAvatarService(nil))
        #expect(none.keys.contains("avatar_service"))
        #expect(none["avatar_service"] is NSNull)
    }

    @Test("avatar upload is multipart with a boundary, one `photo` part and the picture bytes")
    func avatarUploadBody() throws {
        let endpoint = Endpoint.avatarUpload(imageData: Data([0xFF, 0xD8, 0xFF]), mimeType: "image/jpeg", boundary: "BOUND")
        #expect(endpoint.contentType == "multipart/form-data; boundary=BOUND")
        let text = String(decoding: try #require(endpoint.httpBody), as: UTF8.self)
        #expect(text.hasPrefix("--BOUND\r\n"))
        #expect(text.contains("name=\"photo\"; filename=\"photo.jpg\""))
        #expect(text.contains("Content-Type: image/jpeg"))
        #expect(text.hasSuffix("\r\n--BOUND--\r\n"))
        // The content type reaches the request instead of the JSON default.
        let request = APIClient.makeURLRequest(for: endpoint, in: .dev, bearerToken: "t")
        #expect(request.value(forHTTPHeaderField: "Content-Type") == "multipart/form-data; boundary=BOUND")
    }

    @Test("account delete: `now` leaves `when` out, `grace` sends it, the typed word and one proof go along")
    func accountDeleteBody() throws {
        let now = try json(try .accountDelete(proof: .password("pw"), when: .now))
        #expect(now["when"] == nil && now["confirm"] as? String == "DELETE" && now["password"] as? String == "pw")
        let grace = try json(try .accountDelete(proof: .emailCode("123456"), when: .grace))
        #expect(grace["when"] as? String == "grace" && grace["email_code"] as? String == "123456" && grace["password"] == nil)
    }

    @Test("the older accountDelete(reauth:) is unchanged and does not capture auth reasons")
    func oldAccountDeleteUnchanged() throws {
        let old = try Endpoint.accountDelete(reauth: .password("pw"))
        #expect(old.capturesAuthReasons == false)
    }

    @Test("devices, song requests and set-list calls carry their ids under the server's names")
    func idBodies() throws {
        #expect(try json(try .deviceSignout(id: "0123456789abcdef"))["id"] as? String == "0123456789abcdef")
        let rename = try json(try .deviceRename(id: "0123456789abcdef", name: "Hall iPad"))
        #expect(rename["name"] as? String == "Hall iPad")
        #expect(try json(try .setlistRestore(setlistId: "s1"))["setlistId"] as? String == "s1")
        let restore = try json(try .setlistVersionRestore(setlistId: "s1", versionId: 9))
        #expect(restore["setlistId"] as? String == "s1" && restore["versionId"] as? Int == 9)
        #expect(Endpoint.setlistVersions(setlistId: "s1").queryItems.first?.value == "s1")
        #expect(try json(try .songHistoryRemove(songId: SongID(songbookAbbreviation: "CP", number: 202)))["song_id"] as? String == "CP-202")
        #expect(try json(try .songHistoryPause(paused: true))["paused"] as? Bool == true)
        #expect(try Endpoint.mySongRequestsSeen().httpBody.flatMap { try? JSONSerialization.jsonObject(with: $0) as? [String: Any] }?["ids"] == nil)
        #expect(try json(try .mySongRequestsSeen(ids: [4, 5]))["ids"] as? [Int] == [4, 5])
    }

    @Test("public profile update sends only the keys that were set")
    func publicProfileUpdateBody() throws {
        let body = try json(try .publicProfileUpdate(PublicProfileUpdate(handle: "jane", isPublic: true)))
        #expect(Set(body.keys) == ["handle", "isPublic"])
    }
}

@Suite("Account refusals: status plus reason word")
struct AccountRefusalTests {

    private func body(_ reason: String) -> Data { Data(#"{"ok":false,"error":{"code":"x","message":"A long sentence.","reason":"\#(reason)"}}"#.utf8) }

    @Test("401, 429 and 503 keep the word when the endpoint asks for it, and are untouched when it does not")
    func classifier() {
        for status in [401, 409, 429, 503] {
            #expect(APIClient.classifyMachineRefusal(httpStatus: status, body: body("wrong_password"), capturingReason: true, includingAuthStatuses: true)
                    == .server(status: status, message: "wrong_password"))
        }
        // 423 (locked) keeps its own case.
        #expect(APIClient.classifyMachineRefusal(httpStatus: 423, body: body("x"), capturingReason: true, includingAuthStatuses: true) == nil)
        // Without the flag nothing changes.
        #expect(APIClient.classifyMachineRefusal(httpStatus: 401, body: body("wrong_password"), capturingReason: true) == nil)
        // A refusal with no word stays the plain case.
        #expect(APIClient.classifyMachineRefusal(httpStatus: 401, body: Data(#"{"error":"Not signed in."}"#.utf8), capturingReason: true, includingAuthStatuses: true) == nil)
    }

    @Test("AccountRefusal reads status and word from every APIError shape")
    func reads() {
        let paused = AccountRefusal(APIError.server(status: 409, message: "account_writes_off_here"))
        #expect(paused.isSavingPaused && paused.status == 409)
        let wrong = AccountRefusal(APIError.server(status: 401, message: "wrong_password"))
        #expect(wrong.matches(401, .wrongPassword))
        #expect(wrong.matches(401, .reauthRequired) == false)
        #expect(AccountRefusal(APIError.unauthorized) == AccountRefusal(status: 401, reason: nil))
        #expect(AccountRefusal(APIError.rateLimited(retryAfterSeconds: 5)).status == 429)
        #expect(AccountRefusal(APIError.captchaRequired).reason == .captchaRequired)
        #expect(AccountRefusal(APIError.offline).status == nil)
        #expect(AccountRefusal(CancellationError()).status == nil)
        // A word this app does not know is kept for logs and reads as no word for screens.
        let unknown = AccountRefusal(APIError.server(status: 409, message: "brand_new_word"))
        #expect(unknown.reason == nil && unknown.rawReason == "brand_new_word")
    }

    @Test("every reason word is lowercase letters, digits and underscores (what the transport accepts)")
    func wordsAreTransportSafe() {
        for word in AccountReason.allCases {
            #expect(word.rawValue.allSatisfy { $0.isASCII && (($0.isLetter && $0.isLowercase) || $0.isNumber || $0 == "_") })
        }
        #expect(Set(AccountReason.allCases.map(\.rawValue)).count == AccountReason.allCases.count)
    }
}

@Suite("Account decoding")
struct AccountDecodingTests {

    @Test("sign-in answers carry deletion_cancelled; absent means false; profile gets the email")
    func authSession() throws {
        let plain = try APIClient.decodeAuthSession(from: Data(#"{"token":"t","user":{"id":1,"username":"j","display_name":"J","role":"user"}}"#.utf8))
        #expect(plain.deletionCancelled == false && plain.user.email == nil)
        let cancelled = try APIClient.decodeAuthSession(from: Data(#"{"token":"t","deletion_cancelled":true,"user":{"id":1,"username":"j","display_name":"J","role":"user","email":"j@x.co","email_verified":false}}"#.utf8))
        #expect(cancelled.deletionCancelled)
        #expect(cancelled.user.email == "j@x.co" && cancelled.user.emailVerified == false)
        let round = try JSONDecoder().decode(AuthSession.self, from: JSONEncoder().encode(cancelled))
        #expect(round == cancelled)
    }

    @Test("app_status reads accountDeletion and accountWrites; missing keys mean off and unknown")
    func appStatus() throws {
        let on = try APIClient.decodeAppStatus(from: Data(#"{"accountDeletion":true,"accountWrites":false}"#.utf8))
        #expect(on.accountDeletion && on.accountWrites == false && on.knowsAccountFeatures)
        let off = try APIClient.decodeAppStatus(from: Data(#"{"accountDeletion":false,"accountWrites":true}"#.utf8))
        #expect(off.accountDeletion == false && off.accountWrites == true && off.knowsAccountFeatures)
        // An older server sends neither: no 30-day choice, no paused banner, and the app can tell.
        let old = try APIClient.decodeAppStatus(from: Data(#"{"deviceSignin":true}"#.utf8))
        #expect(old.accountDeletion == false && old.accountWrites == nil && old.knowsAccountFeatures == false)
    }

    @Test("account_delete answers: now, and scheduled with a date")
    func deletion() throws {
        let now = try APIClient.decodeAccountDeletion(from: Data(#"{"ok":true,"deleted":true}"#.utf8))
        #expect(now == AccountDeletionResult(deleted: true, scheduled: false))
        let grace = try APIClient.decodeAccountDeletion(from: Data(#"{"ok":true,"deleted":false,"scheduled":true,"deletionDueAt":"2027-01-24 03:00:00"}"#.utf8))
        #expect(grace.scheduled && grace.deletionDueAt == "2027-01-24 03:00:00")
    }

    @Test("devices_list: devices and keys; one bad row is skipped, a missing key list is empty")
    func devices() throws {
        let json = Data(#"""
        {"devices":[{"id":"aaaa1111bbbb2222","deviceName":"iPhone","platform":"apple","isCurrent":true,"boundToDevice":true,"issuedVia":"enrol"},
                    {"nope":1},
                    {"id":"cccc3333dddd4444","lastSeenAt":"2026-12-24 09:00:00"}],
         "enrolKeys":[{"platform":"apple","createdAt":"2026-12-01 00:00:00","lastUsedAt":null,"expiresAt":"2027-05-30 00:00:00"}]}
        """#.utf8)
        let list = try APIClient.decodeDevicesList(from: json)
        #expect(list.devices.map(\.id) == ["aaaa1111bbbb2222", "cccc3333dddd4444"])
        #expect(list.devices[0].isCurrent && list.devices[0].boundToDevice)
        #expect(list.devices[1].isCurrent == false && list.devices[1].deviceName == nil)
        #expect(list.enrolKeys.first?.platform == "apple" && list.enrolKeys.first?.lastUsedAt == nil)
        #expect(try APIClient.decodeDevicesList(from: Data(#"{"devices":[]}"#.utf8)).enrolKeys.isEmpty)
    }

    @Test("my song requests keep the status, the message and the updated dot; an unknown status survives")
    func songRequests() throws {
        let json = Data(#"""
        {"requests":[{"id":4,"title":"How Great","status":"added","canOpenSong":true,"resolvedSongId":"CP-9","messageToRequester":"Added!","updated":true},
                     {"id":5,"title":"Other","status":"mystery"},{"title":"no id"}]}
        """#.utf8)
        let rows = try APIClient.decodeMySongRequests(from: json)
        #expect(rows.count == 2)
        #expect(rows[0].status == .added && rows[0].canOpenSong && rows[0].updated && rows[0].resolvedSongId == "CP-9")
        #expect(rows[1].status == .unknown("mystery") && rows[1].canOpenSong == false)
        #expect(APIClient.decodeMarkedCount(from: Data(#"{"marked":3}"#.utf8)) == 3)
    }

    @Test("recently deleted lists, with an unavailable song and the available flag")
    func deletedLists() throws {
        let json = Data(#"""
        {"available":true,"lists":[{"setlistId":"s1","name":"Sunday","deletedAt":"2026-12-20 10:00:00","reason":"expired","keepUntil":"2027-01-19 10:00:00","songCount":2,
          "songs":[{"id":"CP-1","title":"A","songbook":"CP","number":1},{"id":"X-2","title":"","number":0,"unavailable":true}]}],"unavailableSongs":["X-2"]}
        """#.utf8)
        let result = try APIClient.decodeDeletedSetlists(from: json)
        #expect(result.available && result.lists.count == 1 && result.unavailableSongs == ["X-2"])
        #expect(result.lists[0].reason == "expired" && result.lists[0].songs[1].unavailable)
        #expect(try APIClient.decodeDeletedSetlists(from: Data(#"{"available":false,"lists":[]}"#.utf8)).available == false)
    }

    @Test("restore makes a new list id; versions list newest first")
    func restoreAndVersions() throws {
        let restored = try APIClient.decodeRestoredSetlist(from: Data(#"{"ok":true,"setlist":{"id":"NEW","oldId":"OLD","name":"Sunday","songCount":4}}"#.utf8))
        #expect(restored == RestoredSetlist(id: "NEW", oldId: "OLD", name: "Sunday", songCount: 4))
        let versions = try APIClient.decodeSetlistVersions(from: Data(#"{"available":true,"versions":[{"versionId":9,"savedAt":"2026-12-24 10:00:00","reason":"overwritten","changedByKind":"collaborator","name":"S","songCount":1,"songs":[{"id":"CP-1","title":"A"}]}]}"#.utf8))
        #expect(versions.versions.first?.versionId == 9 && versions.versions.first?.changedByKind == "collaborator")
        #expect(APIClient.decodeRemovedCount(from: Data(#"{"ok":true,"removed":2}"#.utf8)) == 2)
    }

    @Test("public profile: a page, my settings, and the answer to an update")
    func publicProfile() throws {
        let page = try APIClient.decodePublicProfile(from: Data(#"""
        {"handle":"jane","displayName":"Jane","avatar":{"type":"initials","url":null,"initials":"J","colour":"#336"},
         "setlists":[{"name":"Sunday","url":"/s/1","songCount":2,"songs":[{"unavailable":true},{"unavailable":false,"title":"A","label":"CP 1","url":"/song/CP-1"}]}]}
        """#.utf8))
        #expect(page.setlists[0].songs[0].unavailable && page.setlists[0].songs[0].title == "")
        let mine = try APIClient.decodePublicProfileSettings(from: Data(#"{"available":true,"handle":"jane","isPublic":false,"hidden":true,"hiddenReason":"x","url":"/profile/jane","links":[{"shareId":"a","name":"S","url":"/u","shown":true,"songCount":1}]}"#.utf8))
        #expect(mine.available && mine.hidden && mine.links.first?.shown == true)
        let off = try APIClient.decodePublicProfileSettings(from: Data(#"{"available":false}"#.utf8))
        #expect(off.available == false && off.links.isEmpty)
        let state = try APIClient.decodePublicProfileState(from: Data(#"{"state":{"available":true,"handle":"j","isPublic":true}}"#.utf8))
        #expect(state.isPublic)
    }

    @Test("a body of the wrong shape is a decoding error, never a crash")
    func wrongShape() {
        #expect(throws: APIError.decoding) { _ = try APIClient.decodeDevicesList(from: Data("[]".utf8)) }
        #expect(throws: APIError.decoding) { _ = try APIClient.decodeRestoredSetlist(from: Data("{}".utf8)) }
    }
}

@Suite("Account networked calls (mocked transport)", .serialized)
struct AccountNetworkedTests {

    private static func response(for request: URLRequest, status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    private func refusal(_ status: Int, _ reason: String) -> @Sendable (URLRequest) throws -> (HTTPURLResponse, Data) {
        { request in
            (Self.response(for: request, status: status),
             Data(#"{"ok":false,"error":{"code":"x","message":"A long sentence.","reason":"\#(reason)"}}"#.utf8))
        }
    }

    @Test("a wrong current password arrives as 401 plus wrong_password, not as a signed-out session")
    func wrongPassword() async throws {
        try await MockTransportLock.shared.withLock {
            MockURLProtocol.requestHandler = refusal(401, "wrong_password")
            defer { MockURLProtocol.requestHandler = nil }
            let client = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), bearerToken: "tok")
            do {
                try await client.authChangePassword(currentPassword: "a", newPassword: "bbbbbbbb")
                Issue.record("expected a refusal")
            } catch {
                #expect(AccountRefusal(error).matches(401, .wrongPassword))
            }
        }
    }

    @Test("the paused-saving 409 and the recent-help 409 are told apart by their words")
    func nineteenFortyNines() async throws {
        try await MockTransportLock.shared.withLock {
            defer { MockURLProtocol.requestHandler = nil }
            let client = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), bearerToken: "tok")
            MockURLProtocol.requestHandler = refusal(409, "recent_account_help")
            do { _ = try await client.accountDelete(proof: .password("pw"), when: .now); Issue.record("expected a refusal") }
            catch { #expect(AccountRefusal(error).matches(409, .recentAccountHelp)) }
            MockURLProtocol.requestHandler = refusal(409, "account_writes_off_here")
            do { _ = try await client.avatarDelete(); Issue.record("expected a refusal") }
            catch { #expect(AccountRefusal(error).isSavingPaused) }
        }
    }

    @Test("a plain 401 with no word is still an expired sign-in")
    func plainUnauthorized() async throws {
        try await MockTransportLock.shared.withLock {
            MockURLProtocol.requestHandler = { request in
                (Self.response(for: request, status: 401), Data(#"{"ok":false,"error":{"code":"http_401","message":"Not signed in."}}"#.utf8))
            }
            defer { MockURLProtocol.requestHandler = nil }
            let client = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), bearerToken: "tok")
            await #expect(throws: APIError.unauthorized) { _ = try await client.devicesList() }
        }
    }

    @Test("devicesList sends the bearer and X-Requested-With and decodes the v2 envelope; export returns the raw file")
    func devicesAndExport() async throws {
        try await MockTransportLock.shared.withLock {
            let seen = LockedBox<URLRequest>()
            MockURLProtocol.requestHandler = { request in
                seen.set(request)
                if request.url?.query?.contains("account_export") == true {
                    return (Self.response(for: request, status: 200), Data(#"{"format":"ihymns-account-export","formatVersion":1}"#.utf8))
                }
                return (Self.response(for: request, status: 200),
                        Data(#"{"ok":true,"data":{"devices":[{"id":"aaaa1111bbbb2222","isCurrent":true}],"enrolKeys":[]}}"#.utf8))
            }
            defer { MockURLProtocol.requestHandler = nil }
            let client = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), bearerToken: "tok")
            let list = try await client.devicesList()
            #expect(list.devices.count == 1)
            #expect(seen.current?.value(forHTTPHeaderField: "Authorization") == "Bearer tok")
            #expect(seen.current?.value(forHTTPHeaderField: "X-Requested-With") == "XMLHttpRequest")
            let file = try await client.accountExport()
            #expect(seen.current?.httpMethod == "POST")
            #expect(String(decoding: file, as: UTF8.self).contains("ihymns-account-export"))
        }
    }

    @Test("a 429 on sign-up arrives with its word")
    func rateLimitedWord() async throws {
        try await MockTransportLock.shared.withLock {
            MockURLProtocol.requestHandler = refusal(429, "rate_limited")
            defer { MockURLProtocol.requestHandler = nil }
            let client = APIClient(environment: .dev, session: MockURLProtocol.makeSession())
            do { _ = try await client.authRegister(username: "j", password: "pw123456", email: "a@b.co"); Issue.record("expected a refusal") }
            catch { #expect(AccountRefusal(error).matches(429, .rateLimited)) }
        }
    }
}
