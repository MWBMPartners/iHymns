// BottomLiftTests.swift
// IHFeaturesTests
//
// ELI5: Checks how far the now-playing strip is lifted off the bottom of the screen: above the tab bar, the song's
// buttons and a set-list bar, but never so high that it reaches the top bar. Also checks when the song's buttons
// move up to the top bar, how much room a list beside a song leaves at its end, and that going Back keeps the book.
//
// DETAILED (#2403, D-125, D-130, D-134): the lift is a measured number, so each case sets the measured sizes.
import IHModels
import SwiftUI
import Testing
@testable import IHFeatures

@MainActor
@Suite("Bottom lift of the now-playing strip (#2403)")
struct BottomLiftTests {

    private func state(shell: CGFloat = 800, strip: CGFloat = 56, tab: CGFloat = 83, screen: CGFloat = 34) -> AppNavigationState {
        let s = AppNavigationState()
        s.shellHeight = shell
        s.bottomStripHeight = strip
        s.screenBottomInset = screen
        s.tabContentBottomInset = screen + tab
        s.rawTabInset = screen + tab
        return s
    }

    private func openSong(_ s: AppNavigationState, buttons: Bool, setlistBar: CGFloat = 0, hideTab: Bool = false) {
        let page = UUID()
        s.selectedSection = .search
        s.songPages[page] = buttons
        s.songPageSections[page] = .search
        if setlistBar > 0 { s.pageBottomBars[page] = setlistBar; s.songPageSections[page] = .search }
        s.tabBarHiddenForSong = hideTab
    }

    @Test("An ordinary page lifts the strip by the tab bar")
    func ordinaryPage() {
        #expect(state().bottomLift == 83)
    }

    @Test("A set-list bar alone lifts the strip by the bar")
    func setlistBarOnly() {
        let s = state()
        let bar = UUID()
        s.selectedSection = .home
        s.pageBottomBars[bar] = 70
        s.songPageSections[bar] = .home
        #expect(s.bottomLift == 70)
    }

    @Test("A song page with buttons and a set-list bar lifts by both, with the tab bar hidden")
    func songButtonsAndBar() {
        let s = state()
        openSong(s, buttons: true, setlistBar: 70, hideTab: true)
        #expect(s.bottomLift == AppNavigationState.songButtonsHeight + 70)
    }

    @Test("The lift is the larger of the tab bar and the buttons while the tab bar stays")
    func largerOfTabAndButtons() {
        let s = state()
        openSong(s, buttons: true)
        #expect(s.bottomLift == 83)
    }

    @Test("The lift stops where the top bar room starts, following the real sizes (the old fixed 120 is gone)")
    func roomCap() {
        // A short screen (phone sideways) with a tall strip and a tall set-list bar: only the real room is left.
        let s = state(shell: 390, strip: 150, tab: 60)
        openSong(s, buttons: true, setlistBar: 300, hideTab: true)
        #expect(s.liftRoom == 390 - AppNavigationState.topRoomReserve - 150)
        #expect(s.bottomLift == s.liftRoom)
        // A tall screen does not cap at 120: the lift can exceed it when the room is there.
        let tall = state(shell: 900, strip: 56)
        openSong(tall, buttons: true, setlistBar: 130, hideTab: true)
        #expect(tall.bottomLift == AppNavigationState.songButtonsHeight + 130)
        #expect(tall.bottomLift > 120)
    }

    @Test("The room never goes below zero, and an unmeasured shell sets no limit")
    func roomEdges() {
        let tiny = state(shell: 100, strip: 90)
        #expect(tiny.liftRoom == 0)
        #expect(tiny.bottomLift == 0)
        let unmeasured = state(shell: 0)
        #expect(unmeasured.bottomLift == 83)
    }

    @Test("A page in a tab that is not on screen does not lift the strip")
    func otherSectionIgnored() {
        let s = state()
        let page = UUID()
        s.selectedSection = .home
        s.songPages[page] = true
        s.songPageSections[page] = .favorites
        #expect(s.bottomLift == 83)
    }

    // MARK: song buttons placement (R2)

    @Test("A tab bar drawn at the bottom of a wide screen is noticed from 20 points")
    func tabBarAtBottomThreshold() {
        #expect(state(tab: 83).tabBarAtBottom)
        #expect(state(tab: 20).tabBarAtBottom)
        #expect(!state(tab: 19).tabBarAtBottom)
        #expect(!state(tab: 0).tabBarAtBottom)
    }

    @Test("Buttons go to the top bar when wide and short, or wide with a tab bar at the bottom")
    func placement() {
        #expect(SongButtonPlan.usesBottomBar(widthIsRegular: true, heightIsCompact: false, tabBarAtBottom: false))
        #expect(!SongButtonPlan.usesBottomBar(widthIsRegular: true, heightIsCompact: true, tabBarAtBottom: false))
        #expect(!SongButtonPlan.usesBottomBar(widthIsRegular: true, heightIsCompact: false, tabBarAtBottom: true))
        #expect(SongButtonPlan.usesBottomBar(widthIsRegular: false, heightIsCompact: false, tabBarAtBottom: true))
        #expect(SongButtonPlan.usesBottomBar(widthIsRegular: false, heightIsCompact: true, tabBarAtBottom: false))
    }

    // MARK: room at the end of a list beside a song (R3)

    @Test("A list beside an open song leaves the strip's height plus the lift above the tab bar")
    func listColumnMargin() {
        let s = state(strip: 56, tab: 0, screen: 20)
        #expect(s.listColumnBottomMargin == 56)          // S1: no song open: the list's margin replaces the shell's, so it is the strip's height
        openSong(s, buttons: true)
        #expect(s.listColumnBottomMargin == 56 + AppNavigationState.songButtonsHeight)
        let withBar = state(strip: 56, tab: 83)
        openSong(withBar, buttons: true)
        #expect(withBar.listColumnBottomMargin == 56)    // the tab bar already covers the lift
    }

    // MARK: S2 (a tab bar measured while held tall is not trusted when opened wide)

    @Test("The tab bar's height follows the latest report unless the tab bar is hidden for a song")
    func tabBarHeightFollowsLatestReport() {
        let s = state(tab: 49, screen: 0)                // held tall, tab bar drawn
        #expect(s.tabBarHeight == 49)
        s.tabBarHiddenForSong = true                     // a song opens: the shell stops updating its kept number
        s.rawTabInset = 0                                // opened wide: the page reports no tab bar at the bottom
        #expect(s.tabBarHeight == 49)                    // hidden: the kept number is used
        s.tabBarHiddenForSong = false
        #expect(s.tabBarHeight == 0)                     // shown again: the latest report wins, not the stale 49
        #expect(!s.tabBarAtBottom)
    }

    @Test("A tiny change in the measured height is rounded away")
    func tabBarHeightRounds() {
        let s = state(tab: 49, screen: 0)
        s.rawTabInset = 49.3
        #expect(s.tabBarHeight == 49)
    }

    // MARK: S2 (Back keeps the book)

    @Test("While a page is pushed on a collapsed split view, the sidebar report keeps the pick; the next Back clears it")
    func backKeepsBookWhilePagePushed() {
        let s = AppNavigationState()
        let song = SongID(rawValue: "HYM-0001")!
        s.show(.song(song), in: .home)
        s.open(SongID(rawValue: "HYM-0002")!, in: .home)
        let binding = s.compactColumnBinding(for: .home, isCollapsed: true)
        binding.wrappedValue = .sidebar
        #expect(s.selection[.home] != nil)
        s.goBack()
        binding.wrappedValue = .sidebar
        #expect(s.selection[.home] == nil)
    }
}
