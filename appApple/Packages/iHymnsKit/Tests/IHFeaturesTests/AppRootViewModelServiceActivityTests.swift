// AppRootViewModelServiceActivityTests.swift
// IHFeaturesTests
//
// ELI5: While a leader pages through a set list, the Lock Screen card should say "Song 2 of 3 · Next: ...",
// and say nothing about a service when the pager closes or nobody is hosting. (#2305 phase A3)

import Foundation
import Testing
import IHAPITestSupport
@testable import IHAPI
@testable import IHFeatures
@testable import IHLiveActivity
@testable import IHModels

@Suite("AppRootViewModel+LiveActivity — service line (#2305 A3)", .serialized)
struct AppRootViewModelServiceActivityTests {

    @Test("hosting: a page turn sends an update with the service line; closing the pager clears it; not hosting is a no-op")
    func serviceLineFlows() async throws {
        try await MockTransportLock.shared.withLock {
            MockURLProtocol.requestHandler = { request in
                switch action(from: request) {
                case "live_follow_create":
                    return (response(for: request), Data(#"{"ok":true,"code":"K7M4PQ","revision":0,"sessionId":42}"#.utf8))
                default:
                    return (response(for: request), Data(#"{"ok":true}"#.utf8))
                }
            }
            defer { MockURLProtocol.requestHandler = nil }

            let apiClient = APIClient(environment: .dev, session: MockURLProtocol.makeSession(), bearerToken: "deadbeef")
            let spy = SpyNowSingingActivityController()
            let viewModel = try await makeViewModel(apiClient: apiClient, nowSingingActivity: spy)
            let ids = ["MP-1", "MP-2", "MP-3"].compactMap { SongID(rawValue: $0) }
            let paging = try #require(ServicePaging(songIds: ids, songId: ids[1], slot: 1))

            // Not hosting yet: nothing is sent.
            await viewModel.hostServiceRunChanged(paging, nextTitle: "Amazing Grace")
            #expect(await spy.received.isEmpty)

            _ = try await viewModel.goLive()
            await waitUntil { await !spy.received.isEmpty }

            await viewModel.hostServiceRunChanged(paging, nextTitle: "Amazing Grace")
            await waitUntil { await spy.received.count >= 2 }
            guard case .update(let state) = await spy.received.last else { Issue.record("expected .update"); return }
            #expect(state.service?.positionText == "Song 2 of 3")
            #expect(state.service?.nextLine == "Next: Amazing Grace")

            // A title the build may not show arrives as nil: the line says only the position.
            await viewModel.hostServiceRunChanged(paging, nextTitle: nil)
            await waitUntil { await spy.received.count >= 3 }
            guard case .update(let hidden) = await spy.received.last else { Issue.record("expected .update"); return }
            #expect(hidden.service?.nextLine == "Next: song 3 of 3")

            await viewModel.hostServiceRunChanged(nil, nextTitle: nil)
            await waitUntil { await spy.received.count >= 4 }
            guard case .update(let cleared) = await spy.received.last else { Issue.record("expected .update"); return }
            #expect(cleared.service == nil)

            await viewModel.leaveLive()
        }
    }
}
