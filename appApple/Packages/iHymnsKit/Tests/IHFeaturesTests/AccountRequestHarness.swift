// AccountRequestHarness.swift
// IHFeaturesTests
//
// ELI5: The shared set-up for the tests that check what happens when a request to the account is still
// running and the person signs out, or someone else signs in. It builds a real `AppRootViewModel` over a
// pretend server and records which requests were sent and under which sign-in.
//
// DETAILED: #2300. Same shape as `AppRootViewModelSyncStatusTests` (real types, faked transport only, private
// `UserDefaults` for every notebook, an in-memory token store, never the Keychain, rule #60). Everything here is
// internal so several suites can share it; the names are prefixed `Request` so they never clash with the private
// helpers other test files declare.
import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHAuth
@testable import IHFeatures
@testable import IHLive
@testable import IHModels
@testable import IHPersistence

/// A thread-safe list of recorded strings.
final class RequestLog: @unchecked Sendable {
    private let lock = NSLock()
    private var items: [String] = []
    func add(_ item: String) { lock.lock(); items.append(item); lock.unlock() }
    var all: [String] { lock.lock(); defer { lock.unlock() }; return items }
    func count(_ item: String) -> Int { all.filter { $0 == item }.count }
}

/// A thread-safe flag.
final class RequestFlag: @unchecked Sendable {
    private let lock = NSLock()
    private var flag: Bool
    init(_ initial: Bool) { flag = initial }
    var value: Bool {
        get { lock.lock(); defer { lock.unlock() }; return flag }
        set { lock.lock(); flag = newValue; lock.unlock() }
    }
}

private actor RequestMemoryStore: TokenStoring {
    private var value: String?
    func save(_ token: String) async throws { value = token }
    func load() async throws -> String? { value }
    func delete() async throws { value = nil }
}

enum RequestHarness {
    static func response(status: Int) -> HTTPURLResponse {
        // swiftlint:disable:next force_unwrapping
        HTTPURLResponse(url: URL(string: "https://dev.ihymns.app/api")!, statusCode: status, httpVersion: nil, headerFields: nil)!
    }

    static func action(of request: URLRequest) -> String {
        (request.url?.query ?? "").split(separator: "&").first { $0.hasPrefix("action=") }.map { String($0.dropFirst("action=".count)) } ?? ""
    }

    static func bodyData(of request: URLRequest) -> Data {
        if let body = request.httpBody { return body }
        guard let stream = request.httpBodyStream else { return Data() }
        stream.open()
        defer { stream.close() }
        var data = Data()
        var buffer = [UInt8](repeating: 0, count: 65536)
        while stream.hasBytesAvailable {
            let read = stream.read(&buffer, maxLength: buffer.count)
            if read <= 0 { break }
            data.append(contentsOf: buffer[0..<read])
        }
        return data
    }

    /// Answers every account request with an empty, successful reply.
    static let okEmpty: @Sendable (String) -> (Int, Data) = { name in
        switch name {
        case "user_setlists": return (200, Data(#"{"setlists":[]}"#.utf8))
        case "favorites": return (200, Data(#"{"favorites":[]}"#.utf8))
        case "profile_sync": return (200, Data(#"{"cursor":0}"#.utf8))
        default: return (200, Data(#"{"setlists":[],"syncedAt":"2026-12-26 10:00:00"}"#.utf8))
        }
    }

    /// A signed-in view model (person 7, token "t") over a pretend server that answers with `handler`.
    @MainActor
    static func makeViewModel(handler: @escaping @Sendable (String) -> (Int, Data) = RequestHarness.okEmpty) async throws -> AppRootViewModel {
        let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), retryBaseDelaySeconds: 0.001)
        // swiftlint:disable:next force_unwrapping
        let defaults = UserDefaults(suiteName: "ih-request-tests-\(UUID().uuidString)")!
        defaults.set("dark", forKey: "ihAppearanceTheme")
        let viewModel = AppRootViewModel(
            sessionController: SessionController(tokenStore: RequestMemoryStore(), apiClient: apiClient),
            apiClient: apiClient,
            offlineStore: try OfflineStore(path: nil),
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            setlistSyncStateStore: SetlistSyncStateStore(defaults: defaults),
            setlistEditStampStore: SetlistEditStampStore(defaults: defaults),
            profileSync: ProfileSyncCoordinator(schema: try ProfileSchema.bundled(), defaults: defaults)
        )
        viewModel.syncMonitor.owner = DataOwnerStore(defaults: defaults)
        viewModel.syncMonitor.setAside = SetAsideStore(defaults: defaults)
        MockURLProtocol.requestHandler = { request in
            let name = action(of: request)
            if name == "auth_me" { return (response(status: 200), Data(#"{"user":{"id":7,"username":"j","display_name":"J","role":"user"}}"#.utf8)) }
            let (status, body) = handler(name)
            return (response(status: status), body)
        }
        try await viewModel.sessionController.signIn(token: "t")
        await viewModel.refreshCurrentUser()
        return viewModel
    }

    /// A set list that exists only on the device, loaded into the view model.
    @MainActor
    static func localSetlist(_ viewModel: AppRootViewModel, name: String = "Sunday") async throws -> Setlist {
        let list = Setlist(id: Setlist.makeId(), name: name)
        try await viewModel.offlineStore.upsertSetlist(list)
        viewModel.hasLoadedSetlistsFromCache = false
        await viewModel.loadSetlistsIfNeeded()
        return list
    }
}
