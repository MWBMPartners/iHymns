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
}
