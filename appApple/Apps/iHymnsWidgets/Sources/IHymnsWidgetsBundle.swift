// IHymnsWidgetsBundle.swift
// iHymnsWidgets (WidgetKit extension shell)
//
// ELI5: The widget extension. Today it holds only the "Now Singing" Live Activity (lock screen and Dynamic
// Island). The old "Phase-0 skeleton" Home Screen widget was removed on purpose (issue #2278, audit finding 9):
// a placeholder card in the widget gallery gets an app rejected. Real Home Screen widgets (Song of the Day,
// favourites) are added here when they exist.
//
// DETAILED: Unlike the three `App`-based shells (iHymns/iHymnsTV/
// iHymnsWatch), a widget extension's entry point is a `WidgetBundle`, not
// an `App` — WidgetKit renders widget views on a fixed timeline outside the
// normal app lifecycle (see Apple's WidgetKit overview:
// https://developer.apple.com/documentation/widgetkit). Bundle id
// `app.ihymns.widgets` (the second Apple-forced derivative id, strategy
// §1.7), embedded into `iHymns` via its "Embed Foundation Extensions" build
// phase, filtered to iOS in `appApple/iHymns.xcodeproj` — this Phase-0
// skeleton widget target is built for iOS only (`SDKROOT = iphoneos`), so
// it's only meaningful embedded in
// the iOS variant of the multiplatform host app for now; Phase 1.5 widens
// this alongside the real widget set strategy §2.3 describes for macOS/
// visionOS too.
//
// #1412 NOTE — `IHFonts.registerBundledFonts()` (`IHDesign`) is
// deliberately NOT called from this shell yet: this Phase-0 placeholder
// renders only the literal string "iHymns" in the system `.headline` font,
// no lyric/song text (`PhaseZeroWidgetView` below), so there is nothing
// here for the bundled OpenDyslexic font to apply to. Wire it in
// alongside the real Song-of-the-Day/favourites/resume widgets (Phase
// 1.5, strategy §2.3) if/when they render lyric snippets — this extension
// is its own separate process, so it needs its own registration call at
// that point, exactly like the three `App` shells' `init()`.
//
// #1429 added the real Live Activity widget, `IHLiveActivity.NowSingingLiveActivityWidget`
// (`#if os(iOS) && canImport(ActivityKit)`-guarded inside that target itself).
import IHLiveActivity
import SwiftUI
import WidgetKit

@main
struct IHymnsWidgetsBundle: WidgetBundle {
    var body: some Widget {
        NowSingingLiveActivityWidget()
    }
}
