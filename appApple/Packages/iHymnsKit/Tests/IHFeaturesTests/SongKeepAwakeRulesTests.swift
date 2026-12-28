// SongKeepAwakeRulesTests.swift
// IHFeaturesTests
//
// ELI5: Checks when a song screen keeps the screen awake: only with the Settings switch on and the app
// in front, and again after a sign-in (but not after a sign-out).
//
// DETAILED: D-102 and review finding 23 (#2380).
import Testing
import IHDesign
@testable import IHFeatures

@Suite("SongKeepAwakeRules")
struct SongKeepAwakeRulesTests {
    @Test("holds only with the switch on and the app in front")
    func holds() {
        #expect(SongKeepAwakeRules.shouldHold(switchOn: true, appActive: true))
        #expect(!SongKeepAwakeRules.shouldHold(switchOn: false, appActive: true))
        #expect(!SongKeepAwakeRules.shouldHold(switchOn: true, appActive: false))
    }

    @Test("a sign-in or a scope change holds again; a sign-out and an unknown reason do not")
    func afterReset() {
        #expect(SongKeepAwakeRules.holdsAgainAfterReset(reasonRaw: "signedIn", onScreen: true))
        #expect(SongKeepAwakeRules.holdsAgainAfterReset(reasonRaw: "scopeChanged", onScreen: true))
        #expect(!SongKeepAwakeRules.holdsAgainAfterReset(reasonRaw: "signedOut", onScreen: true))
        #expect(!SongKeepAwakeRules.holdsAgainAfterReset(reasonRaw: nil, onScreen: true))
    }

    @Test("a song that is not on screen (another tab, or a page pushed over it) never holds again (review round 2)")
    func notOnScreen() {
        #expect(!SongKeepAwakeRules.holdsAgainAfterReset(reasonRaw: "signedIn", onScreen: false))
        #expect(!SongKeepAwakeRules.holdsAgainAfterReset(reasonRaw: "scopeChanged", onScreen: false))
    }

    @Test("the switch key is device-only and named for D-102")
    func key() {
        #expect(IHReadingKeys.keepAwake == "ihKeepScreenAwakeOnSong")
    }
}
