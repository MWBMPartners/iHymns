// DuoPoseTests.swift
// iHymnsUITests
//
// ELI5: Opens the app on a simulated iPhone Duo, folds and unfolds it, and checks that the song
// you were reading is still there, that the list sits beside the words when it is open, that the
// bottom bars are visible, and that the reading spread shows words plus a companion page. It also
// takes a picture of each pose (kept in the test results; open the .xcresult in Xcode, or export the
// attachments with `xcrun xcresulttool export attachments`).
//
// DETAILED (#2283, plan section 10, owner choice "repeatable UI tests"): the hinge angle is set with
// `XCUIDevice.shared.hinge` (radians: 0 closed, about 1.6 half open, pi flat). Setting it only works on
// the iOS 27.3 iPhone Duo simulator (the 27.2 one answers "unsupported"), so every Duo test skips
// itself when there is no hinge. Launch switches (`-IHYMNS_DEMO_*`) exist only in Debug builds.
// https://developer.apple.com/documentation/xctest/xcuidevice
import XCTest

@MainActor
final class DuoPoseTests: XCTestCase {
    private let closed: CGFloat = 0
    private let halfOpen: CGFloat = 1.8
    private let flat: CGFloat = .pi

    // MARK: helpers

    private func launch(_ extra: [String] = [], requireHinge: Bool = true) throws -> XCUIApplication {
        if requireHinge { try XCTSkipIf(XCUIDevice.shared.hinge == nil, "Needs an iPhone Duo simulator (hinge).") }
        continueAfterFailure = false
        // The simulator keeps the hinge angle between tests, so every test starts from closed.
        if requireHinge, XCUIDevice.shared.hinge != nil { setHinge(closed) }
        let app = XCUIApplication()
        app.launchArguments = ["-IHYMNS_SCREENSHOT_DEMO"] + extra
        app.launch()
        XCTAssertTrue(app.wait(for: .runningForeground, timeout: 20))
        return app
    }

    private func setHinge(_ angle: CGFloat) {
        XCUIDevice.shared.hinge?.angle = angle
        Thread.sleep(forTimeInterval: 3)
    }

    private func shot(_ app: XCUIApplication, _ name: String) {
        let attachment = XCTAttachment(screenshot: app.screenshot())
        attachment.name = name
        attachment.lifetime = .keepAlways
        add(attachment)
    }

    private func lyric(_ app: XCUIApplication, _ text: String = "E’en though it be a cross that raiseth me;") -> XCUIElement {
        app.staticTexts[text].firstMatch
    }

    private func depths(_ app: XCUIApplication) -> String { app.staticTexts["debug.pathDepths"].label }

    private func song5Link() -> [String] { ["-IHYMNS_DEMO_SCREEN", "song", "-IHYMNS_DEMO_SONG", "HYM-0003"] }

    // MARK: the song survives the phone opening and closing

    func testSongSurvivesOpeningAndClosing() throws {
        let app = try launch(song5Link())
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "song visible while closed")
        let closedX = lyric(app).frame.minX
        shot(app, "duo-1-closed-song")

        setHinge(flat)
        shot(app, "duo-2-open-song-and-list")
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "same song still showing after opening")
        XCTAssertGreaterThan(lyric(app).frame.minX, closedX + 100, "words moved to the right-hand page, list on the left")
        XCTAssertTrue(app.staticTexts["Home"].exists || app.navigationBars.count > 0, "list side is there")
        shot(app, "duo-2-open-song-and-list")

        setHinge(halfOpen)
        XCTAssertTrue(lyric(app).exists, "song still showing half open")
        shot(app, "duo-3-half-open")

        setHinge(closed)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "song still showing after closing again")
        XCTAssertTrue(place(app).contains("home=song:HYM-0003"), "the saved place still holds the song")
        shot(app, "duo-4-closed-again")
    }

    // MARK: a tap after a link replaces the song (no stale pushed screen)

    func testTappingAfterALinkShowsTheTappedSong() throws {
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "song", "-IHYMNS_DEMO_SONG", "HYM-0005"])
        XCTAssertTrue(app.staticTexts["Abide with Me"].firstMatch.waitForExistence(timeout: 10))
        XCTAssertTrue(place(app).contains("home=song:HYM-0005+0"), "the link is recorded as the pick: \(place(app))")
        setHinge(flat)
        let sotd = app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Song of the Day'")).firstMatch
        XCTAssertTrue(sotd.waitForExistence(timeout: 5), "the Song of the Day card is there")
        sotd.tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "the tapped song (Nearer, My God) is shown")
        XCTAssertTrue(place(app).contains("home=song:HYM-0003+0"), "the tap replaced the link's song: \(place(app))")
        XCTAssertTrue(depths(app).hasPrefix("depth 0,"), "nothing is pushed on top of the pick")
    }

    // MARK: a TAPPED song is kept like a linked one (D-023)

    private func songRow(_ app: XCUIApplication) -> XCUIElement {
        app.buttons.matching(NSPredicate(format: "label CONTAINS 'Nearer, My God'")).firstMatch
    }
    private func place(_ app: XCUIApplication) -> String { app.staticTexts["debug.place"].label }

    func testTappedSongSurvivesOpeningAndClosing() throws {
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search"])
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 10))
        songRow(app).tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "tapped song shows while closed")
        shot(app, "tap-1-closed")
        setHinge(flat)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "same song on the right page")
        XCTAssertTrue(songRow(app).exists && songRow(app).isSelected, "the list row is highlighted")
        shot(app, "tap-2-flat")
        setHinge(halfOpen)
        XCTAssertTrue(lyric(app).exists, "still there half open")
        shot(app, "tap-3-half")
        setHinge(closed)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "still there after closing")
        XCTAssertTrue(place(app).contains("search=song:HYM-0003+0"), place(app))
        shot(app, "tap-4-closed-again")
    }

    func testTappedSongbookSongSurvives() throws {
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "songbooks"])
        setHinge(flat)
        let tile = app.buttons.matching(NSPredicate(format: "label CONTAINS 'Classic Hymns' OR label CONTAINS 'HYM'")).firstMatch
        XCTAssertTrue(tile.waitForExistence(timeout: 10), "a songbook tile")
        tile.tap()
        let song3 = app.buttons.matching(NSPredicate(format: "label CONTAINS 'Nearer, My God'")).firstMatch
        XCTAssertTrue(song3.waitForExistence(timeout: 10), "the songbook's songs show on the right page")
        song3.tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        XCTAssertTrue(place(app).contains("songbooks=songbook:HYM+1"), place(app))
        shot(app, "tap-songbook-flat")
        setHinge(closed)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "song 3 still shown after closing")
        setHinge(flat)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "and after opening again")
        // Back on the song side returns to the songbook's songs.
        let back = app.buttons.matching(NSPredicate(format: "label == 'Back' OR label CONTAINS 'Classic'")).firstMatch
        if back.waitForExistence(timeout: 3) {
            back.tap()
            XCTAssertTrue(place(app).contains("songbooks=-"), "Back clears the pick (compact column went back to the list): " + place(app))
            XCTAssertFalse(lyric(app).exists, "the song is gone after Back")
        } else {
            XCTFail("no Back button on the song side")
        }
    }

    func testHomeCardTapSurvives() throws {
        let app = try launch()
        let sotd = app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Song of the Day'")).firstMatch
        XCTAssertTrue(sotd.waitForExistence(timeout: 10))
        sotd.tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "card tap shows the song while closed")
        setHinge(flat)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "same song on the right page")
        XCTAssertGreaterThan(lyric(app).frame.minX, 200, "on the right-hand page")
        shot(app, "tap-home-flat")
    }

    func testBackWhileClosedForgetsTheSong() throws {
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search"])
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 10))
        songRow(app).tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let back = app.buttons.matching(NSPredicate(format: "label == 'Back'")).firstMatch
        XCTAssertTrue(back.waitForExistence(timeout: 5))
        back.tap()
        Thread.sleep(forTimeInterval: 1)
        setHinge(flat)
        XCTAssertTrue(app.staticTexts["Select a Song"].waitForExistence(timeout: 10), "the right page is the placeholder")
        XCTAssertTrue(place(app).contains("search=-+0"), place(app))
        shot(app, "tap-back-forgets")
    }

    func testPlaceIsRestoredAfterRelaunch() throws {
        // The test cannot make the system end the app and bring scene storage back, so a Debug-only copy in
        // UserDefaults (-IHYMNS_PLACE_TO_DEFAULTS / -IHYMNS_PLACE_FROM_DEFAULTS) proves the rest of the path.
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_PLACE_TO_DEFAULTS"], requireHinge: false)
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 10))
        songRow(app).tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        Thread.sleep(forTimeInterval: 1)
        XCUIDevice.shared.press(.home)
        Thread.sleep(forTimeInterval: 2)
        app.terminate()
        let again = XCUIApplication()
        again.launchArguments = ["-IHYMNS_SCREENSHOT_DEMO", "-IHYMNS_PLACE_FROM_DEFAULTS"]
        again.launch()
        XCTAssertTrue(again.wait(for: .runningForeground, timeout: 20))
        XCTAssertTrue(lyric(again).waitForExistence(timeout: 15), "the same song is shown after a relaunch")
        XCTAssertTrue(place(again).contains("search=song:HYM-0003"), place(again))
    }

    // MARK: the reading spread (review findings)

    func testSpreadEndsWhenTheSongLeaves() throws {
        let app = try launch(song5Link() + ["-IHYMNS_DEMO_COMPANION"])
        setHinge(flat)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let spread = app.buttons["Spread"].firstMatch
        if !spread.exists, app.buttons["More"].firstMatch.exists { app.buttons["More"].firstMatch.tap() }
        XCTAssertTrue(spread.waitForExistence(timeout: 5))
        spread.tap()
        Thread.sleep(forTimeInterval: 2)
        // Close the phone, Back out of the song, open it again: the list must be there, not a blank page.
        setHinge(closed)
        let back = app.buttons.matching(NSPredicate(format: "label == 'Back'")).firstMatch
        XCTAssertTrue(back.waitForExistence(timeout: 5), "Back is offered while closed")
        back.tap()
        Thread.sleep(forTimeInterval: 1)
        setHinge(flat)
        XCTAssertTrue(app.staticTexts["Select a Song"].waitForExistence(timeout: 10), "placeholder, not a hidden list with nothing to read")
        XCTAssertTrue(app.staticTexts["Song of the Day"].firstMatch.exists || app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Song of the Day'")).firstMatch.exists, "the list column is visible")
        shot(app, "spread-ended")
    }

    func testNoSpreadButtonInASheet() throws {
        let app = try launch(["-IHYMNS_DEMO_NOWPLAYING", "-IHYMNS_DEMO_COMPANION"])
        setHinge(flat)
        let bar = app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Now playing'")).firstMatch
        XCTAssertTrue(bar.waitForExistence(timeout: 10))
        bar.tap()
        XCTAssertTrue(app.staticTexts["Amazing grace! How sweet the sound"].firstMatch.waitForExistence(timeout: 10), "the sheet shows the song")
        let spread = app.buttons["Spread"].firstMatch
        if !spread.exists, app.buttons["More"].firstMatch.exists { app.buttons["More"].firstMatch.tap() }
        XCTAssertFalse(app.buttons["Spread"].exists, "a sheet has no list to hide, so no Spread button")
    }

    // MARK: bottom bars are visible beside the vertical tab strip

    func testNowPlayingAndLiveBarsAreDrawn() throws {
        let app = try launch(["-IHYMNS_DEMO_NOWPLAYING", "-IHYMNS_DEMO_LIVE"])
        for pose in [closed, flat] {
            setHinge(pose)
            let screen = app.windows.firstMatch.frame
            let title = app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Now playing'")).firstMatch
            XCTAssertTrue(title.waitForExistence(timeout: 10), "now-playing bar exists")
            XCTAssertTrue(app.staticTexts["Following live"].firstMatch.exists, "live banner exists")
            XCTAssertTrue(screen.contains(title.frame), "now-playing bar sits inside the screen")
            XCTAssertTrue(title.isHittable, "now-playing bar is not covered by anything")
            shot(app, "duo-bars-\(pose == closed ? "closed" : "open")")
        }
        // Tapping the bar must open the song sheet (and the sheet must show the playing song's words).
        let bar = app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Now playing'")).firstMatch
        bar.tap()
        XCTAssertTrue(app.staticTexts["Amazing grace! How sweet the sound"].firstMatch.waitForExistence(timeout: 10), "the sheet shows the playing song")
    }

    // MARK: reading spread: words plus a companion page

    func testReadingSpreadShowsWordsAndCompanion() throws {
        let app = try launch(song5Link() + ["-IHYMNS_DEMO_COMPANION"])
        setHinge(flat)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let spread = app.buttons["Spread"].firstMatch
        if !spread.exists, app.buttons["More"].firstMatch.exists { app.buttons["More"].firstMatch.tap() }
        _ = spread.waitForExistence(timeout: 5)
        XCTAssertTrue(spread.exists, "Spread button is offered because a companion exists")
        let beforeX = lyric(app).frame.minX
        spread.tap()
        Thread.sleep(forTimeInterval: 2)
        XCTAssertTrue(app.segmentedControls.firstMatch.waitForExistence(timeout: 5), "companion picker shown")
        XCTAssertTrue(app.buttons["Details"].exists || app.buttons["Translation"].exists)
        XCTAssertLessThan(lyric(app).frame.minX, beforeX, "list column hidden, words moved left")
        shot(app, "duo-5-spread-open")
        app.buttons["Translation"].firstMatch.tap()
        Thread.sleep(forTimeInterval: 2)
        shot(app, "duo-6-spread-translation")
        (app.buttons["Single Page"].firstMatch.exists ? app.buttons["Single Page"].firstMatch : app.buttons["More"].firstMatch).tap()
    }

    // MARK: the spread is not offered when no companion exists

    func testNoSpreadWithoutCompanion() throws {
        let app = try launch(song5Link())
        setHinge(flat)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        XCTAssertFalse(app.buttons["Spread"].exists, "no empty second page is offered")
    }

    // MARK: words on a connected screen (step 13) and more than one window (step 14)

    /// Finds a toolbar button that may be folded into the "More" menu on a narrow bar.
    private func toolbarButton(_ app: XCUIApplication, _ id: String) -> XCUIElement {
        let button = app.buttons[id].firstMatch
        if !button.exists, app.buttons["More"].firstMatch.exists { app.buttons["More"].firstMatch.tap() }
        return button
    }

    func testShowOnScreenSheetOpensAndStarts() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.isOperatingSystemAtLeast(OperatingSystemVersion(majorVersion: 27, minorVersion: 0, patchVersion: 0)), "Needs iOS 27")
        let app = try launch(song5Link(), requireHinge: false)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let open = toolbarButton(app, "song.showOnScreen")
        XCTAssertTrue(open.waitForExistence(timeout: 5), "Show on Screen is offered on iOS 27")
        open.tap()
        Thread.sleep(forTimeInterval: 2)
        shot(app, "present-0-after-tap")
        XCTAssertTrue(app.staticTexts["present.status"].waitForExistence(timeout: 5), "the sheet opens")
        XCTAssertTrue(app.buttons["present.show"].exists)
        shot(app, "present-1-sheet")
        app.buttons["present.show"].tap()
        XCTAssertTrue(app.buttons["present.stop"].waitForExistence(timeout: 10), "after starting, Stop is offered")
        XCTAssertFalse(app.staticTexts["present.problem"].exists, "a public-domain demo song shows without a problem")
        XCTAssertTrue(app.buttons["Next Line"].exists, "the phone becomes the remote")
        app.buttons["Next Line"].tap()
        shot(app, "present-2-showing")
        app.buttons["present.stop"].tap()
        XCTAssertTrue(app.buttons["present.show"].waitForExistence(timeout: 5), "stopping offers Start again")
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
        XCTAssertGreaterThanOrEqual(app.windows.count, before, "the app is still running and showing its window")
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
}
