// DuoUITestCase.swift
// iHymnsUITests
//
// ELI5: The shared helpers every iPhone Duo / iPad UI test uses: start the app, fold or unfold the
// simulated phone, take a picture, and find the song, the list row, Back and the "More" buttons.
//
// DETAILED (#2283): split out of `DuoPoseTests.swift` so no file passes the 400-line budget. The hinge angle
// is `XCUIDevice.shared.hinge` (radians: 0 closed, about 1.8 half open, pi flat), which only exists on the
// iOS 27.3 iPhone Duo simulator. https://developer.apple.com/documentation/xctest/xcuidevice
import XCTest

@MainActor
class DuoUITestCase: XCTestCase {
    let closed: CGFloat = 0
    let halfOpen: CGFloat = 1.8
    let flat: CGFloat = .pi

    // MARK: helpers

    func launch(_ extra: [String] = [], requireHinge: Bool = true) throws -> XCUIApplication {
        if requireHinge { try XCTSkipIf(XCUIDevice.shared.hinge == nil, "Needs an iPhone Duo simulator (hinge).") }
        continueAfterFailure = false
        // The simulator keeps the hinge angle between tests, so every test starts from closed.
        if requireHinge, XCUIDevice.shared.hinge != nil { setHinge(closed) }
        let app = XCUIApplication()
        app.launchArguments = ["-IHYMNS_SCREENSHOT_DEMO"] + extra
        app.launchEnvironment["IHYMNS_DENY_KEYCHAIN"] = "1"
        app.launch()
        XCTAssertTrue(app.wait(for: .runningForeground, timeout: 20))
        return app
    }

    /// A relaunched app is another process and needs its own refusal marker.
    func relaunchRestoringPlace(_ extra: [String] = []) -> XCUIApplication {
        let again = XCUIApplication()
        again.launchArguments = ["-IHYMNS_SCREENSHOT_DEMO", "-IHYMNS_PLACE_FROM_DEFAULTS"] + extra
        again.launchEnvironment["IHYMNS_DENY_KEYCHAIN"] = "1"
        again.launch()
        XCTAssertTrue(again.wait(for: .runningForeground, timeout: 20))
        return again
    }

    func setHinge(_ angle: CGFloat) {
        XCUIDevice.shared.hinge?.angle = angle
        Thread.sleep(forTimeInterval: 3)
    }

    func shot(_ app: XCUIApplication, _ name: String) {
        let attachment = XCTAttachment(screenshot: app.screenshot())
        attachment.name = name
        attachment.lifetime = .keepAlways
        add(attachment)
    }

    func lyric(_ app: XCUIApplication, _ text: String = "E’en though it be a cross that raiseth me;") -> XCUIElement {
        app.staticTexts[text].firstMatch
    }

    func depths(_ app: XCUIApplication) -> String { app.staticTexts["debug.pathDepths"].label }

    func song5Link() -> [String] { ["-IHYMNS_DEMO_SCREEN", "song", "-IHYMNS_DEMO_SONG", "HYM-0003"] }

    func songRow(_ app: XCUIApplication) -> XCUIElement {
        app.buttons.matching(NSPredicate(format: "label CONTAINS 'Nearer, My God'")).firstMatch
    }
    /// The system's overflow button for a narrow bar (NOT the song bar's own "More" menu, `song.more`).
    func overflow(_ app: XCUIApplication) -> XCUIElement {
        app.buttons.matching(NSPredicate(format: "label == 'More' AND identifier != 'song.more'")).firstMatch
    }
    /// The Back button, matched exactly (never by part of a songbook's name).
    func exactBack(_ app: XCUIApplication) -> XCUIElement {
        app.buttons.matching(NSPredicate(format: "label == 'Back'")).firstMatch
    }
    func place(_ app: XCUIApplication) -> String { app.staticTexts["debug.place"].label }

    /// Finds an action inside the song bar's "More" menu (opens the menu first when it is there).
    func toolbarButton(_ app: XCUIApplication, _ id: String) -> XCUIElement {
        let more = app.buttons["song.more"].firstMatch
        if more.waitForExistence(timeout: 3) {
            more.tap()
        } else if overflow(app).exists {
            // A narrow bar folds our "More" menu into the system overflow, where it shows as a "More" sub-menu row.
            overflow(app).tap()
            let row = app.menuItems["More"].firstMatch.waitForExistence(timeout: 3) ? app.menuItems["More"].firstMatch : app.buttons["More"].firstMatch
            if row.exists { row.tap() }
        }
        return app.buttons[id].firstMatch
    }
}
