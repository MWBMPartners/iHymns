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
final class DuoPoseTests: DuoUITestCase {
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
        XCTAssertTrue(app.staticTexts["Home"].exists || app.navigationBars.firstMatch.exists, "list side is there")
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
        // Back on the OPEN phone pops the song and shows the songbook's songs again; the pick is kept (plan section 4).
        let back = exactBack(app)
        XCTAssertTrue(back.waitForExistence(timeout: 3), "a Back button on the song side")
        back.tap()
        XCTAssertTrue(song3.waitForExistence(timeout: 5), "the songbook's songs are showing again")
        XCTAssertFalse(lyric(app).exists, "the song is gone after Back")
        XCTAssertTrue(place(app).contains("songbooks=songbook:HYM+0"), "the songbook pick is kept on an open phone: " + place(app))
    }

    func testBackWhileClosedOnASongbookForgetsIt() throws {
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "songbooks"])
        let tile = app.buttons.matching(NSPredicate(format: "label CONTAINS 'Classic Hymns' OR label CONTAINS 'HYM'")).firstMatch
        XCTAssertTrue(tile.waitForExistence(timeout: 10), "a songbook tile")
        tile.tap()
        XCTAssertTrue(place(app).contains("songbooks=songbook:HYM"), place(app))
        let back = exactBack(app)
        XCTAssertTrue(back.waitForExistence(timeout: 5), "Back is offered on the closed phone")
        back.tap()
        XCTAssertTrue(tile.waitForExistence(timeout: 5), "the songbook tiles are showing again")
        XCTAssertTrue(place(app).contains("songbooks=-+0"), "Back on a closed phone forgets the pick: " + place(app))
    }

    func testBackWhileClosedOnAHomeCardForgetsIt() throws {
        let app = try launch()
        let sotd = app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Song of the Day'")).firstMatch
        XCTAssertTrue(sotd.waitForExistence(timeout: 10))
        sotd.tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let back = exactBack(app)
        XCTAssertTrue(back.waitForExistence(timeout: 5), "Back is offered on the closed phone")
        back.tap()
        XCTAssertTrue(sotd.waitForExistence(timeout: 5), "Home is showing again")
        XCTAssertTrue(place(app).contains("home=-+0"), place(app))
    }

    func testBackOnAnOpenPhoneAfterAHomeCardKeepsThePick() throws {
        let app = try launch()
        setHinge(flat)
        let sotd = app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Song of the Day'")).firstMatch
        XCTAssertTrue(sotd.waitForExistence(timeout: 10))
        sotd.tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let before = place(app)
        // A screen pushed on top of the pick (the related-songs shelf, when present) pops back to the pick.
        let back = exactBack(app)
        if back.waitForExistence(timeout: 2) {
            back.tap()
            Thread.sleep(forTimeInterval: 1)
            XCTAssertTrue(place(app).contains("home=song:"), "the pick survived a Back on the open phone: " + place(app))
        } else {
            XCTAssertTrue(before.contains("home=song:"), "no Back at the root of the pick; the pick is kept: " + before)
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
        let back = exactBack(app)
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
        let again = relaunchRestoringPlace()
        XCTAssertTrue(lyric(again).waitForExistence(timeout: 15), "the same song is shown after a relaunch")
        XCTAssertTrue(place(again).contains("search=song:HYM-0003"), place(again))
    }

    func testScreenPushedOnTopOfThePickIsRestoredAfterRelaunch() throws {
        // A songbook is picked (the pick), and a song is pushed on top of it (the saved path). Both must come back.
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "songbooks", "-IHYMNS_PLACE_TO_DEFAULTS"], requireHinge: false)
        let tile = app.buttons.matching(NSPredicate(format: "label CONTAINS 'Classic Hymns' OR label CONTAINS 'HYM'")).firstMatch
        XCTAssertTrue(tile.waitForExistence(timeout: 10))
        tile.tap()
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 10))
        songRow(app).tap()
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        XCTAssertTrue(place(app).contains("songbooks=songbook:HYM+1"), place(app))
        Thread.sleep(forTimeInterval: 1.5)
        XCUIDevice.shared.press(.home)
        Thread.sleep(forTimeInterval: 2)
        app.terminate()
        let again = relaunchRestoringPlace()
        XCTAssertTrue(lyric(again).waitForExistence(timeout: 15), "the pushed song is shown after a relaunch")
        XCTAssertTrue(place(again).contains("songbooks=songbook:HYM+1"), "pick and pushed screen both restored: " + place(again))
        // Back pops to the songbook's songs (the pick survived underneath).
        let back = exactBack(again)
        if back.waitForExistence(timeout: 3) {
            back.tap()
            XCTAssertTrue(place(again).contains("songbooks=songbook:HYM+0") || place(again).contains("songbooks=-+0"), place(again))
        }
    }

    // MARK: the reading spread (review findings)

    func testSpreadEndsWhenTheSongLeaves() throws {
        let app = try launch(song5Link() + ["-IHYMNS_DEMO_COMPANION"])
        setHinge(flat)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        let spread = app.buttons["Spread"].firstMatch
        if !spread.exists, overflow(app).exists { overflow(app).tap() }
        XCTAssertTrue(spread.waitForExistence(timeout: 5))
        spread.tap()
        Thread.sleep(forTimeInterval: 2)
        // Close the phone, Back out of the song, open it again: the list must be there, not a blank page.
        setHinge(closed)
        let back = exactBack(app)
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
        if !spread.exists, overflow(app).exists { overflow(app).tap() }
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
        if !spread.exists, overflow(app).exists { overflow(app).tap() }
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
        (app.buttons["Single Page"].firstMatch.exists ? app.buttons["Single Page"].firstMatch : overflow(app)).tap()
    }

    // MARK: the spread is not offered when no companion exists

    func testNoSpreadWithoutCompanion() throws {
        let app = try launch(song5Link())
        setHinge(flat)
        XCTAssertTrue(lyric(app).waitForExistence(timeout: 10))
        XCTAssertFalse(app.buttons["Spread"].exists, "no empty second page is offered")
    }

    // MARK: song buttons and the strip on a wide screen with a tab bar at the bottom (#2403, D-134)

    private func nowPlaying(_ app: XCUIApplication) -> XCUIElement {
        app.buttons.matching(NSPredicate(format: "label BEGINSWITH 'Now playing'")).firstMatch
    }

    /// R2: an open iPhone Duo held tall (669 by 951; the simulator calls this landscape) has the tab bar at the bottom,
    /// so the song's buttons sit in the top bar and work.
    func testOpenDuoTallSongButtonsAreInTheTopBar() throws {
        try XCTSkipIf(XCUIDevice.shared.hinge == nil, "Needs an iPhone Duo simulator (hinge).")
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING"])
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 8)); songRow(app).tap(); Thread.sleep(forTimeInterval: 2)
        setHinge(flat); XCUIDevice.shared.orientation = .landscapeLeft; Thread.sleep(forTimeInterval: 3); shot(app, "r2-open-tall")
        defer { XCUIDevice.shared.orientation = .portrait }
        continueAfterFailure = true
        let aa = app.buttons["song.readingOptions"].firstMatch
        XCTAssertTrue(aa.waitForExistence(timeout: 10), "Aa is drawn")
        let tabBar = app.tabBars.firstMatch
        XCTAssertTrue(tabBar.exists, "a tab bar is drawn at the bottom")
        NSLog("R2 Aa \(aa.frame) tabbar \(tabBar.frame) window \(app.windows.firstMatch.frame)")
        XCTAssertLessThan(aa.frame.maxY, tabBar.frame.minY, "Aa is above the tab bar, not under it")
        XCTAssertLessThan(aa.frame.minY, 120, "Aa is in the top bar")
        aa.tap(); Thread.sleep(forTimeInterval: 1.5); shot(app, "r2-aa-opened")
        XCTAssertFalse(app.buttons.matching(NSPredicate(format: "label == 'My Library' AND isSelected == true")).firstMatch.exists, "Aa did not open My Library")
        XCTAssertTrue(app.buttons["Done"].firstMatch.exists || app.sliders.firstMatch.exists || app.steppers.firstMatch.exists || app.switches.firstMatch.exists, "the reading options panel opened")
    }

    /// R3: with the list beside an open song, the list's last row can be scrolled clear of the strip.
    func testListBesideSongScrollsClearOfTheStrip() throws {
        try XCTSkipIf(XCUIDevice.shared.hinge == nil && UIDevice.current.userInterfaceIdiom != .pad, "Needs a Duo (hinge) or an iPad.")
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING"], requireHinge: false)
        if XCUIDevice.shared.hinge != nil { setHinge(flat); XCUIDevice.shared.orientation = .portrait }
        continueAfterFailure = true
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 8)); songRow(app).tap(); Thread.sleep(forTimeInterval: 2)
        let list = app.collectionViews.firstMatch.exists ? app.collectionViews.firstMatch : app.tables.firstMatch
        XCTAssertTrue(list.exists, "the list is beside the song")
        for _ in 0..<12 { list.swipeUp(velocity: .fast) }
        Thread.sleep(forTimeInterval: 1); shot(app, "r3-list-end")
        let last = list.cells.allElementsBoundByIndex.last
        let strip = nowPlaying(app)
        XCTAssertTrue(strip.exists && last != nil, "strip and a last row exist")
        guard let last else { return }
        NSLog("R3 last row \(last.frame) strip \(strip.frame)")
        XCTAssertLessThanOrEqual(last.frame.maxY, strip.frame.minY + 1, "the last row is clear of the strip")
    }

    /// S1: on an ordinary page (no song open) the last row scrolls clear of the strip, on every device.
    func testOrdinaryPageLastRowScrollsClearOfTheStrip() throws {
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING"], requireHinge: false)
        continueAfterFailure = true
        let list = app.collectionViews.firstMatch.exists ? app.collectionViews.firstMatch : app.tables.firstMatch
        XCTAssertTrue(list.waitForExistence(timeout: 10))
        for _ in 0..<12 { list.swipeUp(velocity: .fast) }
        Thread.sleep(forTimeInterval: 1); shot(app, "s1-last-row")
        let last = list.cells.allElementsBoundByIndex.last, strip = nowPlaying(app)
        XCTAssertTrue(strip.exists && last != nil, "strip and a last row exist")
        if let last { XCTAssertLessThanOrEqual(last.frame.maxY, strip.frame.minY + 1, "the last row is clear of the strip") }
    }

    /// S2: held tall, closed, then open wide with a song and the strip showing froze the app (a layout loop). The
    /// app must stay responsive, the buttons stay usable, and it must still work after folding back to tall.
    func testFoldTallClosedWideTallDoesNotFreeze() throws {
        try XCTSkipIf(XCUIDevice.shared.hinge == nil, "Needs an iPhone Duo simulator (hinge).")
        let app = try launch(["-IHYMNS_DEMO_SCREEN", "search", "-IHYMNS_DEMO_NOWPLAYING"])
        XCTAssertTrue(songRow(app).waitForExistence(timeout: 8)); songRow(app).tap(); Thread.sleep(forTimeInterval: 2)
        defer { XCUIDevice.shared.orientation = .portrait }
        continueAfterFailure = true
        setHinge(flat); XCUIDevice.shared.orientation = .landscapeLeft; Thread.sleep(forTimeInterval: 3)   // tall
        setHinge(closed); XCUIDevice.shared.orientation = .portrait; Thread.sleep(forTimeInterval: 3)      // closed
        setHinge(flat); XCUIDevice.shared.orientation = .portrait; Thread.sleep(forTimeInterval: 3)        // wide
        shot(app, "s2-wide")
        XCTAssertTrue(app.buttons["song.readingOptions"].firstMatch.waitForExistence(timeout: 10), "still responding, buttons drawn (wide)")
        XCTAssertTrue(nowPlaying(app).exists, "the strip is still there")
        setHinge(flat); XCUIDevice.shared.orientation = .landscapeLeft; Thread.sleep(forTimeInterval: 3)   // tall again
        let aa = app.buttons["song.readingOptions"].firstMatch
        XCTAssertTrue(aa.waitForExistence(timeout: 10), "still responding (tall again)")
        XCTAssertLessThan(aa.frame.maxY, app.tabBars.firstMatch.frame.minY, "Aa is above the tab bar")
    }

}
