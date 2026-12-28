# Native feel for the iHymns Apple apps

Set up for the set-list service work (#2305, plan phase A7, decisions D-037 and D-038). The owner asked
that the apps **feel like they belong on the device**: someone leading a service on an iPad on a music
stand, a phone in one hand, or a Watch on the wrist must not meet text that ignores their text size,
a button VoiceOver cannot name, a control too small to hit, or motion they asked the device to stop.
The web version of this page is `docs/standards/native-feel-web.md`.

`tests/test-native-feel-apple.js` checks what a machine can check by reading the Swift source (rules
A1 to A6). Everything else is checked by eye on real devices, using the list at the end. The polish
checklist (`.claude/polish-checklist.md`) points here. Related rules: `.llm-rules/standards/B09-swift-apple.md`
(Swift and Apple platforms), `B06-accessibility.md`, `.claude/CLAUDE.md` rules #56, #57 and #60, and
machine rule A22.

Each rule says **what**, **why**, **how to check** and **where in iHymns**. A gap the apps do not close
yet is *pending*: it is on the PENDING list in the guard, with an issue number, and the first audit
(`docs/analysis/native-feel-apple-audit-2026-12.md`, epic #2320) lists them.

Safety first (rule #60): none of this needs the Keychain. If you run Swift tests, use only
`bash appApple/Scripts/swift-test-isolated.sh`.

## Machine-checked rules

**A1 Text follows the person's text size (Dynamic Type).** Use text styles (`.body`, `.headline`,
`.caption` ...), never `.font(.system(size: 14))` or `.font(.custom(...))` with a fixed size. *Why:*
a fixed size ignores the Larger Text setting, which many congregation members rely on. For a size that
must stay a number (an icon), use `@ScaledMetric`. *Check:* guard. *Where:* `ServicePagerBar.swift` is the
model. Allowed with a reason: the projector and TV code (`ProjectionCanvasView`, `TVPairingOverlayView`), where the
size is chosen for a room, and a 1-point hidden shortcut host (`AdaptiveTabShell`).

**A2 Every icon-only button has a VoiceOver label.** A `Button` whose label is only an `Image(systemName:)`
needs `.accessibilityLabel("...")` (or `.help`). *Why:* otherwise VoiceOver says "button" or the symbol
name. Labels say what will happen and, in the service bar, the title: "Next song, Amazing Grace".
*Check:* guard (reads each Button with its label closure and chained modifiers). *Where:* `ServicePagerBar.swift`.

**A3 Buttons are at least 44 points tall.** No `Button` fixes `height:` or `minHeight:` under 44.
*Why:* Apple's guideline; a leader tapping without looking needs the room (WCAG 2.5.8 asks for 24 as
a floor). *Check:* guard. *Where:* `ServicePagerBar.swift` (`minHeight: 44`), `WatchServiceView.swift` (56).

**A4 Motion respects Reduce Motion.** A file that uses `withAnimation`, `.animation(` or `.transition(`
must read `@Environment(\.accessibilityReduceMotion)` and use a fade or no animation when it is on. The
in-app "Reduce motion" profile setting should reach the same helper. *Why:* people who get dizzy turn it on.
*Check:* guard. *Where:* `SongPagerView.swift` (fade instead of slide, no spring-back).

**A5 Colour comes from the theme.** No `Color(red:green:blue:)` outside `IHDesign/IHColorTokens.swift`; no
hard `.black` / `.white` text or fill, except white text on a badge that has its own fill, and a few stages that are
black on purpose (the projector, the TV scrim). Use `IHColorTokens`, `.primary`, `.secondary` and system materials.
*Why:* Dark Mode, Increased Contrast and Differentiate Without Colour only work on colours the system or the
theme can change. *Check:* guard finds the hard colours; contrast of badges is by eye (WCAG 4.5:1 for text).

**A6 The service screens keep their platform features.** The guard fails if these disappear: the stacked
layout at accessibility text sizes and the arrow-key shortcuts in `ServicePagerBar.swift`; the haptic on a
page turn in `SongPagerView.swift`; always-on dimming (`isLuminanceReduced`) in `WatchServiceView.swift`; the
focus engine (`.focusable()`) in `TVServiceFollowView.swift`. *Why:* each is easy to lose in a tidy-up and
nothing visible breaks on the developer's phone.

Nothing in a service or set-list file (names containing Service, Setlist, SongPager, NowSinging) may be on
the PENDING or ALLOW list: fix it.

## Rules checked by eye (on a real device)

**VoiceOver.** Order follows reading order; lyric sections (verse, chorus) are headings with a rotor to
jump between them; set-list rows read "Song 3 of 7, title, note"; decorative images are hidden. Mark headings with
`.accessibilityAddTraits(.isHeader)`; use `accessibilityRotor` and `accessibilitySortPriority` where order matters.
*Where:* `ServicePagerBar.swift`, `SetlistDetailView.swift`. Issue #2329.

**Dynamic Type including accessibility sizes.** Every main screen at the largest Accessibility size: no
clipped text, no horizontal scrolling, controls stack (the service bar does). Fixed-size cards must grow or wrap.
Issue #2328.

**Gestures (#2404).** Keep every standard system gesture working and never add one that fights it:
swipe from the left edge goes back on every pushed screen (never hide the system back button or add a
custom navigation bar without a replacement); drag a sheet down to close it; swipe actions on list rows
(remove, favourite) with a matching menu item for VoiceOver and the Mac; pull to refresh wherever a list
loads from the account; pinch to resize text (song screen); long-press menus (`.contextMenu`); tap the
status bar to scroll to top (leave the default scroll views alone); Mac keyboard (arrows, Escape, and Command-[ for Back from the Go menu, D-121; Escape is never bound
to Back) and trackpad swipe back; Siri Remote Menu button (`.onExitCommand`) goes back on tvOS; Digital Crown and
swipe-from-left on watchOS stay system-owned. Our own sideways swipe between songs
(`SongPagerView.swift`) is attached with `.simultaneousGesture` and ignores a drag that starts in the
28-point strip at the left edge (`systemBackEdgeWidth`), so swipe-back never also changes song. A modifier
that removes a system gesture (`navigationBarBackButtonHidden`, `interactiveDismissDisabled`,
`fullScreenCover`, `navigationBarHidden`, a high-priority drag) needs a `gesture-ok: <reason>` comment on or
just above the line. *Where:* `AccountDeleteView.swift` (dismiss locked only while the delete request is
sent). Guard `tests/test-apple-gestures.js`; UI test `testEdgeSwipeGoesBackFromASong`.

**Touch, pointer and keyboard (iPad, Mac).** Rows and bar buttons show a hover effect with a pointer; the
whole service can be driven with the keyboard (arrows, Space, Return, Escape), shortcuts are in the menu
bar and the shortcuts overlay (`KeyboardShortcutsOverlayView.swift`). Issue #2325.

**Safe areas.** Content respects the notch, Dynamic Island and home indicator; only backgrounds use
`.ignoresSafeArea()`. The guard does not check this; look in landscape on a phone.

**Dark Mode, Increased Contrast, Reduce Transparency.** Look at each screen in both themes with Increased
Contrast and Reduce Transparency on. `IHAppearanceTheme.swift` reads the contrast setting; the in-app
transparency setting is not read yet (#2321).

**Haptics.** One light tick for a real change (page turn, end of list, added to a set list), through
`.sensoryFeedback`, never on every tap. `SongPagerView.swift` is the model; wider use is #2327.

**Multitasking.** iPad Split View, Slide Over and Stage Manager at the smallest window; Mac window resize.
The app declares multiple scenes. Issue #2330.

**State restoration and Handoff.** The place in the app survives a relaunch (`SceneStorage` in
`AdaptiveTabShell.swift`); a service continues on another device with Handoff (`ServiceHandoff.swift`, needs
the `NSUserActivityTypes` entry, D-041). Siri and Shortcuts: `AppIntents/ServiceControlIntents.swift`.

**Widgets and Live Activity.** The Live Activity (`NowSingingLiveActivityWidget.swift`) is readable at a glance
and on the Lock Screen. A Home Screen widget and a Control Center control do not exist yet (#2326).

**watchOS.** Big targets, Digital Crown for Previous/Next, dimmed always-on view (guard A6). *Where:*
`WatchServiceView.swift`.

**tvOS.** Everything reachable by the focus engine with the Siri Remote; no tiny text (read from 3 m).
*Where:* `TVServiceFollowView.swift`.

**visionOS.** The package lists visionOS and the app target allows the Vision device family. Where the app is
opened there, windows use standard controls; ornaments are not used. Issue #2330.

**Localisation-ready strings.** User-facing text is a `LocalizedStringKey` (`Text("...")`) or
`String(localized:)`, never built by joining pieces; a String Catalog exists for each target. Not met yet
(#2324).

## Needs a real device (not covered by the guard)

VoiceOver reading, Dynamic Type at the largest size, Split View and Stage Manager, Mac keyboard use, the
edge swipe back from a song, from a set list and from a sheet-opened screen on a real phone and iPad (including
with Hide Buttons While Reading on), swipe actions with VoiceOver, the Siri Remote Menu button, the Watch swipe
and Crown, the Watch always-on dim, tvOS focus, Handoff between two devices, haptic feel, Increased Contrast. Record results
on issue #2330.
