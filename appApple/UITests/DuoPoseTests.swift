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
        XCTAssertEqual(depths(app).hasPrefix("depth 1,"), true, "the saved path still holds the song")
        shot(app, "duo-4-closed-again")
    }

    // MARK: a tap after a link replaces the song (no stale pushed screen)

    func testTappingAfterALinkShowsTheTappedSong() throws {
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "song", "-IHYMNS_DEMO_SONG", "HYM-0005"])
        XCTAssertTrue(app.staticTexts["Abide with Me"].firstMatch.waitForExistence(timeout: 10))
        setHinge(flat)
        let sotd = app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Song of the Day'")).firstMatch
        XCTAssertTrue(sotd.waitForExistence(timeout: 5), "the Song of the Day card is there")
        sotd.tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10), "the tapped song (Nearer, My God) is shown")
        XCTAssertTrue(depths(app).hasPrefix("depth 0,"), "the pushed link song was cleared by the tap")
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

    // MARK: iPad: one sidebar button

    func testIPadHasOneSidebarButton() throws {
        try XCTSkipIf(UIDevice.current.userInterfaceIdiom != .pad, "iPad only")
        let app = try launch(requireHinge: false)
        let buttons = app.buttons.matching(NSPredicate(format: "label CONTAINS[c] 'sidebar'"))
        XCTAssertEqual(buttons.count, 1, "exactly one sidebar button")
        shot(app, "ipad-home")
    }
}
