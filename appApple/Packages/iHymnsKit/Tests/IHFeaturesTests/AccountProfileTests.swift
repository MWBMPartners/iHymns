// AccountProfileTests.swift
// IHFeaturesTests
//
// ELI5: Checks the Edit profile, Change password and Profile picture logic: the words for each refusal, the
// picture checks, the shared list of picture choices, and above all that changing the password never signs
// THIS device out.
//
// DETAILED: #2300 phase A3. Same harness shape as `AccountFormsTests` (faked transport, in-memory safes only;
// no Keychain, rule #60). Run only through
// `bash appApple/Scripts/swift-test-isolated.sh --filter AccountProfileTests`.
import Foundation
import ImageIO
import Testing
import UniformTypeIdentifiers
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

@Suite("Account profile (A3)", .serialized)
struct AccountProfileTests {

    // MARK: words

    @Test("edit profile refusals are worded from status plus reason word")
    func editProfileWords() {
        func words(_ s: Int?, _ r: AccountReason?) -> String { AccountProfileMessages.editProfile(AccountRefusal(status: s, reason: r)) }
        #expect(words(401, .wrongPassword).contains("password is not right"))
        #expect(words(401, .wrongEmailCode).contains("code is not right"))
        #expect(words(401, .reauthRequired).contains("prove it is you"))
        #expect(words(409, .emailInUse).contains("already used"))
        #expect(words(409, .lastSignInMethod).contains("only way you can sign in"))
        #expect(words(400, .invalidEmail).contains("does not look right"))
        #expect(words(409, .accountWritesOffHere) == AccountProfileMessages.pausedHere)
        #expect(words(429, nil).contains("Too many"))
        #expect(words(nil, nil).contains("offline"))
    }

    @Test("a server sentence never reaches the screen")
    func serverSentenceIgnored() {
        let error = APIError.server(status: 409, message: "That email address is already used by another account.")
        // The sentence is not a reason word, so it reads as "409, no word".
        #expect(AccountProfileMessages.editProfile(AccountRefusal(error)) == "Something went wrong. Please try again.")
    }

    @Test("picture refusals")
    func pictureWords() {
        func words(_ s: Int?, _ r: AccountReason?) -> String { AccountProfileMessages.picture(AccountRefusal(status: s, reason: r)) }
        #expect(words(413, .photoTooLarge).contains("5 MB"))
        #expect(words(415, .photoType).contains("JPEG, PNG or WebP"))
        #expect(words(400, .photoInvalid).contains("could not be read"))
        #expect(words(503, .photoUnavailable).contains("not switched on"))
        #expect(words(409, .accountWritesOffHere) == AccountProfileMessages.pausedHere)
    }

    // MARK: rules

    @Test("profile and password rules")
    func rules() {
        #expect(AccountProfileRules.displayNameProblem("   ") != nil)
        #expect(AccountProfileRules.trimmedDisplayName(String(repeating: "a", count: 150)).count == 100)
        #expect(AccountProfileRules.emailChanged(old: "A@x.co", new: " a@X.co ") == false)
        #expect(AccountProfileRules.emailChanged(old: "a@x.co", new: "b@x.co") == true)
        #expect(AccountProfileRules.changePasswordProblem(current: "", new: "12345678", again: "12345678") != nil)
        #expect(AccountProfileRules.changePasswordProblem(current: "old-password", new: "short", again: "short") != nil)
        #expect(AccountProfileRules.changePasswordProblem(current: "old-password", new: "12345678", again: "12345679") != nil)
        #expect(AccountProfileRules.changePasswordProblem(current: "12345678", new: "12345678", again: "12345678") != nil)
        #expect(AccountProfileRules.changePasswordProblem(current: "old-password", new: "12345678", again: "12345678") == nil)
    }

    // MARK: the shared picture choices

    @Test("no choice, an unknown word and the old none all mean initials")
    func effectiveChoice() {
        #expect(AvatarServiceList.effectiveKey(nil) == "initials")
        #expect(AvatarServiceList.effectiveKey("") == "initials")
        #expect(AvatarServiceList.effectiveKey("none") == "initials")
        #expect(AvatarServiceList.effectiveKey("mystery") == "initials")
        #expect(AvatarServiceList.effectiveKey("Gravatar") == "gravatar")
        #expect(AvatarServiceList.selectable.map(\.key) == ["initials", "upload", "gravatar", "libravatar", "dicebear"])
        #expect(AvatarServiceList.all.filter(\.external).allSatisfy { $0.url != nil })
    }

    // MARK: the picture checks

    private static func imageData(_ type: UTType) -> Data {
        let size = 8
        let space = CGColorSpaceCreateDeviceRGB()
        let context = CGContext(data: nil, width: size, height: size, bitsPerComponent: 8, bytesPerRow: 0, space: space,
                                bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue)!
        context.setFillColor(CGColor(red: 0.2, green: 0.4, blue: 0.8, alpha: 1))
        context.fill(CGRect(x: 0, y: 0, width: size, height: size))
        let image = context.makeImage()!
        let out = NSMutableData()
        let destination = CGImageDestinationCreateWithData(out, type.identifier as CFString, 1, nil)!
        CGImageDestinationAddImage(destination, image, nil)
        CGImageDestinationFinalize(destination)
        return out as Data
    }

    @Test("a JPEG and a PNG are always sent as a new JPEG copy")
    func acceptedTypesAreRedrawn() throws {
        for (type, mime) in [(UTType.jpeg, "image/jpeg"), (UTType.png, "image/png")] {
            let data = Self.imageData(type)
            #expect(AvatarPhotoPreparer.acceptedMimeType(of: data) == mime)
            let result = try AvatarPhotoPreparer.prepare(data).get()
            #expect(result.data != data)
            #expect(result.mimeType == "image/jpeg")
            #expect(AvatarPhotoPreparer.acceptedMimeType(of: result.data) == "image/jpeg")
        }
    }

    @Test("location data in the chosen picture is not in what is sent")
    func locationIsNotSent() throws {
        let size = 8
        let context = CGContext(data: nil, width: size, height: size, bitsPerComponent: 8, bytesPerRow: 0,
                                space: CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue)!
        context.setFillColor(CGColor(red: 0.5, green: 0.1, blue: 0.2, alpha: 1))
        context.fill(CGRect(x: 0, y: 0, width: size, height: size))
        let out = NSMutableData()
        let destination = CGImageDestinationCreateWithData(out, UTType.jpeg.identifier as CFString, 1, nil)!
        let gps: [CFString: Any] = [kCGImagePropertyGPSLatitude: 51.5, kCGImagePropertyGPSLatitudeRef: "N",
                                    kCGImagePropertyGPSLongitude: 0.12, kCGImagePropertyGPSLongitudeRef: "W"]
        CGImageDestinationAddImage(destination, context.makeImage()!, [kCGImagePropertyGPSDictionary: gps] as CFDictionary)
        #expect(CGImageDestinationFinalize(destination))
        func hasLocation(_ data: Data) -> Bool {
            guard let source = CGImageSourceCreateWithData(data as CFData, nil),
                  let props = CGImageSourceCopyPropertiesAtIndex(source, 0, nil) as? [CFString: Any] else { return false }
            return props[kCGImagePropertyGPSDictionary] != nil
        }
        #expect(hasLocation(out as Data))                                       // the original really carries it
        let result = try AvatarPhotoPreparer.prepare(out as Data).get()
        #expect(hasLocation(result.data) == false)
    }

    @Test("see-through parts of a PNG become white in the JPEG copy")
    func transparentPartsAreWhite() throws {
        let size = 8
        let context = try #require(CGContext(data: nil, width: size, height: size, bitsPerComponent: 8, bytesPerRow: 0,
                                             space: CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue))
        context.clear(CGRect(x: 0, y: 0, width: size, height: size))
        let image = try #require(context.makeImage())
        let out = NSMutableData()
        let destination = try #require(CGImageDestinationCreateWithData(out, UTType.png.identifier as CFString, 1, nil))
        CGImageDestinationAddImage(destination, image, nil)
        #expect(CGImageDestinationFinalize(destination))
        let result = try AvatarPhotoPreparer.prepare(out as Data).get()
        let source = try #require(CGImageSourceCreateWithData(result.data as CFData, nil))
        let decoded = try #require(CGImageSourceCreateImageAtIndex(source, 0, nil))
        var pixel = [UInt8](repeating: 0, count: 4)
        let probe = try #require(CGContext(data: &pixel, width: 1, height: 1, bitsPerComponent: 8, bytesPerRow: 4,
                                           space: CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue))
        probe.draw(decoded, in: CGRect(x: 0, y: 0, width: 1, height: 1))
        #expect(pixel[0] > 240 && pixel[1] > 240 && pixel[2] > 240)
    }

    @Test("another kind of picture is turned into a JPEG")
    func otherTypeBecomesJPEG() throws {
        let tiff = Self.imageData(.tiff)
        #expect(AvatarPhotoPreparer.acceptedMimeType(of: tiff) == nil)
        let result = try AvatarPhotoPreparer.prepare(tiff).get()
        #expect(result.mimeType == "image/jpeg")
        #expect(AvatarPhotoPreparer.acceptedMimeType(of: result.data) == "image/jpeg")
    }

    @Test("empty, SVG, not-a-picture and over-5-MB files are refused")
    func badFiles() {
        #expect(AvatarPhotoPreparer.prepare(Data()) == .failure(.empty))
        #expect(AvatarPhotoPreparer.prepare(Data("<svg xmlns='http://www.w3.org/2000/svg'></svg>".utf8)) == .failure(.notAPicture))
        #expect(AvatarPhotoPreparer.prepare(Data("hello".utf8)) == .failure(.notAPicture))
        // JPEG bytes at the start but unreadable: it cannot be redrawn, so nothing is sent.
        var big = Data([0xFF, 0xD8, 0xFF, 0xE0])
        big.append(Data(repeating: 0, count: AvatarPhotoPreparer.maxBytes + 1))
        #expect(AvatarPhotoPreparer.prepare(big) == .failure(.notAPicture))
    }

    // MARK: signed-in harness (as AccountFormsTests)

    private actor MemoryStore: TokenStoring {
        private var value: String?
        init(_ value: String? = nil) { self.value = value }
        func save(_ token: String) async throws { value = token }
        func load() async throws -> String? { value }
        func delete() async throws { value = nil }
        func current() -> String? { value }
    }

    private struct NoLegacyToken: LegacyTokenReading { func load() async throws -> String? { nil } }
    private struct FixedIdentity: DeviceIdentityProviding { func installId() async throws -> String { "install-1234-abcd" } }

    private static func response(status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    private static func action(of request: URLRequest) -> String {
        (request.url?.query ?? "").split(separator: "&").first { $0.hasPrefix("action=") }.map { String($0.dropFirst("action=".count)) } ?? ""
    }

    private static func bodyJSON(_ request: URLRequest) -> [String: Any] {
        let data = request.httpBody ?? request.httpBodyStream.flatMap { stream -> Data? in
            stream.open(); defer { stream.close() }
            var out = Data(); var buffer = [UInt8](repeating: 0, count: 1024)
            while stream.hasBytesAvailable { let n = stream.read(&buffer, maxLength: 1024); if n <= 0 { break }; out.append(buffer, count: n) }
            return out
        }
        return data.flatMap { (try? JSONSerialization.jsonObject(with: $0)) as? [String: Any] } ?? [:]
    }

    private static let tokenHex = String(repeating: "ab", count: 32)
    private static let meJSON = #"{"user":{"id":9,"username":"jane","display_name":"Jane","email":"j@x.co","email_verified":true,"has_password":true,"role":"user"}}"#

    @MainActor
    private func signedInViewModel(store: MemoryStore) async throws -> AppRootViewModel {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
        let support = DeviceSignInSupport(
            enrolKeyStore: MemoryStore(), legacyReader: NoLegacyToken(), deviceIdentity: FixedIdentity(),
            signInState: DeviceSignInState(store: MemoryStore())
        )
        let controller = SessionController(tokenStore: store, apiClient: apiClient, deviceSignIn: support)
        let viewModel = AppRootViewModel(
            sessionController: controller, apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            setlistSyncStateStore: SetlistSyncStateStore(defaults: UserDefaults(suiteName: "ih-a3-\(UUID().uuidString)") ?? .standard)
        )
        MockURLProtocol.requestHandler = { request in
            switch Self.action(of: request) {
            case "auth_register":
                return (Self.response(status: 201), Data(#"{"token":"\#(Self.tokenHex)","user":{"id":9,"username":"jane","display_name":"Jane","role":"user"}}"#.utf8))
            case "auth_me":
                return (Self.response(status: 200), Data(Self.meJSON.utf8))
            default:
                return (Self.response(status: 200), Data("{}".utf8))
            }
        }
        try await viewModel.register(username: "jane", password: "12345678", displayName: "Jane", email: "j@x.co")
        return viewModel
    }

    // MARK: this device stays signed in

    @Test("a password change keeps this device signed in, with the same sign-in, and signs nobody out through the app")
    func passwordChangeKeepsSignIn() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let store = MemoryStore()
            let viewModel = try await signedInViewModel(store: store)
            nonisolated(unsafe) var actions: [String] = []
            nonisolated(unsafe) var body: [String: Any] = [:]
            MockURLProtocol.requestHandler = { request in
                let action = Self.action(of: request)
                actions.append(action)
                if action == "auth_change_password" { body = Self.bodyJSON(request) }
                return (Self.response(status: 200), Data(#"{"ok":true,"message":"Password changed successfully."}"#.utf8))
            }
            try await viewModel.changePassword(current: "12345678", new: "87654321")

            #expect(actions == ["auth_change_password"])
            #expect(body["current_password"] as? String == "12345678")
            #expect(body["new_password"] as? String == "87654321")
            #expect(await viewModel.sessionController.state.isSignedIn)
            #expect(await store.current() == Self.tokenHex)
        }
    }

    @Test("a wrong current password is told apart from an ended sign-in, and neither signs this device out")
    func passwordChangeFailures() async throws {
        try await MockTransportLock.shared.withLock { () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let store = MemoryStore()
            let viewModel = try await signedInViewModel(store: store)

            // Wrong current password: change is 401, but auth_me still says we are signed in.
            MockURLProtocol.requestHandler = { request in
                Self.action(of: request) == "auth_change_password"
                    ? (Self.response(status: 401), Data(#"{"error":"Current password is incorrect."}"#.utf8))
                    : (Self.response(status: 200), Data(Self.meJSON.utf8))
            }
            do { try await viewModel.changePassword(current: "nope", new: "87654321"); Issue.record("expected a refusal") }
            catch { #expect(error as? ChangePasswordFailure == .wrongCurrentPassword) }
            #expect(await viewModel.sessionController.state.isSignedIn)
            #expect(await store.current() == Self.tokenHex)

            // Sign-in ended: both calls are 401.
            MockURLProtocol.requestHandler = { _ in (Self.response(status: 401), Data(#"{"error":"Not authenticated."}"#.utf8)) }
            do { try await viewModel.changePassword(current: "12345678", new: "87654321"); Issue.record("expected a refusal") }
            catch { #expect(error as? ChangePasswordFailure == .thisSignInEnded) }
            #expect(await viewModel.sessionController.state.isSignedIn)
            #expect(await store.current() == Self.tokenHex)

            // Too short: 400 is read by status.
            MockURLProtocol.requestHandler = { _ in (Self.response(status: 400), Data(#"{"error":"x"}"#.utf8)) }
            do { try await viewModel.changePassword(current: "12345678", new: "1"); Issue.record("expected a refusal") }
            catch { #expect(AccountProfileMessages.changePassword(AccountRefusal(error)).contains("between 8 and 128")) }
            #expect(await viewModel.sessionController.state.isSignedIn)
        }
    }

    // MARK: profile

    @Test("saving a new email sends the proof, and the result replaces who the app thinks is signed in")
    @MainActor
    func saveProfileEmail() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let store = MemoryStore()
            let viewModel = try await signedInViewModel(store: store)
            nonisolated(unsafe) var body: [String: Any] = [:]
            MockURLProtocol.requestHandler = { request in
                body = Self.bodyJSON(request)
                return (Self.response(status: 200), Data(#"{"ok":true,"email_changed":true,"email_confirmation_sent":true,"user":{"id":9,"username":"jane","display_name":"Jane R","email":"new@x.co","email_verified":false,"role":"user"}}"#.utf8))
            }
            let saved = try await viewModel.saveProfile(displayName: "Jane R", email: "new@x.co", proof: .password("12345678"))
            #expect(body["email"] as? String == "new@x.co")
            #expect(body["password"] as? String == "12345678")
            #expect(body["display_name"] as? String == "Jane R")
            #expect(saved.emailVerified == false)
            #expect(viewModel.currentUser?.email == "new@x.co")
            #expect(viewModel.currentUser?.emailVerified == false)
            #expect(viewModel.currentUser?.hasPassword == true)   // kept from before: the save answer does not carry it
            #expect(await viewModel.sessionController.state.isSignedIn)
        }
    }

    @Test("a wrong proof is read by status and reason word")
    @MainActor
    func saveProfileRefused() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await signedInViewModel(store: MemoryStore())
            MockURLProtocol.requestHandler = { _ in
                (Self.response(status: 401), Data(#"{"error":"Current password is incorrect.","reason":"wrong_password"}"#.utf8))
            }
            do { _ = try await viewModel.saveProfile(displayName: "Jane", email: "new@x.co", proof: .password("bad")); Issue.record("expected a refusal") }
            catch { #expect(AccountRefusal(error).matches(401, .wrongPassword)) }
            #expect(viewModel.currentUser?.email == "j@x.co")
            #expect(await viewModel.sessionController.state.isSignedIn)
        }
    }

    // MARK: picture

    @Test("only this site's own photo address is ever used")
    @MainActor
    func photoURLIsOwnSiteOnly() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await signedInViewModel(store: MemoryStore())
            let good = AuthUser(id: 1, username: "a", displayName: "A", role: "user", avatarService: "upload", avatarPhotoUrl: "/avatar?id=0123456789abcdef0123456789abcdef")
            #expect(viewModel.avatarPhotoURL(for: good)?.absoluteString == "https://dev.ihymns.app/avatar?id=0123456789abcdef0123456789abcdef")
            let elsewhere = AuthUser(id: 1, username: "a", displayName: "A", role: "user", avatarService: "upload", avatarPhotoUrl: "https://evil.example/avatar?id=1")
            #expect(viewModel.avatarPhotoURL(for: elsewhere) == nil)
            let notUpload = AuthUser(id: 1, username: "a", displayName: "A", role: "user", avatarService: "gravatar", avatarPhotoUrl: "/avatar?id=1")
            #expect(viewModel.avatarPhotoURL(for: notUpload) == nil)
            let takenDown = AuthUser(id: 1, username: "a", displayName: "A", role: "user", avatarService: "upload")
            #expect(viewModel.avatarPhotoURL(for: takenDown) == nil)
        }
    }

    @Test("uploading sends the picture in a multipart field named photo, then refreshes who is signed in")
    @MainActor
    func uploadSendsPhoto() async throws {
        try await MockTransportLock.shared.withLock { @MainActor () async throws in
            defer { MockURLProtocol.requestHandler = nil }
            let viewModel = try await signedInViewModel(store: MemoryStore())
            nonisolated(unsafe) var actions: [String] = []
            nonisolated(unsafe) var contentType = ""
            MockURLProtocol.requestHandler = { request in
                let action = Self.action(of: request)
                actions.append(action)
                if action == "avatar_upload" { contentType = request.value(forHTTPHeaderField: "Content-Type") ?? "" }
                if action == "auth_me" {
                    return (Self.response(status: 200), Data(#"{"user":{"id":9,"username":"jane","display_name":"Jane","email":"j@x.co","email_verified":true,"role":"user","avatar_service":"upload","avatar_photo_url":"/avatar?id=ab"}}"#.utf8))
                }
                return (Self.response(status: 200), Data(#"{"ok":true,"avatar_service":"upload","avatar_photo_url":"/avatar?id=ab"}"#.utf8))
            }
            try await viewModel.uploadAvatarPhoto(data: Self.imageData(.jpeg), mimeType: "image/jpeg")
            #expect(actions == ["avatar_upload", "auth_me"])
            #expect(contentType.hasPrefix("multipart/form-data; boundary="))
            #expect(viewModel.currentUser?.avatarService == "upload")
            #expect(viewModel.currentUser?.avatarPhotoUrl == "/avatar?id=ab")
        }
    }
}
