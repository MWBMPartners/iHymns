// IHOpeningTests.swift
// iHymns — IHDesignTests
//
// Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: checks the opening's stopwatch, its once-per-launch rule, its switches and its files.
import Foundation
import SwiftUI
import Testing
@testable import IHDesign

@Suite("IHOpening (D-051, #2298)")
struct IHOpeningTests {
    @Test("Never longer than 2.5 seconds in any mode")
    func durations() {
        #expect(IHOpeningMode.full.duration == 2.5)
        #expect(IHOpeningMode.reducedMotion.duration <= 2.5)
        #expect(IHOpeningMode.watch.duration <= 2.5)
    }

    @Test("Reduce Motion and the Watch get the still; everyone else the full movement")
    func modeChoice() {
        #expect(IHOpeningMode.choose(reduceMotion: false, isWatch: false) == .full)
        #expect(IHOpeningMode.choose(reduceMotion: true, isWatch: false) == .reducedMotion)
        #expect(IHOpeningMode.choose(reduceMotion: false, isWatch: true) == .watch)
    }

    @Test("Starts clear and ends fully transparent")
    func startAndEnd() {
        let first = IHOpeningTimeline.frame(progress: 0, liftUnits: 600)
        #expect(first.wholeOpacity == 1 && first.boardOpacity == 0 && first.nameOpacity == 0)
        let last = IHOpeningTimeline.frame(progress: 1, liftUnits: 600)
        #expect(last.wholeOpacity == 0)
        #expect(last.liftY == -600)
    }

    @Test("The cards slide in from their own sides and settle at zero")
    func cards() {
        let early = IHOpeningTimeline.frame(progress: 0.14, liftUnits: 600)
        #expect(early.iOffsetX == -30 && early.hOffsetX == 30)
        let settled = IHOpeningTimeline.frame(progress: 0.6, liftUnits: 600)
        #expect(settled.iOffsetX == 0 && settled.hOffsetX == 0 && settled.nameOpacity == 1)
    }

    @Test("The board dips a little, then lifts clear of the screen")
    func dipThenLift() {
        let dip = IHOpeningTimeline.frame(progress: 0.688, liftUnits: 600)
        #expect(abs(dip.liftY - IHOpeningTimeline.dipUnits) < 0.01)
        let nearEnd = IHOpeningTimeline.frame(progress: 0.968, liftUnits: 600)
        #expect(abs(nearEnd.liftY + 600) < 0.01)
    }

    @Test("The still picture holds, then fades to nothing")
    func still() {
        let mode = IHOpeningMode.reducedMotion
        let held = IHOpeningTimeline.frame(elapsed: 0.2, mode: mode, liftUnits: 600)
        #expect(held.wholeOpacity == 1 && held.liftY == 0 && held.iOffsetX == 0)
        let gone = IHOpeningTimeline.frame(elapsed: mode.duration, mode: mode, liftUnits: 600)
        #expect(gone.wholeOpacity == 0)
    }

    @Test("Switches: opening on by default, sound off by default")
    func defaults() {
        let suite = UserDefaults(suiteName: "IHOpeningTests-\(UUID().uuidString)")!
        #expect(IHOpeningSettings.showOpening(defaults: suite))
        #expect(!IHOpeningSettings.openingSound(defaults: suite))
        suite.set(false, forKey: IHOpeningSettings.showKey)
        #expect(!IHOpeningSettings.showOpening(defaults: suite))
    }

    @MainActor
    @Test("The gate answers yes once per launch, and never in the background or when switched off")
    func gate() {
        let once = IHOpeningGate()
        #expect(once.claim(isEnabled: true, isInForeground: true))
        #expect(!once.claim(isEnabled: true, isInForeground: true))
        let background = IHOpeningGate()
        #expect(!background.claim(isEnabled: true, isInForeground: false))
        #expect(!background.claim(isEnabled: true, isInForeground: true))
        let off = IHOpeningGate()
        #expect(!off.claim(isEnabled: false, isInForeground: true))
        #expect(!off.claim(isEnabled: true, isInForeground: true))
    }

    @MainActor
    @Test("VoiceOver running skips the opening for the whole launch; without it the opening plays")
    func voiceOverSkips() {
        let speaking = IHOpeningGate()
        #expect(!speaking.claim(isEnabled: true, isInForeground: true, isVoiceOverRunning: true))
        // The first question decides for the whole launch, even if VoiceOver is switched off a moment later.
        #expect(!speaking.claim(isEnabled: true, isInForeground: true, isVoiceOverRunning: false))
        let quiet = IHOpeningGate()
        #expect(quiet.claim(isEnabled: true, isInForeground: true, isVoiceOverRunning: false))
        let omitted = IHOpeningGate()
        #expect(omitted.claim(isEnabled: true, isInForeground: true))
    }

    @Test("The sound file ships in the package")
    func resources() {
        #if !os(watchOS)
        #expect(Bundle.module.url(forResource: IHOpeningSound.resourceName, withExtension: "m4a", subdirectory: "Audio") != nil)
        #endif
    }
}
