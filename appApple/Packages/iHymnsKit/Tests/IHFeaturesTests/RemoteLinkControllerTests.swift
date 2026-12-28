// RemoteLinkControllerTests.swift
// IHFeaturesTests
//
// ELI5: Checks that the phone's one TV link is owned in one place and is not dropped by leaving a
// screen or by the app going to the background and coming back.
//
// DETAILED: R1 (#2345). The coordinator is built on an in-memory address book (nothing touches the
// Keychain, rule #60). Building the controller starts no networking; a scene change before anyone
// asked for a link builds nothing.
import Foundation
import SwiftUI
import IHLive
import IHModels
import Testing
@testable import IHFeatures

@MainActor
@Suite("RemoteLinkController (R1)")
struct RemoteLinkControllerTests {
    private func makeController(records: [PairedTVRecord] = []) async -> (RemoteLinkController, InMemoryPairedTVStore) {
        let store = InMemoryPairedTVStore()
        for record in records { await store.save(record) }
        return (RemoteLinkController(makeCoordinator: { RemoteControlCoordinator(store: store) }), store)
    }

    private func record(_ name: String, _ fingerprint: String) -> PairedTVRecord {
        PairedTVRecord(fingerprintHex: fingerprint, name: name, token: "t", lastAddress: nil, pairedAt: Date(), lastConnectedAt: nil)
    }

    @Test("building the controller, or a scene change, builds no link")
    func nothingStartsAtLaunch() async {
        let (controller, _) = await makeController()
        #expect(!controller.hasCoordinator)
        await controller.setScenePhaseActive(false)
        await controller.setScenePhaseActive(true)
        #expect(!controller.hasCoordinator)
        #expect(!controller.hasPairedTV)
        #expect(controller.nowShowing == nil)
    }

    @Test("prepare() reads the saved TVs without starting the link")
    func prepareOnlyReads() async {
        let (controller, _) = await makeController(records: [record("Hall", String(repeating: "a", count: 64))])
        await controller.prepare()
        #expect(controller.hasPairedTV)
        #expect(!controller.coordinator.isStarted)
    }

    @Test("leaving a screen keeps the link: the same coordinator stays started through background and return")
    func linkSurvivesScreensAndBackground() async {
        let (controller, _) = await makeController(records: [record("Hall", String(repeating: "b", count: 64))])
        await controller.startLink()
        let first = controller.coordinator
        #expect(first.isStarted)
        // The TV Remote screen appearing again is a repeat start: no new link.
        await controller.startLink()
        #expect(controller.coordinator === first)
        await controller.setScenePhaseActive(false)
        #expect(first.isStarted)
        await controller.setScenePhaseActive(true)
        #expect(controller.coordinator === first)
        #expect(first.isStarted)
    }

    @Test("with no TV paired, Show on TV asks to pair and sends nothing")
    func noTVPaired() async {
        let (controller, _) = await makeController()
        let result = await controller.showOnTV(SongID(rawValue: "MP-1008")!, interactive: false, confirmedReplace: false)
        #expect(result == .needs(.noTV))
    }

    @Test("the button with no TV paired shows the pairing question at once and builds no link (D-075)")
    func buttonWithNoTVExplainsWithoutNetworking() async {
        let (controller, _) = await makeController()
        controller.showOnTV(SongID(rawValue: "MP-1008")!)
        #expect(controller.prompt == .noTV)
        #expect(!controller.hasCoordinator)
        #expect(!controller.isShowing)
        #expect(RemoteLinkController.noTVExplanation.split(separator: "\n").count == 2)
    }

    @Test("with two TVs paired and none connected, Show on TV asks which")
    func twoTVsAsk() async {
        let (controller, _) = await makeController(records: [
            record("Hall", String(repeating: "c", count: 64)), record("Chapel", String(repeating: "d", count: 64))
        ])
        let result = await controller.showOnTV(SongID(rawValue: "MP-1008")!, interactive: false, confirmedReplace: false)
        guard case .needs(.chooseTV(let choices, _)) = result else { Issue.record("expected chooseTV, got \(result)"); return }
        #expect(choices.count == 2)
    }

    @Test("S3: every remote screen shares ONE service mirror, and the coordinator uses it")
    func oneServiceMirror() async {
        let (controller, _) = await makeController()
        var made = 0
        let make: () -> ServiceMirrorController = {
            made += 1
            return ServiceMirrorController(send: { _, _, _, _ in 1 })
        }
        let first = controller.serviceMirror(making: make)
        let second = controller.serviceMirror(making: make)
        #expect(first === second)
        #expect(made == 1)
        #expect(controller.coordinator.serviceMirror === first)
    }

    @Test("S5: only the newest screen on show asks the question; the one underneath takes over when it closes")
    func newestPromptHostAsks() async {
        let (controller, _) = await makeController()
        let window = UUID()
        let root = UUID(), sheet = UUID()
        controller.registerPromptHost(root, window: window)
        controller.showOnTV(SongID(songbookAbbreviation: "CP", number: 1), from: window)
        #expect(controller.isPromptHost(root, window: window))
        controller.registerPromptHost(sheet, window: window)
        #expect(controller.isPromptHost(sheet, window: window))
        #expect(!controller.isPromptHost(root, window: window))
        controller.unregisterPromptHost(sheet, window: window)
        #expect(controller.isPromptHost(root, window: window))
    }

    @Test("review round 2: with two windows the question is asked in the window that was tapped, not the newest window")
    func questionGoesToTheTappedWindow() async {
        let (controller, _) = await makeController()
        let windowA = UUID(), windowB = UUID()
        let hostA = UUID(), hostB = UUID()
        controller.registerPromptHost(hostA, window: windowA)
        controller.registerPromptHost(hostB, window: windowB)   // the newer window
        controller.showOnTV(SongID(songbookAbbreviation: "CP", number: 1), from: windowA)
        #expect(controller.isPromptHost(hostA, window: windowA))
        #expect(!controller.isPromptHost(hostB, window: windowB))
        controller.dismissPrompt()
        controller.showOnTV(SongID(songbookAbbreviation: "CP", number: 1), from: windowB)
        #expect(controller.isPromptHost(hostB, window: windowB))
        #expect(!controller.isPromptHost(hostA, window: windowA))
    }

    @Test("review round 2: closing a window forgets it, so a later question is not left waiting for it")
    func closedWindowIsForgotten() async {
        let (controller, _) = await makeController()
        let window = UUID(), host = UUID()
        controller.registerPromptHost(host, window: window)
        controller.unregisterPromptHost(host, window: window)
        #expect(!controller.isPromptHost(host, window: window))
        #expect(controller.promptHostsByWindow[window] == nil)
    }
    @Test("review round 3: a screen with no window id still asks (nil on either side means any window)")
    func missingWindowIdFallsBackToAnyWindow() async {
        let (controller, _) = await makeController()
        let host = UUID(), window = UUID()
        // Host hung where no id was set; the button has a real id.
        controller.registerPromptHost(host, window: nil)
        controller.showOnTV(SongID(songbookAbbreviation: "CP", number: 1), from: window)
        #expect(controller.isPromptHost(host, window: nil))
        // Button with no id; host with a real id.
        let (second, _) = await makeController()
        second.registerPromptHost(host, window: window)
        second.showOnTV(SongID(songbookAbbreviation: "CP", number: 1), from: nil)
        #expect(second.isPromptHost(host, window: window))
        // Both missing.
        let (third, _) = await makeController()
        third.registerPromptHost(host, window: nil)
        third.showOnTV(SongID(songbookAbbreviation: "CP", number: 1))
        #expect(third.isPromptHost(host, window: nil))
    }

    @Test("review round 3: the window id has NO default, so a screen that is not given one is visible, not silently wrong")
    func windowEnvironmentDefaultIsNil() {
        #expect(EnvironmentValues().ihPromptWindow == nil)
        var values = EnvironmentValues()
        let id = UUID()
        values.ihPromptWindow = id
        #expect(values.ihPromptWindow == id)
    }
}
