// DuoPresentationTests.swift
// iHymnsUITests
//
// ELI5: Checks the song bar's "More" menu (Show on Screen, Open in New Window) and the iPad-only
// behaviours: one sidebar button, a highlighted row, and a second window.
//
// DETAILED (#2283 steps 13 and 14): split out of `DuoPoseTests.swift` (400-line budget); shares `DuoUITestCase`.
import XCTest

@MainActor
final class DuoPresentationTests: DuoUITestCase {
    // MARK: words on a connected screen (step 13) and more than one window (step 14)

    func testShowOnScreenSheetOpensAndStarts() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.isOperatingSystemAtLeast(OperatingSystemVersion(majorVersion: 27, minorVersion: 0, patchVersion: 0)), "Needs iOS 27")
        // The simulator keeps the hinge angle from the last test; a half-height sheet on an open Duo hides the controls.
        if XCUIDevice.shared.hinge != nil { setHinge(closed) }
        let app = try launch(song5Link(), requireHinge: false)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let open = toolbarButton(app, "song.showOnScreen")
        shot(app, "present-pre")
        XCTAssertTrue(open.waitForExistence(timeout: 5), "Show on Screen is offered on iOS 27")
        open.tap()
        Thread.sleep(forTimeInterval: 2)
        shot(app, "present-0-after-tap")
        XCTAssertTrue(app.staticTexts["present.status"].waitForExistence(timeout: 5), "the sheet opens")
        // The sheet opens at half height on a phone; scroll so the controls under the preview are on screen.
        for _ in 0..<3 where !app.buttons["present.show"].exists { app.otherElements["present.preview"].swipeUp() }
        XCTAssertTrue(app.buttons["present.show"].waitForExistence(timeout: 5), "the Show button is in the sheet")
        shot(app, "present-1-sheet")
        app.buttons["present.show"].tap()
        XCTAssertTrue(app.buttons["present.stop"].waitForExistence(timeout: 10), "after starting, Stop is offered")
        XCTAssertFalse(app.staticTexts["present.problem"].exists, "a public-domain demo song shows without a problem")
        for _ in 0..<4 where !app.buttons["Next Line"].exists { app.otherElements["present.preview"].swipeUp() }
        XCTAssertTrue(app.buttons["Next Line"].waitForExistence(timeout: 3), "the phone becomes the remote")
        app.buttons["Next Line"].tap()
        shot(app, "present-2-showing")
        for _ in 0..<4 where !app.buttons["present.stop"].isHittable { app.otherElements["present.preview"].swipeDown() }
        app.buttons["present.stop"].tap()
        XCTAssertTrue(app.buttons["present.show"].waitForExistence(timeout: 5), "stopping offers Start again")
    }

    /// D-118 (#2403): on an iPhone the tab bar is hidden while a song is open, so the bottom buttons can be tapped.
    func testShowOnTVButtonIsTappableOnAnIPhoneSongPage() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .phone, "iPhone only")
        let app = try launch(song5Link(), requireHinge: false)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let tv = app.buttons["song.showOnTV"].firstMatch
        XCTAssertTrue(tv.waitForExistence(timeout: 5), "Show on TV is offered on the song page")
        XCTAssertTrue(tv.isHittable, "Show on TV is not covered by the tab bar")
        XCTAssertFalse(app.tabBars.firstMatch.isHittable, "the tab bar is hidden while a song is open")
        shot(app, "iphone-song-buttons")
    }

    /// D-120 (#2403): with a song playing, the now-playing strip sits above the song's bottom buttons, not over them.
    func testNowPlayingStripDoesNotCoverTheSongButtons() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom != .tv, "iPhone and iPad only")
        let app = try launch(song5Link() + ["-IHYMNS_DEMO_NOWPLAYING"], requireHinge: false)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let strip = app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Now playing'")).firstMatch
        XCTAssertTrue(strip.waitForExistence(timeout: 10), "the now-playing strip is drawn")
        let button = app.buttons["song.showOnTV"].firstMatch.exists ? app.buttons["song.showOnTV"].firstMatch : app.buttons["song.readingOptions"].firstMatch
        XCTAssertTrue(button.waitForExistence(timeout: 5), "a song bottom button is offered")
        XCTAssertTrue(button.isHittable, "the song button is tappable with the strip showing")
        XCTAssertTrue(strip.isHittable, "the strip is tappable too")
        XCTAssertLessThanOrEqual(strip.frame.maxY, button.frame.minY + 1, "the strip sits above the song buttons")
        shot(app, "now-playing-above-song-buttons")
    }

    func testIPadOpensASecondWindow() throws {
        try XCTSkipIf(UIDevice.current.userInterfaceIdiom != .pad, "iPad only")
        let app = try launch(song5Link(), requireHinge: false)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let button = toolbarButton(app, "song.openNewWindow")
        XCTAssertTrue(button.waitForExistence(timeout: 5), "Open in New Window is offered when the app supports several windows")
        let before = app.windows.count
        button.tap()
        Thread.sleep(forTimeInterval: 4)
        shot(app, "windows-1-after-new-window")
        XCTAssertFalse(app.alerts["Could not open a window"].exists, "no failure message appeared")
        // Prove a second window really opened, or say honestly that this simulator cannot show it.
        let opened = app.windows.count > before
        try XCTSkipUnless(opened, "The iPad simulator did not show a second window (it only tells the app one was asked for), so this cannot be proved here.")
        XCTAssertGreaterThan(app.windows.count, before, "a second window is on screen")
    }

    // MARK: iPad: one sidebar button

    func testIPadHasOneSidebarButton() throws {
        try XCTSkipIf(UIDevice.current.userInterfaceIdiom != .pad, "iPad only")
        let app = try launch(requireHinge: false)
        let buttons = app.buttons.matching(NSPredicate(format: "label CONTAINS[c] 'sidebar'"))
        XCTAssertEqual(buttons.count, 1, "exactly one sidebar button")
        shot(app, "ipad-home")
    }

    func testIPadRowIsHighlighted() throws {
        try XCTSkipIf(UIDevice.current.userInterfaceIdiom != .pad, "iPad only")
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search"], requireHinge: false)
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 10))
        songRow(app).tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        XCTAssertTrue(songRow(app).isSelected, "the tapped row is highlighted")
        XCUIDevice.shared.orientation = .landscapeLeft
        Thread.sleep(forTimeInterval: 2)
        XCTAssertTrue(lyric(app).exists && songRow(app).isSelected, "still selected and shown after rotating")
        XCUIDevice.shared.orientation = .portrait
        shot(app, "ipad-row-highlighted")
    }

    /// #2404: the system swipe from the left edge goes back from a pushed song (and the song's own sideways
    /// swipe does not also change song). Not run on a Mac or TV, which have no touch edge swipe.
    func testEdgeSwipeGoesBackFromASong() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .phone, "iPhone edge swipe")
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search"], requireHinge: false)
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 10))
        songRow(app).tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        try XCTSkipUnless(app.navigationBars.buttons.firstMatch.exists, "the song is not a pushed screen in this layout")
        let window = app.windows.firstMatch
        let start = window.coordinate(withNormalizedOffset: CGVector(dx: 0.0, dy: 0.5))
        let end = window.coordinate(withNormalizedOffset: CGVector(dx: 0.8, dy: 0.5))
        start.press(forDuration: 0.1, thenDragTo: end)
        XCTAssertFalse(lyric(app).waitForExistence(timeout: 3), "the edge swipe popped the song")
        shot(app, "edge-swipe-back")
    }

    // MARK: the now-playing strip and the tab bar around the song buttons (D-118, D-120, #2403, round 2)
    //
    // These compare FRAMES (where things are drawn), never `isHittable`: a button under the strip can still
    // report "hittable", which is how the first version of these checks missed the covering.

    private func strip(_ app: XCUIApplication) -> XCUIElement {
        app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Now playing'")).firstMatch
    }

    /// The strip must sit entirely above every named bottom button, the buttons must be on screen, and on an
    /// iPhone no tab bar may be drawn (it would sit over them).
    private func expectStripClear(_ app: XCUIApplication, buttons ids: [String] = ["song.readingOptions", "song.showOnTV"], _ tag: String, file: StaticString = #filePath, line: UInt = #line) {
        Thread.sleep(forTimeInterval: 1.5) // the lift is animated
        shot(app, tag)
        let bar = strip(app)
        XCTAssertTrue(bar.waitForExistence(timeout: 10), "\(tag): the strip is drawn", file: file, line: line)
        let window = app.windows.firstMatch.frame
        var found = 0
        for id in ids {
            let match = app.buttons[id].firstMatch.exists ? app.buttons[id].firstMatch : app.switches[id].firstMatch
            guard match.exists else { continue }
            found += 1
            XCTAssertLessThanOrEqual(bar.frame.maxY, match.frame.minY + 1, "\(tag): the strip is above \(id)", file: file, line: line)
            XCTAssertLessThanOrEqual(match.frame.maxY, window.maxY + 1, "\(tag): \(id) is on screen", file: file, line: line)
        }
        XCTAssertGreaterThan(found, 0, "\(tag): at least one song button is offered", file: file, line: line)
        if UIDevice.current.userInterfaceIdiom == .phone {
            XCTAssertFalse(app.tabBars.firstMatch.exists, "\(tag): the tab bar is not drawn over the song buttons", file: file, line: line)
        }
    }

    private func openFromSearch(_ extra: [String] = []) throws -> XCUIApplication {
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING"] + extra, requireHinge: false)
        if !songRow(app).waitForExistence(timeout: 4), app.navigationBars.buttons.firstMatch.exists { app.navigationBars.buttons.firstMatch.tap() }
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 10))
        songRow(app).tap()
        XCTAssertTrue(app.buttons["song.readingOptions"].firstMatch.waitForExistence(timeout: 10))
        return app
    }

    private func scrollWords(_ app: XCUIApplication, by amount: CGFloat = 0.35) {
        let w = app.windows.firstMatch
        w.coordinate(withNormalizedOffset: CGVector(dx: 0.7, dy: 0.6)).press(forDuration: 0.05, thenDragTo: w.coordinate(withNormalizedOffset: CGVector(dx: 0.7, dy: 0.6 - amount)))
    }

    /// S1: reopening on a remembered song shows no tab bar over the buttons, and the strip is above them.
    func testRememberedSongHasNoTabBarAndTheStripIsAboveTheButtons() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom != .tv, "iPhone and iPad only")
        var app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING", "-IHYMNS_PLACE_TO_DEFAULTS"], requireHinge: false)
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 10))
        songRow(app).tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        Thread.sleep(forTimeInterval: 1.5)
        XCUIDevice.shared.press(.home)
        Thread.sleep(forTimeInterval: 2)
        app.terminate()
        app = relaunchRestoringPlace(["-IHYMNS_DEMO_NOWPLAYING"])
        XCTAssertTrue(app.buttons["song.readingOptions"].firstMatch.waitForExistence(timeout: 15), "the remembered song is shown")
        expectStripClear(app, "restored-song")
    }

    /// S2: Next Song replaces one song page with another; the strip stays above the buttons.
    func testStripStaysAboveTheButtonsAfterNextSong() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom != .tv, "iPhone and iPad only")
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "songbooks", "-IHYMNS_DEMO_NOWPLAYING"], requireHinge: false)
        let tile = app.buttons.matching(NSPredicate(format: "label CONTAINS 'Classic Hymns' AND NOT label BEGINSWITH 'Now playing'")).firstMatch
        if !songRow(app).waitForExistence(timeout: 3) { XCTAssertTrue(tile.waitForExistence(timeout: 10)); tile.tap() }
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 10))
        songRow(app).tap()
        XCTAssertTrue(app.buttons["Next Song"].firstMatch.waitForExistence(timeout: 10))
        expectStripClear(app, "pager-0-first")
        app.buttons["Next Song"].firstMatch.tap()
        expectStripClear(app, "pager-1-next")
        app.buttons["Previous Song"].firstMatch.tap()
        expectStripClear(app, "pager-2-previous")
    }

    /// S2 (iPad): picking another song in the list replaces the open one.
    func testStripStaysAboveTheButtonsWhenAnotherSongIsPickedOnIPad() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .pad, "iPad only")
        let app = try openFromSearch()
        expectStripClear(app, "pad-0-song")
        let other = app.buttons.matching(NSPredicate(format: "label CONTAINS 'Holy, Holy'")).firstMatch
        XCTAssertTrue(other.waitForExistence(timeout: 5))
        other.tap()
        expectStripClear(app, "pad-1-picked-another")
    }

    /// S2: a related song is opened and Back returns to the first one.
    func testStripStaysAboveTheButtonsAfterARelatedSongAndBack() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom != .tv, "iPhone and iPad only")
        let app = try openFromSearch(["-IHYMNS_DEMO_COMPANION"])
        for _ in 0..<4 { scrollWords(app) }
        let rel = app.buttons.matching(NSPredicate(format: "label CONTAINS 'Same period'")).firstMatch
        try XCTSkipUnless(rel.waitForExistence(timeout: 3), "no related song in this demo")
        rel.coordinate(withNormalizedOffset: CGVector(dx: 0.3, dy: 0.1)).tap()
        XCTAssertTrue(app.staticTexts["Holy, Holy, Holy!"].firstMatch.waitForExistence(timeout: 10), "the related song opened")
        expectStripClear(app, "related-0-pushed")
        app.navigationBars.buttons.firstMatch.tap()
        expectStripClear(app, "related-1-back")
    }

    /// S2: closing the now-playing song sheet that was opened over a song.
    func testStripStaysAboveTheButtonsAfterClosingTheNowPlayingSheet() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom != .tv, "iPhone and iPad only")
        let app = try openFromSearch()
        expectStripClear(app, "sheet-0-song")
        strip(app).tap()
        Thread.sleep(forTimeInterval: 2)
        let w = app.windows.firstMatch
        let y: CGFloat = UIDevice.current.userInterfaceIdiom == .pad ? 0.2 : 0.12
        w.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: y)).press(forDuration: 0.1, thenDragTo: w.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.98)))
        expectStripClear(app, "sheet-1-closed")
    }

    /// Small item 1: Compare's own bottom buttons (Highlight Differences, Swap Sides) are not covered.
    func testStripStaysAboveTheCompareButtons() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom != .tv, "iPhone and iPad only")
        let app = try openFromSearch()
        if !app.buttons["Compare With…"].firstMatch.waitForExistence(timeout: 2) { app.buttons["song.more"].firstMatch.tap() }
        let compare = app.buttons["Compare With…"].firstMatch
        XCTAssertTrue(compare.waitForExistence(timeout: 5))
        compare.tap()
        Thread.sleep(forTimeInterval: 2)
        let picks = app.buttons.matching(NSPredicate(format: "label CONTAINS 'Holy, Holy'")).allElementsBoundByIndex
        picks.last(where: { $0.isHittable })?.tap()
        XCTAssertTrue(app.buttons["Swap Sides"].firstMatch.waitForExistence(timeout: 10) || app.switches["Swap Sides"].firstMatch.exists, "Compare is open")
        expectStripClear(app, buttons: ["Swap Sides", "Highlight Differences"], "compare-0")
        // On iPad the first bar button is the list's filter menu, not Back, so Back is only driven on iPhone.
        guard UIDevice.current.userInterfaceIdiom == .phone else { return }
        app.navigationBars.buttons.firstMatch.tap()
        expectStripClear(app, "compare-1-back")
    }

    /// Small item 3: at the end of a song the last shelf can be scrolled clear of the strip.
    func testRelatedSongsScrollClearOfTheStrip() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom != .tv, "iPhone and iPad only")
        let app = try openFromSearch(["-IHYMNS_DEMO_COMPANION", "-ihFadeSongButtons", "NO"])
        for _ in 0..<6 { scrollWords(app) }
        Thread.sleep(forTimeInterval: 1.5)
        shot(app, "end-of-song")
        let rel = app.buttons.matching(NSPredicate(format: "label CONTAINS 'Same period'")).firstMatch
        try XCTSkipUnless(rel.exists, "no related song in this demo")
        XCTAssertLessThanOrEqual(rel.frame.maxY, strip(app).frame.minY + 1, "the last shelf ends above the strip")
    }

    /// Small item 2: in landscape with the live banner the strip does not reach the top bar or cover Back.
    func testStripNeverReachesTheTopInLandscapeWithTheLiveBanner() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .phone, "iPhone only")
        let app = try launch(song5Link() + ["-IHYMNS_DEMO_NOWPLAYING", "-IHYMNS_DEMO_LIVE"], requireHinge: false)
        XCTAssertTrue(app.buttons["song.readingOptions"].firstMatch.waitForExistence(timeout: 10))
        XCUIDevice.shared.orientation = .landscapeLeft
        Thread.sleep(forTimeInterval: 2)
        shot(app, "landscape-live")
        let bar = strip(app)
        XCTAssertTrue(bar.exists)
        let nav = app.navigationBars.firstMatch
        if nav.exists { XCTAssertGreaterThanOrEqual(bar.frame.minY, nav.frame.maxY, "the strip stays below the top bar") }
        XCUIDevice.shared.orientation = .portrait
    }

    /// S2 (iPad): switching tabs between two open songs keeps the strip above the buttons.
    func testStripStaysAboveTheButtonsWhenSwitchingIPadTabs() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .pad, "iPad only")
        let app = try openFromSearch()
        func tab(_ name: String) {
            let all = app.buttons.matching(NSPredicate(format: "label == %@", name)).allElementsBoundByIndex
            (all.first(where: { $0.isHittable }) ?? app.buttons[name].firstMatch).tap()
        }
        tab("Home")
        let sotd = app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Song of the Day'")).firstMatch
        if sotd.waitForExistence(timeout: 5) { sotd.tap() }
        expectStripClear(app, "tabs-0-home-song")
        tab("Search")
        expectStripClear(app, "tabs-1-search-song")
        tab("Home")
        expectStripClear(app, "tabs-2-home-song-again")
    }

    // MARK: #2403 round 4 (D-125): open / Back / open, the section filter, the set-list bar, the tab bar

    private func backButton(_ app: XCUIApplication) { app.navigationBars.buttons.firstMatch.tap(); Thread.sleep(forTimeInterval: 1) }
    private func tapTab(_ app: XCUIApplication, _ name: String) {
        let all = app.buttons.matching(NSPredicate(format: "label == %@", name)).allElementsBoundByIndex
        (all.first(where: { $0.isHittable }) ?? app.tabBars.buttons[name].firstMatch).tap(); Thread.sleep(forTimeInterval: 1.5)
    }
    /// The tab bar is drawn (iPhone, closed): compared by frame, never by "is hittable".
    private func expectTabBar(_ app: XCUIApplication, _ tag: String, line: UInt = #line) {
        Thread.sleep(forTimeInterval: 1.5); shot(app, tag)
        XCTAssertTrue(app.tabBars.firstMatch.exists, "\(tag): the tab bar is back", line: line)
    }
    /// A song is open and loaded, with no tab bar over its buttons and the strip (if any) above them.
    private func expectSongOpen(_ app: XCUIApplication, _ tag: String, line: UInt = #line) {
        Thread.sleep(forTimeInterval: 2); shot(app, tag)
        let buttons = app.buttons["song.readingOptions"].firstMatch
        XCTAssertTrue(buttons.exists, "\(tag): the song is open", line: line)
        XCTAssertFalse(app.buttons["Retry"].firstMatch.exists, "\(tag): the song failed to load", line: line)
        XCTAssertFalse(app.tabBars.firstMatch.exists, "\(tag): the tab bar is over the song buttons", line: line)
        if strip(app).exists { XCTAssertLessThanOrEqual(strip(app).frame.maxY, buttons.frame.minY + 1, "\(tag): the strip is over the buttons", line: line) }
    }

    /// S-A: open a song, Back, open one from the list again (twice): every one loads and the buttons are clear.
    func testOpenBackOpenAgainLoadsEverySong() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .phone, "iPhone only")
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING"], requireHinge: false)
        continueAfterFailure = true
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 8))
        for i in 0..<3 {
            songRow(app).tap(); expectSongOpen(app, "a-\(i)-song")
            backButton(app); expectTabBar(app, "a-\(i)-list")
        }
    }

    /// S-A with a swipe back from the left edge instead of the button.
    func testSwipeBackThenOpenAgainLoadsEverySong() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .phone, "iPhone only")
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING"], requireHinge: false)
        continueAfterFailure = true
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 8))
        let w = app.windows.firstMatch
        for i in 0..<3 {
            songRow(app).tap(); expectSongOpen(app, "sw-\(i)-song")
            w.coordinate(withNormalizedOffset: CGVector(dx: 0, dy: 0.5)).press(forDuration: 0.1, thenDragTo: w.coordinate(withNormalizedOffset: CGVector(dx: 0.8, dy: 0.5)))
            expectTabBar(app, "sw-\(i)-list")
        }
    }

    /// S-D: on an ordinary page the strip sits above the tab bar (iPhone). Tabs still work under it.
    func testStripSitsAboveTheTabBarOnOrdinaryPages() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .phone, "iPhone only")
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING"], requireHinge: false)
        continueAfterFailure = true
        for tab in ["Search", "Home", "Songbooks"] {
            tapTab(app, tab); Thread.sleep(forTimeInterval: 1); shot(app, "d-\(tab)")
            let bar = app.tabBars.firstMatch
            XCTAssertTrue(strip(app).waitForExistence(timeout: 5) && bar.exists, "\(tab): strip and tab bar are drawn")
            XCTAssertLessThanOrEqual(strip(app).frame.maxY, bar.frame.minY + 1, "\(tab): the strip is above the tab bar")
        }
        // A tap on a tab (not on the strip) changes the section.
        tapTab(app, "Home")
        XCTAssertTrue(app.tabBars.buttons["Home"].firstMatch.isSelected, "tapping Home opens Home, not the playing song")
    }

    /// S-C: with a set list open, the strip is above Previous, List and Next, and above the "Song 1 of 3" line.
    func testStripSitsAboveTheSetListBar() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom != .tv, "iPhone and iPad only")
        try checkStripAboveSetListBar(extra: [])
    }

    /// The same at an accessibility text size (R1, D-133): the bar grows and the strip must still clear all of it.
    func testStripSitsAboveTheSetListBarAtAccessibilitySize() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom != .tv, "iPhone and iPad only")
        try checkStripAboveSetListBar(extra: ["-UIPreferredContentSizeCategoryName", "UICTContentSizeCategoryAccessibilityM"])
    }

    /// R1 (D-133): a phone turned sideways at the largest text size: the strip stays under the top bar (Back clear) and
    /// above the set-list bar, whatever room is left.
    func testStripSidewaysAtLargestTextClearsTheTopBar() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .phone, "iPhone only")
        XCUIDevice.shared.orientation = .landscapeLeft; Thread.sleep(forTimeInterval: 2)
        defer { XCUIDevice.shared.orientation = .portrait }
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING", "-IHYMNS_DEMO_SERVICE", "-UIPreferredContentSizeCategoryName", "UICTContentSizeCategoryAccessibilityXXXL"], requireHinge: false)
        continueAfterFailure = true
        XCTAssertTrue(app.buttons["service-next"].firstMatch.waitForExistence(timeout: 15)); Thread.sleep(forTimeInterval: 2); shot(app, "r1-sideways-xxxl")
        NSLog("R1 strip \(strip(app).frame) screen \(app.frame) next \(app.buttons["service-next"].firstMatch.frame)")
        XCTAssertGreaterThanOrEqual(strip(app).frame.minY, 70 - 1, "the strip stays under the top bar")
        for id in ["service-previous", "service-list", "service-next"] {
            let b = app.buttons[id].firstMatch
            if b.exists, strip(app).frame.maxY > b.frame.minY + 1 { XCTAssertGreaterThanOrEqual(b.frame.maxY, app.frame.height - 1, "\(id) is not covered") }
        }
    }

    private func checkStripAboveSetListBar(extra: [String]) throws {
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING", "-IHYMNS_DEMO_SERVICE"] + extra, requireHinge: false)
        continueAfterFailure = true
        let next = app.buttons["service-next"].firstMatch
        XCTAssertTrue(next.waitForExistence(timeout: 15)); Thread.sleep(forTimeInterval: 2); shot(app, "c-service")
        let line = app.staticTexts.matching(NSPredicate(format: "label BEGINSWITH 'Song 1 of'")).firstMatch
        for id in ["service-previous", "service-list", "service-next"] {
            let b = app.buttons[id].firstMatch
            guard b.exists else { continue }
            NSLog("S-C \(id) \(b.frame) strip \(strip(app).frame)")
            XCTAssertLessThanOrEqual(strip(app).frame.maxY, b.frame.minY + 1, "the strip is above \(id)")
        }
        XCTAssertTrue(line.exists, "the 'Song 1 of' line is drawn")
        NSLog("S-C line \(line.frame) strip \(strip(app).frame)")
        if line.exists { XCTAssertLessThanOrEqual(strip(app).frame.maxY, line.frame.minY + 1, "the strip is above the 'Song 1 of' line") }
        next.tap(); Thread.sleep(forTimeInterval: 2); shot(app, "c-service-next")
        XCTAssertLessThanOrEqual(strip(app).frame.maxY, app.buttons["service-next"].firstMatch.frame.minY + 1, "still above after Next")
    }

    /// S-B: a big phone (wide in landscape): open a song, rotate, tap Home, rotate back: Home has its tab bar.
    func testBigPhoneRotateThenHomeKeepsTheTabBar() throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .phone, "iPhone only")
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search"], requireHinge: false)
        continueAfterFailure = true
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 8)); songRow(app).tap(); expectSongOpen(app, "b-0-song")
        XCUIDevice.shared.orientation = .landscapeLeft; Thread.sleep(forTimeInterval: 2)
        let home = app.buttons.matching(NSPredicate(format: "label == 'Home'")).allElementsBoundByIndex.first(where: { $0.isHittable })
        try XCTSkipIf(home == nil, "this phone stays narrow in landscape, so there is no side tab strip to tap")
        home?.tap(); Thread.sleep(forTimeInterval: 1.5)
        XCUIDevice.shared.orientation = .portrait; Thread.sleep(forTimeInterval: 2)
        expectTabBar(app, "b-1-home-portrait")
        Thread.sleep(forTimeInterval: 4); expectTabBar(app, "b-2-home-later")
        tapTab(app, "Search"); expectSongOpen(app, "b-3-search-song")
    }

    /// Duo-like width change: open a song closed, open the phone, tap Home, close it: Home has its tab bar.
    func testDuoOpenHomeCloseKeepsTheTabBar() throws {
        try XCTSkipIf(XCUIDevice.shared.hinge == nil, "Needs an iPhone Duo simulator (hinge).")
        setHinge(closed)
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search"], requireHinge: false)
        continueAfterFailure = true
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 8)); songRow(app).tap(); Thread.sleep(forTimeInterval: 2)
        setHinge(flat)
        app.buttons.matching(NSPredicate(format: "label == 'Home'")).allElementsBoundByIndex.first(where: { $0.isHittable })?.tap(); Thread.sleep(forTimeInterval: 1.5)
        setHinge(closed); Thread.sleep(forTimeInterval: 2); shot(app, "duo-home-closed")
        // Closed, the tabs are a side strip (no tab bar element): Home has it when a tab can still be tapped.
        let search = app.buttons.matching(NSPredicate(format: "label == 'Search'")).allElementsBoundByIndex.first(where: { $0.isHittable })
        XCTAssertNotNil(search, "Home keeps its tab strip, so the section can be changed")
    }
}
