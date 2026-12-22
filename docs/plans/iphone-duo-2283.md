# Plan: full, proper iPhone Duo support (#2283)

**Date:** 2026-12-22 · **Status:** built (see closing line) · **Decision this carries out:** D-021 (`docs/decisions/021-iphone-duo-is-a-real-apple-device.md`), which corrects the "Duo" part of D-014.
**Planned by:** Opus (Phase 2). **Built by:** Sonnet or Haiku, as each step in section 12 says. Reviews: Opus plus Codex (rule A6).
**Owner additions folded in (2026-12-22):** second-screen support and the outer (closed) screen as first-class cases, not only the open inner screen; Apple's new layout design and current design language; and "Language", covered here as both the design language (section 8) and the places where languages and translations affect layout (section 9).

---

## 0. The short version

iPhone Duo is a real Apple device: a phone with a small **outer screen** and a large **inner screen** that folds in the middle. Apple added new tools for it in iOS 27.1 (verified in the installed iOS 27.3 SDK and on developer.apple.com):

* **Arrangement views** (`ArrangementView` in SwiftUI, `UIArrangementViewController` in UIKit): a container for two related views that puts them side by side, one above the other, or on top of each other, depending on the shape of the screen and on the fold.
* **Reserved regions** (`ReservedRegion` / `UIViewReservedRegion`): where the fold ("division") and the cameras ("occlusion") are, so our own custom views can keep clear of them.
* **Hinge state** (`onHingeChange` / `UIHingeInteraction`): the hinge angle. Apple says it is for interactions and effects, **never for layout**.
* **Bars on the side**: toolbars, tab bars and the Back button move to a vertical strip on the side of the screen. New controls let us decide which items stay visible.
* **Scene accessories**: extra content on another screen. On iPhone these mean an **external display** (a projector or TV over a cable or AirPlay), or, on Duo only, the **outer screen while the phone is open, but only during camera capture**.

What iHymns most needs to do, in order of value:

1. **Never lose the reader's place when the phone is opened or closed.** Today the app swaps between two different screen layouts when the width class changes. Opening or closing a Duo changes that class, so the song you were reading is very likely thrown away (section 3.1).
2. **Use the open phone like a hymn book:** song list on the left page and words on the right. On a song, the words go on one page and a "companion" page (sheet music, translation, details) on the other, with nothing in the fold.
3. **Make the outer screen a proper, comfortable phone screen:** bars on the side, the most-used song controls kept visible, and no custom bottom bars eating the short screen.
4. **Second screens done the Apple way:** show the words on a connected projector or TV (works on every iPhone and iPad, not only Duo), keep the existing Apple TV remote, and (later) allow two iHymns windows side by side on the inner screen.
5. **Make the Duo screenshots work.** Verified today: the earlier Duo screenshot failed because the Duo has two built-in screens, so the screenshot command needs to be told which one (section 10).

Building needs **Xcode 27.1 or later**. GitHub's Apple check (`.github/workflows/apple.yml`) is pinned to Xcode 26, so that has to move first (owner decision OD-1).

---

## 1. Device facts, and where each one comes from

Sources: **[Apple doc]** = developer.apple.com pages fetched today; **[Apple talk]** = Apple tech-talk transcripts on developer.apple.com (111461 to 111466); **[SDK]** = headers and Swift interfaces in `/Applications/Xcode.app` (Xcode 27.3, iOS 27.3 SDK); **[Sim]** = the iPhone Duo simulator profile and one simulator boot today; **[Not verified]** = could not be checked.

| Fact | Value | Source |
|---|---|---|
| Outer screen | 1398 x 2034 pixels, scale 3, so **466 x 678 points**, 460 pixels per inch, P3 colour | [Sim] profile `capabilities.plist`; App Store spec page [Apple doc] |
| Inner screen | 2007 x 2853 pixels, scale 3, so **669 x 951 points**, 460 pixels per inch | [Sim]; [Apple doc] screenshot spec |
| Inner screen's natural direction | the panel's native rotation is 270 degrees, so it is naturally landscape (951 x 669 points). Held that way and half-folded "like a book", the fold runs top to bottom and makes two pages each roughly the size of the outer screen | [Sim] `nativeOrientation 270`; fold directions [Apple doc] `ReservedRegion` |
| Outer screen corners | profile lists corner radii 59 (right side) and 8 (left side), unit not stated | [Sim] |
| Identity | model `iPhone19,4`, idiom `phone` (not iPad), Dynamic Island yes, Touch ID (no Face ID), "large-format phone" | [Sim] |
| Stage Manager | no (`DeviceSupportsEnhancedMultitasking false`); two apps can share the inner screen in a new 50/50 split; a Picture in Picture video can be pinned to the top while the app below resizes | [Sim]; [Apple talk] 111464, 111466 |
| Size classes | outer portrait: compact width, regular height. Outer landscape: compact both ways. Inner: **regular both ways** | [Apple talk] 111461 |
| Orientation | the outer screen honours the app's supported orientations. **The inner screen does not**: the app is scaled instead. Do not use orientation or idiom for layout decisions; use size classes | [Apple talk] 111461; [Apple doc] "Preparing your app for iPhone Duo" |
| Poses | closed; fully open (flat); half-open like a book (fold runs top to bottom, content side by side); half-open like a laptop or tent (fold runs left to right, content above and below); standing on its edges | [Apple doc] HIG "Designing for iPhone Duo"; `ReservedRegion` |
| The fold | a **division** reserved region. It is active only when half-open. When fully open it is inactive, with zero width, and is returned only when asked for with `.includeInactive` | [Apple doc] `ReservedRegion`; [Apple talk] 111463 |
| Fold width in points | **[Not verified]**. It is only visible from a running app reading the region. The simulator profile does not list it | — |
| Cameras | outer front camera in the corner, always an **occlusion** region, and the Dynamic Island grows downwards from it. Inner front camera is hidden behind the screen and is an occlusion only while in use | [Apple doc] HIG; `ReservedRegion` |
| Bars | toolbars, tab bars, navigation buttons, the status bar and the Dynamic Island sit in a **vertical strip on the side**: on the outer screen always (on the right), and on the inner screen in landscape. Inner portrait keeps normal top and bottom bars. In a 50/50 split, each app puts its bars on its outer edge | [Apple doc] HIG "Vertical controls" |
| Bars in right-to-left languages | the vertical strip stays on the same hardware side; it does not flip | [Apple doc] HIG |
| How the app learns its state | not from a "which screen" flag. Size classes (`horizontalSizeClass`/`verticalSizeClass`), the scene's bounds, safe areas, `toolbarVerticalEdge` (SwiftUI environment) / `verticalBarEdge` (UIKit trait) for "are bars on the side", reserved regions for the fold and cameras, and `onHingeChange` only for effects | [Apple doc] Preparing…; [SDK] `toolbarVerticalEdge` (iOS 27.1) |
| `UIScreen.main` | "ambiguous" on a two-screen device and "will be deprecated". Use the window scene instead | [Apple talk] 111461 |
| New windows | the inner screen can hold several windows of the same app; **the outer screen cannot create new windows**, so a request must handle failure | [Apple talk] 111464 |
| Build requirement | built with Xcode 26 or earlier, the app does not run under the status bar and camera (it is boxed in). Built with the iOS 27.1 SDK (Xcode 27.1+), it fills the screen and gets the vertical bars | [Apple doc] Preparing…; [Apple talk] 111461 |
| `UIRequiresFullScreen` | still honoured, but the app still resizes when the phone opens or closes | [Apple talk] 111461 |
| Screenshot sizes | outer 1398 x 2034 (portrait) or 2034 x 1398 (landscape); inner 2007 x 2853 or 2853 x 2007. **Required from April 2027** for apps built with the iOS 27.1 SDK or later. Submitting them adds a "made for iPhone Duo" badge to the product page | [Apple doc] App Store Connect screenshot specifications |
| Entitlements | none mentioned for any of the Duo layout, hinge or accessory APIs | [Apple doc] the pages read; [SDK] no entitlement keys in the headers |

### 1.1 New APIs and when they became available ([SDK] iOS 27.3 SDK)

| API | What it does | iOS |
|---|---|---|
| `ArrangementView { primary } secondary: { … }`, `.arrangementViewStyle(.split / .overlay / .automatic)`, `.axes(_:)` | two-view layout container that follows the shape and the fold | 27.1 |
| `.splitArrangementLayoutRatio(…)`, `.splitArrangementLayoutSize(…)`, `.splitArrangementFixedLayoutSize(…)`, environment `splitArrangementAxis` | size limits inside a split arrangement | 27.1 |
| `.overlayArrangementEdge(_:)`, environment `overlayArrangementZIndex` | overlay placement, and "am I in front or beside" | 27.1 |
| `GeometryProxy.reservedRegions(kind:options:layoutDirectionBehavior:)`, `ReservedRegion` (`.division`, `.occlusion`, `.includeInactive`) | where the fold and cameras are, in the view's own coordinates; frames are mirrored for right-to-left by default | 27.1 |
| `UIView.reservedRegions(of:)`, `UIViewReservedRegion` | UIKit equivalent | 27.1 |
| `onHingeChange`, `DeviceHinge` (`.closed / .partiallyOpen / .fullyOpen`, `angle`) / `UIHingeInteraction`, `UIHinge` | hinge status and angle; **not for layout** | 27.1 |
| `ContentMarginGuide.container`, `.contentMargins(for:…)` | new margin guide | 27.1 |
| `ToolbarContent.axisBehavior(.automatic / .horizontalOnly / .verticalPreferred)` | whether a toolbar item may go in the side strip | 27.1 |
| `.toolbarVerticalBehavior(.automatic / .disabled)` | stop a view's (for example a sheet's) bars going vertical | 27.1 |
| `.toolbarVerticalCompressionBehavior(.prefersToolbarItems / .prefersTabBar)` | which gives way first when the strip is full | 27.1 |
| `.visibilityPriority(…)`, `ToolbarItemVisibilityPriority`, `ToolbarOverflowMenu` | which toolbar items fall into the system overflow menu first | 27.0 |
| `.presentationPlacement(…)` | where a sheet sits on the inner screen | 27.0 |
| `.toolbarTitleAlignment(…)` | leading or centred bar title | 27.2 |
| `.toolbarContainerBehavior(.local)`, `.scrollGestureAxisLock(…)` | keep a toolbar local to its view; lock scrolling to one direction | 27.3 |
| `.sceneAccessory { ExternalNonInteractiveAccessory { … } }` | show content on a connected external display or AirPlay | 27.0 |
| `CameraCaptureAccessory` / `UIWindowSceneSessionRoleCameraCaptureAccessory` | show content on the Duo outer screen **only while the app is open full-screen on the inner screen with an active camera capture session** | 27.1 |
| `XCUIDevice.shared.hinge?.angle` (UI tests, `XCUIAutomation`) | set the hinge angle from a UI test. On a real device, opening a closed phone this way is not supported | Xcode 27.x |

Not available here: the Xcode "DocumentationSearch" tool was not offered to this session, so Apple's documentation was read from developer.apple.com instead.

---

## 2. What iHymns does today on wide and narrow screens

Paths are under `appApple/Packages/iHymnsKit/Sources/IHFeatures/` unless stated.

| Area | Today | On iPhone Duo |
|---|---|---|
| App shell `RootContainerView.swift` | On iOS, a **compact** width shows a `TabView` of 7 sections (Home, Songbooks, Search, Favourites, Setlists, Live, Settings), each with its own `NavigationStack`. A **regular** width shows a different view: a three-column `NavigationSplitView` (sections, then list, then a "Select a Song" placeholder). Which one appears is an `if horizontalSizeClass == .compact` switch | Outer = compact, inner = regular, so **every open or close swaps the whole view tree**. `AppNavigationState.swift` stores only the selected section, not the screens pushed inside it, so the open song is very likely lost (inferred from code; not yet seen on the simulator) |
| Now Playing bar `NowPlayingBar.swift` and live banner `LiveStatusBanner.swift` | custom bars added with `.safeAreaInset(edge: .bottom)` in `RootContainerView.swift` | On the short outer screen (678 points tall) they take height that Apple's design gives back by moving bars to the side. On a book-pose inner screen, a full-width bottom bar runs across the fold |
| Song screen `SongDetailView.swift` + `SongDetailToolbar.swift` | one scrolling column: header, details, media, verses (`SongComponentView`), works, related songs. Toolbar: 8 items (smaller text, larger text, chords, offline, favourite, add to set list, share, plus "Compare With…") in a `ToolbarItemGroup` at `.bottomBar`, each with a title and an icon | Bars go to the side strip with 7 tabs, so items will overflow. On the open inner screen the words sit in one very wide column, and in book pose lines run through the fold. Titles plus icons are already right for side bars |
| Song pager `SongPagerView.swift` | swipe between songs of a songbook or set list | Fine on both screens; check the swipe does not clash with the fold |
| Set list editor `SetlistDetailView.swift` lines ~108-122 | on regular width, an `HStack` "workbench": the set list (`minWidth: 280`) beside a catalogue browser (`minWidth: 320`) | Needs at least 600 points. In the inner screen's detail column that is likely to be squashed or clipped (not yet seen). A hand-made `HStack` does not avoid the fold |
| Songbooks grid `SongbooksView.swift` line 39 | `GridItem(.adaptive(minimum: 160))` | Can produce an odd number of columns on the inner screen, so a tile sits in the fold. Apple: prefer an even number |
| Compare `SongComparisonView.swift` | regular width: two columns in a `Grid`; compact: swipeable A/B pages | A good fit for the two pages, but the middle gap does not line up with the fold |
| Live Follow `LiveFollowingView.swift`, host console `LiveHostControlsView.swift` | single column; follower header added with `.safeAreaInset(edge: .top)` | No use of the second page or of the tent pose |
| Phone as Apple TV remote `RemoteControlSurfaceView.swift`, `RemoteControlCoordinator.swift`, `TVProjectionBridge.swift` | the phone drives the Apple TV app over the local network. Projection itself is tvOS only (`ProjectionSceneView.swift`, `ProjectionCanvasView.swift`) | This is iHymns' current "second screen". There is no projection from the phone to a connected display |
| QR pairing `PairingScanView.swift` | the only camera use (`AVCaptureSession`) | The only place a camera-capture accessory could even be considered (section 6.3) |
| Live Activity (`IHLiveActivity`, `AppRootViewModel+LiveActivity.swift`) | Dynamic Island and Lock Screen | The outer screen's Dynamic Island grows downwards in the side strip; needs a visual check |
| Screen and idiom assumptions | `UIScreen` is not used anywhere. `userInterfaceIdiom` is used once, in `RemoteDeviceIdentity.swift` line 36, to name the device and not for layout. No `GeometryReader` in the features code | Good: nothing to unpick |
| Build settings | iOS deployment target 26.0 (`appApple/Config/Shared.xcconfig` line 59; `Package.swift` `.iOS(.v26)`). iPhone orientations: portrait plus both landscapes (`project.pbxproj`, `INFOPLIST_KEY_UISupportedInterfaceOrientations_iPhone`). No `UIRequiresFullScreen`. No scene manifest key, so multiple windows are probably off (check the built Info.plist) | Keep landscape: Apple recommends it for the tent pose |
| Toolchain | local builds use Xcode 27.x (`appApple/dev-docs/Local-Builds.md`); store uploads come from the owner's Mac (D-015). **GitHub's `apple.yml` picks `Xcode_26*`** | Any code using 27.1 APIs will not compile in GitHub's check until it moves |

---

## 3. Design: one app that changes shape, not two apps

Apple's guidance, applied (HIG "Designing for iPhone Duo" and talks 111463/111466): design for two size classes (compact outside, regular inside); let the layout grow rather than redesigning per pose; keep the same functions and the same place in every pose; use system containers first (they handle the fold for free); use arrangement views where we already have "two things side by side"; read reserved regions only in custom views that place things by hand; make small moves rather than rearranging; keep controls out of the fold.

### 3.1 App shell: one container that keeps your place (fixes the biggest problem)

* **Keep the reader's place.** Move each section's navigation path (the stack of screens pushed in it) into `AppNavigationState` (for example `paths: [RootSection: NavigationPath]`, or typed arrays of the existing `SongID` / `SongPagerRequest` / `Songbook` / `Setlist` values), so a layout change, a rotation or an open/close never discards it. Do this in every option below.
* **Recommended (OD-2, option A): one `TabView` with `.tabViewStyle(.sidebarAdaptable)`** (iOS 18+) on iOS. It shows a tab bar on the outer screen and lets the inner screen show the sections as a sidebar, and it is one container, so nothing is rebuilt on open or close. Apple names this pattern for Duo (talk 111461: "On the inner display, you can opt into a sidebar"). Inside the list sections (Songbooks, Search, Favourites, Setlists, Home), use a **two-column `NavigationSplitView` (list, then song)**. On the outer screen it collapses to the normal phone stack. On the inner screen it shows **the list on the left page and the words on the right page**, and Apple's split view already sizes its columns to the two halves when the phone is half-folded (HIG "Split views"; talk 111463, Reminders). macOS and visionOS keep their current split view (`#if os(macOS) || os(visionOS)` branch) to limit change.
* The 7 sections stay. On the outer screen in landscape, the side strip is short, so Apple's overflow behaviour applies. Set `.toolbarVerticalCompressionBehavior(.prefersTabBar)` on list screens (finding things matters most) and `.prefersToolbarItems` on the song screen (reading controls matter most), as the HIG's "navigation-focused versus task-oriented" rule says.
* Keep deep links, App Intents (`AppNavigationState.pendingDeepLink`), the Mac ⌘1-⌘7 commands (`Apps/iHymns/Sources/IHymnsApp.swift`) and Handoff working: they all set `selectedSection` and should now also set that section's path.

### 3.2 The outer screen (closed) as a first-class phone screen

* Content width is roughly a normal iPhone's once the side strip is taken off, but the screen is **short** (678 points tall in portrait, 466 in landscape).
* **No custom bottom bars.** Move `NowPlayingBar` to the system mini-player slot, `.tabViewBottomAccessory` (iOS 26+). The system then places it correctly with side bars and around the fold. How it is drawn with vertical bars on Duo is **[Not verified]**, so step 7 checks it on the simulator before committing. Fallback: keep `.safeAreaInset` but make it fold-aware (section 5). Treat `LiveStatusBanner` the same way, or fold it into the same accessory when both would show.
* Song screen on a short screen: keep the header compact when the vertical size class is compact (outer landscape), so verse 1 is visible without scrolling.
* Toolbar priorities for the song screen, set with `.visibilityPriority` (iOS 27.0+): high = Larger/Smaller text and Chords; medium = Favourite, Add to Set List; low = Share, Save Offline, Compare. Low items go into Apple's own overflow menu (no home-made "…" menu). All items already have a title and an SF Symbol, which side bars require.
* Sheets: leave the system default (bars go vertical on the outer screen). Single-button sheets such as `SheetMusicView` and `LyricLineEnrichmentSheet` may use `.toolbarVerticalBehavior(.disabled)`, which Apple suggests for "a sheet with only one toolbar button".
* Landscape on the outer screen (compact both ways): lyrics reading in tent pose. Keep supported (already in the Info.plist).
* Dynamic Type at the largest accessibility sizes must still fit (466-point pages).

### 3.3 The inner screen (open, flat): use the space, do not just stretch

* Shell: the sidebar plus list-and-song columns (3.1).
* **Song "reading spread" (OD-3)**: on a regular-width, wide view, show the words on one page and a **companion page** on the other, using `ArrangementView` with the `.split` style, the words as primary and the companion as secondary. The companion holds, chosen from a small picker: **sheet music** (`SheetMusicView`'s PDF), **translation** (the original beside a translated or other-language version, reusing `SongComparisonView`'s paired layout), or **details** (credits, works, related songs, media from `SongMetadataView` / `SongWorksSection` / `RelatedSongsShelfView` / `SongMediaSection`). A toolbar button, "Spread" (icon `book.pages`), hides the list column (`NavigationSplitViewVisibility.detailOnly`) so the song gets both pages. In portrait on the inner screen, the split arrangement stacks (words on top, companion below). With `.axes(.horizontal)` it shows only the words when the view is taller than wide; recommended, so portrait stays a calm single column.
* If a song has no companion content (for example a store viewer for whom music is hidden under D-017/D-018), **do not show an empty page**: fall back to a single, comfortably narrow column (a readable line length, not the full 951 points).
* Set list editor: replace the `HStack` workbench with a split arrangement (set list primary, catalogue browser secondary) and remove the fixed 280/320 minimum widths. Drag and drop between the two pages keeps working.
* Songbooks grid: when a division region exists (asked with `.includeInactive`, so the count does not jump as the phone folds), use an even number of columns (Apple talk 111463).
* Compare: keep the two-column `Grid`, but read the division and make the middle gap at least the fold's width, so column A is wholly on the left page and B on the right.

### 3.4 Half-folded poses

* **Book pose** (fold top to bottom): system split views move each column to its own page. Our arrangement views do the same automatically. Sheets, alerts and menus move off the fold by themselves (HIG). Scrolling lists may run through the fold, and Apple says that is acceptable for continuous scrolling content, but for the song words it is not ideal. The reading spread keeps the words on one page.
* **Laptop or tent pose** (fold left to right, inner screen portrait, standing on a table): Apple: top half for "visible at a distance" content, bottom half for touch. Use this for:
  * **Live Follow (follower):** `ArrangementView` `.overlay`, with the status and "Leave" controls as primary and the words as secondary. Flat, the controls float over the words as today. Half-folded, the words take the top half and the controls the bottom: a phone standing on the pew-ledge.
  * **Live host console** and **Apple TV remote** (`LiveHostControlsView`, `RemoteControlSurfaceView`): `.split`, with "what is on screen now" as one view and the big next/previous/blackout controls as the other. When standing up, the preview is on top and the controls at the bottom, which suits a phone resting on a lectern.
* Never drive these from the hinge angle; arrangement views and reserved regions do it (Apple's explicit rule).

### 3.5 Two apps on the inner screen, and a pinned video

The app must work at half the inner screen (about 475 points wide, likely compact width) on either side, with its bars on its outer edge, and when a pinned Picture in Picture video squeezes it vertically. Nothing special to build beyond sections 3.1-3.3. Only testing (section 10).

---

## 4. Ideas evaluated

Cost: S = under a day of building, M = 1-3 days, L = 3+ days (fast-tier building, excluding review).

| Idea | What a person sees | Fits Apple's design? | Cost | Recommendation |
|---|---|---|---|---|
| Song list on the left page, words on the right | open the phone and the list and song sit side by side, like a book | yes: split view, Mail's own example | M (part of the shell change) | **Yes, phase 1** |
| Keep your place on open/close | close the phone mid-verse and the same song is still there | required by HIG ("consistent experience across displays") | M | **Yes, phase 1 (most important)** |
| Words plus sheet music side by side | musicians read words and score together | yes: split arrangement (main plus detail) | M | **Yes, phase 2** (in the reading spread) |
| Words plus translation side by side | original on one page, translation on the other | yes | S-M (reuses Compare) | **Yes, phase 2** (in the reading spread) |
| Words flowing across two pages like a printed hymnal (verse 1 left, verse 2 right) | feels like an open hymn book | allowed (custom layout plus division), but it is a custom layout that Apple says to keep small and predictable | L | **Later, owner choice (OD-3 option B)** |
| Set list beside the current song | while singing through a set list, the list stays on the left page | yes: falls out of the list-and-song split for the Setlists section | S (once 3.1 lands) | **Yes, phase 1** |
| Set list editor beside the catalogue | two pages, drag from right to left | yes: split arrangement replaces the `HStack` | S | **Yes, phase 1** |
| Search beside results | search field over the list page, result opens on the right page | system behaviour (search field adapts to the page it searches) | none extra | **Yes, comes with 3.1** |
| Dual-page Live Follow | words on top, controls below in tent pose | yes: overlay arrangement | S-M | **Yes, phase 2** |
| Host / Apple TV remote in lectern pose | preview on top, big controls below | yes: split arrangement | M | **Yes, phase 2** |
| **Presenter notes on one built-in screen, congregation view on the other** | — | **Not possible with Apple's SDK.** While open, the outer screen can be used only by a camera-capture accessory during an active camera session | — | **No** (section 6.3) |
| Words on a **connected projector or TV** (cable or AirPlay) while the phone shows the controls | the church projector shows clean words; the phone stays the operator's console | yes: `ExternalNonInteractiveAccessory` (iOS 27.0) | M-L | **Yes, phase 3 (OD-4)**; works on every iPhone and iPad, not only Duo |
| Two iHymns windows side by side on the inner screen | e.g. a set list in one window and a different song in another | yes (Duo is "the first iPhone to support multiple instances of your app's UI") | M (needs per-window navigation state) | **Later, owner choice (OD-5)** |
| Hinge as an input (an effect when opening) | decoration | allowed but adds nothing for a hymn app | S | **No** |

---

## 5. What must never cross the fold

When a division is active, these stay wholly on one page (using system containers, arrangement views or a reserved-region check in the view that places them):

1. **Any button or tap target**: toolbar items, the Now Playing play/stop buttons, Live "Leave", remote-control buttons, the set list drag handles. (System bars, sheets, alerts, menus and popovers already move aside.)
2. **A single lyric line in the reading spread**: the words page is one page. In plain scrolling (no spread) Apple accepts continuous text running through the fold, but the spread is the better reading experience.
3. **The two halves of a pair**: list and song, words and companion, set list and browser, compare column A and B, the projection preview and its controls.
4. **Songbook tiles**: even column count when a division exists.
5. **Custom bottom bars** (`NowPlayingBar`, `LiveStatusBanner`) if they stay custom: the controls go on the trailing page, the closer one as the phone closes, which matches Apple's "alerts move to the trailing side" rule.
6. Nothing important under the **outer camera / Dynamic Island** (system bars handle it; a custom overlay must read `.occlusion` regions), and nothing important under the **inner camera** while a camera session runs (the QR scanner).

---

## 6. Second screens and the outer screen

### 6.1 External display or AirPlay (recommended, OD-4)

* Register `.sceneAccessory { ExternalNonInteractiveAccessory { … } }` (iOS 27.0) on a new "Present" screen, or on the song screen when the reader chooses "Show on connected screen". The system shows the content when a display or AirPlay receiver is connected and removes it when it goes away; `.onAvailabilityChange` tells us whether to show the control. The content is non-interactive.
* Draw it with the existing **`ProjectionCanvasView`** (already a pure, shared view built for a clean 10-foot screen: words, blackout, logo, current-line highlight) driven by a phone-side `ProjectionViewModel` (already "driver-agnostic", per its header). Next/previous/blackout on the phone reuse the remote-control surface's layout.
* This is a new feature for every iPhone and iPad, and it is how Apple intends "second screen" to work on iPhone. On Duo it works whether the phone is open or closed.
* D-017/D-018: projection shows only what this viewer may read; store builds show only confirmed public-domain songs. The external screen must never show anything the phone hides.

### 6.2 Apple TV over the local network (exists, keep)

No change beyond the lectern-pose layout of the remote (3.4).

### 6.3 The outer screen while the phone is open (verified: not usable for iHymns)

Apple allows content on the outer screen while open **only** through `CameraCaptureAccessory`, and only while the app is full-screen on the inner screen **with an active camera capture session** ([Apple doc] "Registering a camera capture accessory on iPhone Duo"; [SDK] `UISceneAccessory.h`; [Apple talk] 111464). iHymns' only camera use is the QR pairing scan (`PairingScanView.swift`), and while scanning a TV the outer screen faces the TV, so nobody would read it. Starting a camera session just to borrow the outer screen would turn on the camera privacy indicator, need a camera reason the app cannot honestly give, and invite App Review rejection. **Decision from principles (not an owner question): not used.** If Apple later adds a general accessory for the outer screen, revisit (tracker issue in step 18).

### 6.4 Several windows on the inner screen (OD-5)

Needs `INFOPLIST_KEY_UIApplicationSceneManifest_Generation = YES` with `UIApplicationSupportsMultipleScenes = YES` (this also turns on multiple windows on iPad), plus per-window navigation state. Today one `AppNavigationState` is built once in `IHymnsApp.init()` and registered with `AppDependencyManager` for App Intents, so two windows would move together. That has to be split (one per window, with intents targeting the most recently active window). New-window buttons must use `UIWindowSceneActivationAction` or handle failure, because the outer screen cannot create windows (talk 111464).

### 6.5 Dynamic Island and Live Activity

Nothing to build; check the existing Live Activity's compact and expanded looks in the outer screen's side strip (step 15).

---

## 7. Arrangement wrapper (shared module, keeps iOS 26 working)

Deployment target stays iOS 26 (B9: current and previous major versions; recorded here as applied from that standard, not an owner question). Add one shared view, for example `IHAdaptivePair` in `IHDesign` (modularity rule: one shared module, used everywhere):

* iOS/macOS 27.1+: `ArrangementView { primary } secondary: { secondary }.arrangementViewStyle(style)`.
* Older systems: today's behaviour (an `HStack`/`VStack` picked by size class), so iOS 26 users see no change.
* Never placed inside a `List`, `ScrollView`, `Grid` or `NavigationSplitView` column that lays out other views, and never containing a `NavigationSplitView` or `TabView` (Apple's stated limits). A comment and a source-reading guard test (`tests/` style, like the existing tree-derived guards) enforce it.
* The pure "which layout" decisions (column count given a division, whether to show the companion, toolbar priority table) live in small testable functions, following `SongComparisonEngine.ComparisonLayout.layout(horizontalSizeClass:)`.

---

## 8. Design language (Liquid Glass plus Duo's "reimagined iOS")

From the HIG page (new, 9 September 2026) and talks 111462/111466:

* **Bars on the side are the core pattern; do not fight them.** Use system bars only (`.toolbar` on `NavigationStack`/`NavigationSplitView`, `TabView`). Custom bars are not moved. Our custom bottom bars are the main thing to fix (3.2).
* **Order in the strip:** Back/Close at the top, then the prominent action (Done), then groups. Use semantic placements (`.cancellationAction`, `.confirmationAction`, `.topBarPinnedTrailing`) and `ToolbarItemGroup`, never hand-made spacing. Our toolbars already use `.cancellationAction`/`.confirmationAction`/`.primaryAction` (17/5/14 uses), which is the right start.
* **Every item has a title and an SF Symbol.** Text-only items stay horizontal, and custom-view items are never moved. Prefer symbols to text buttons.
* **Use the system overflow menu** (`ToolbarOverflowMenu`), keep the ellipsis symbol only for overflow, and set priorities.
* **Asymmetric safe areas and margins:** never assume left equals right. Content aligned to the safe area gets the offset for free. Full-bleed backgrounds may extend under the side strip (`.backgroundExtensionEffect()` for the Song of the Day hero card, `SongOfTheDayHeroCard.swift`).
* **Concentric corners:** custom rounded cards near screen edges use `ConcentricRectangle` / `containerCornerOffset` so they match the Duo's corner shapes (talk 111461).
* **Liquid Glass** is already used through system toolbars (see the `SongDetailToolbar.swift` header). Keep custom glass to a minimum and let bars supply it.
* **Small moves, not rearrangement**, when folding. **Same functions in every pose.** Do not tie a feature to a pose (the tent-pose layouts are extra presentation of controls that exist everywhere).
* Run Apple's Xcode 27.1 "App Resizability" assistant skill (talk 111461) on the owner's Mac as a final audit (manual, step 16).

---

## 9. Languages and translations, where they touch layout

* **App interface language:** the Apple app's interface is English only today (no string catalogue found under `appApple/`). If it is localised later, longer labels make toolbar items overflow sooner on the outer screen, and side bars show icons only. That is another reason every item needs a symbol, and why no new text-only buttons should be added.
* **Song content is many languages.** Language names already come from `LanguageDisplay.swift` (policy MWBM-MEDIA-LANG, `docs/standards/media-language-bcp47-policy.md`, UI-010/UI-040). The translation companion page (3.3) shows the **original first** (LANG-010) and names each side with `LanguageDisplay`. The tags come from the server through `includes/media_language.php`. The app never changes a tag or invents a script (LANG-024), and `und` stays unknown (LANG-003).
* **Right-to-left songs:** reserved-region frames are mirrored for right-to-left layouts by default (good; keep the default `.mirrors`), and the side bars stay on the hardware side. **Found:** `SongComponentView.swift` does not set the writing direction from the song's language, so an Arabic or Hebrew hymn follows the interface direction. In a two-page spread the reading order also matters (a right-to-left song's first page is the right page). Recommended: decide direction from the BCP 47 tag through `Locale.Language(identifier:).characterDirection`, and treat `und` or no tag as "follow the interface". Track it as its own issue (step 18), since it is not Duo-only.
* **Narrow pages (about 466 points):** long words (German, Welsh), CJK line breaking and long language names ("Portuguese (Brazil)") must wrap, not truncate. Chord positions are per code point (rule #21). Check that chord-over-word alignment survives wrapping on the narrow page.
* **Per-line translations** (`tblLyricLineTranslations`, rule #21) are mostly empty on `dev` (see the `LyricLineEnrichmentSheet.swift` header), so the translation page will mostly show whole-song translations and counterparts at first.

---

## 10. Testing plan

1. **Unit tests** (`swift test`, `Packages/iHymnsKit/Tests/IHFeaturesTests`): the pure layout decisions (section 7), and navigation-path persistence (a path survives a simulated compact-to-regular switch, a deep link sets section plus path).
2. **New UI-test target `iHymnsUITests`** (added to `appApple/iHymns.xcodeproj` in Xcode, per D-004), skipped when `XCUIDevice.shared.hinge == nil`. Poses by hinge angle: closed (0), half-open (about 1.6-2.0 radians), fully open (π). **[Not verified]** which exact angles the system counts as "partially open"; the test reads the app's own state (an accessibility label in Debug builds) rather than assuming.
   * Open a song closed, then open the phone: the same song is showing (the 3.1 regression test).
   * Half-open book pose: list and song on separate pages. In the spread, words and companion on separate pages. Toolbar buttons are not in the division (read from element frames versus the division frame reported by a Debug-only readout).
   * Tent pose: Live Follow words on top, controls below.
   * Outer landscape: Larger/Smaller text and Chords still visible, the rest reachable in overflow.
3. **Manual checks in Device Hub** (Xcode 27.1+): each pose, rotated; 50/50 split with the app on the left and then the right; Picture in Picture pinned on top; largest Dynamic Type; VoiceOver reading order (list then song; words then companion); dark mode; the "Right-to-Left Pseudolanguage" scheme option; Live Activity in the side strip.
4. **Preview and snapshot sizes (points):** outer 466 x 678 and 678 x 466; inner 669 x 951 and 951 x 669; half-screen split about 475 x 669 (estimate); book pages about 466 x 669 each (estimate, because the fold width is not verified).
5. **Simulator facts verified today:** a fresh iPhone Duo simulator boots **closed** (outer screen on, inner screen black). `simctl` has no pose command. Turning the outer screen off with `simctl io … screenConfig power off` does **not** open it. Poses come from Device Hub or `XCUIDevice.shared.hinge` in a UI test.
6. No physical iPhone Duo was used. Real-device checks before release are listed in section 14.

---

## 11. Screenshots (1398 x 2034 and 2007 x 2853) and store text

**Why the earlier Duo screenshot failed (verified today):** `xcrun simctl io <udid> screenshot <file>` returns "Invalid argument" on Duo because there are two built-in screens and it will not pick one. With `--display=primary` it wrote a **1398 x 2034** outer screenshot; with `--display=primary-1` a **2007 x 2853** inner one (both verified by pixel size).

Changes to `appApple/Scripts/screenshots.sh` (and a note in `appApple/fastlane/screenshots/README.md`, replacing the "would not produce a screenshot" line):

* Add an optional `DISPLAY` setting passed as `--display=$DISPLAY` to `simctl io … screenshot`. Duo outer = `primary`, inner = `primary-1`.
* Outer set (closed, portrait): the existing six shots with `DISPLAY=primary`.
* Inner set: the phone must be open. Either the new UI-test target sets `hinge.angle = .pi` and navigates (preferred, repeatable), or the owner opens it once in Device Hub and the script runs with `DISPLAY=primary-1` (manual fallback). Inner shots should show the Duo design: list and song side by side, and the reading spread with sheet music or translation.
* Landscape sizes (2034 x 1398, 2853 x 2007) are optional.
* Content: only the demo hymns once they are **confirmed** public domain (D-017), checked by the read-only admin query route the owner chose.

**Store text (D-017: must stay true):** add one sentence only **after** steps 4-11 are built and checked on the simulator, for example in `appApple/fastlane/metadata/en-GB/description.txt` and `en-US/description.txt`: "On iPhone Duo, open the phone to see your song list and the words side by side, or the words beside the sheet music." Mention a projector or TV screen only once 6.1 ships. Run `appApple/Scripts/check-store-text.sh`. Submitting Duo screenshots turns on Apple's "made for iPhone Duo" badge, so submit them only after the Duo work is in the build being reviewed. D-021 rules out treating them as optional; Apple requires them from April 2027 anyway.

---

## 12. Build steps, in order

Each step: commit and push to the working branch, update #2283, and review where marked (A6: Opus plus Codex, never a weaker model). Retry limit: two attempts per step, then stop and report.

| # | Step | Files | Tier | Size | Depends on |
|---|---|---|---|---|---|
| 1 | Move GitHub's Apple check to Xcode 27.1 or later (select the newest `Xcode_27*`, fail loudly if none) | `.github/workflows/apple.yml` (the upload workflows are disabled under D-015) | Haiku | S | OD-1 |
| 2 | Screenshot script: `DISPLAY` option; README note; outer-screen set | `appApple/Scripts/screenshots.sh`, `appApple/fastlane/screenshots/README.md` | Haiku | S | — |
| 3 | `IHAdaptivePair` wrapper plus pure layout-decision functions plus unit tests plus guard test (never inside a List/ScrollView) | `IHDesign/` (new file), `Tests/IHDesignTests/`, `tests/` | Sonnet | M | 1 |
| 4 | Keep the place: per-section navigation paths in `AppNavigationState`; deep links, intents and Mac commands set them; tests | `AppNavigationState.swift`, list views' `.navigationDestination` call sites, `IHymnsApp.swift` | Sonnet | M | — |
| 5 | Shell: one `.sidebarAdaptable` `TabView` on iOS, list-and-song `NavigationSplitView` per list section; macOS/visionOS unchanged. **Review (Opus + Codex)** | `RootContainerView.swift` | Sonnet | L | 4, OD-2 |
| 6 | Bars: song-toolbar `visibilityPriority`; `toolbarVerticalCompressionBehavior` per screen; single-button sheets; availability gates (27.0/27.1) | `SongDetailToolbar.swift`, `SongDetailView.swift`, `SheetMusicView.swift`, `LyricLineEnrichmentSheet.swift` | Haiku | S | 1 |
| 7 | Now Playing / live banner: try `.tabViewBottomAccessory`; check on the Duo outer screen and in book pose; otherwise make them fold-aware | `NowPlayingBar.swift`, `LiveStatusBanner.swift`, `RootContainerView.swift` | Sonnet | M | 5 |
| 8 | Set list editor: split arrangement, remove fixed minimum widths | `SetlistDetailView.swift` | Haiku | S | 3 |
| 9 | Songbooks grid: even columns when a division exists | `SongbooksView.swift` | Haiku | S | 3 |
| 10 | Compare: gap follows the fold | `SongComparisonView.swift` | Sonnet | S | 3 |
| 11 | Reading spread: words plus companion (sheet music / translation / details), "Spread" button, empty-companion fallback, readable line length. **Review** | `SongDetailView.swift` (watch the LOC budget: split into new files), new `SongCompanionView.swift` | Sonnet | L | 3, 5, OD-3 |
| 12 | Live Follow overlay arrangement; host console and Apple TV remote split arrangement | `LiveFollowingView.swift`, `LiveHostControlsView.swift`, `RemoteControlSurfaceView.swift` | Sonnet | M | 3 |
| 13 | External display / AirPlay projection with `ExternalNonInteractiveAccessory` + `ProjectionCanvasView`; D-017 respected. **Review** | new `PhonePresentView.swift`, `ProjectionViewModel.swift` (phone driver) | Sonnet | L | OD-4 |
| 14 | Multiple windows: scene manifest key, per-window navigation state, failure-safe new-window action | `project.pbxproj` (in Xcode), `IHymnsApp.swift`, `AppNavigationState.swift` | Sonnet | M | 5, OD-5 |
| 15 | UI-test target with hinge poses (section 10.2); Live Activity check | new `appApple/UITests/`, `project.pbxproj` (in Xcode, D-004) | Sonnet | M | 5, 11 |
| 16 | Manual Device Hub pass plus Apple's "App Resizability" skill; fix findings (serious only; the rest become issues) | — | Owner's Mac, Sonnet for fixes | S-M | 5-12 |
| 17 | Inner and outer screenshots at 1398 x 2034 and 2007 x 2853; store sentence; `check-store-text.sh` | `screenshots.sh`, `fastlane/metadata/*/description.txt` | Haiku | S | 15, 16, confirmed demo hymns |
| 18 | Tracker and docs: issues for the right-to-left lyric direction, the hymnal two-page flow (if deferred), the outer-screen-while-open revisit; Apple release notes; handoff; record OD answers in `docs/decisions/` and on #2283 | `docs/`, issues | Haiku | S | — |

Phase 1 = steps 1-10 (keep the place, list beside song, bars, set list, grid, compare, screenshots). Phase 2 = 11, 12, 15-17. Phase 3 = 13, 14.

---

## 13. Risks

1. **Shell rewrite (step 5) is the riskiest change:** deep links, App Intents, Handoff, Spotlight, the Mac menu and iPad layout all pass through it. It needs the step 4 tests first and a full review.
2. **Toolchain:** if GitHub's runner has no Xcode 27.1+, the Apple check cannot compile the new code (OD-1).
3. **Arrangement placement rules:** an `ArrangementView` inside a `List`/`ScrollView` or around a split view is unsupported by Apple and could make content unreachable. The guard test in step 3 catches it.
4. **Simulator only:** no real Duo. Fold width, angle thresholds, real hinge feel and the inner camera are unverified.
5. **D-017/D-018:** companion pages and projection must hide exactly what the main screen hides. An empty companion must collapse, not show a blank page.
6. **LOC budget:** `SongDetailView.swift` is near the repo's size tripwire (noted in `SongPagerView.swift`'s header), so new work goes in new files.
7. **Multiple windows** change iPad behaviour too, and App Intents currently assume one navigation state.
8. **New APIs (27.1-27.3)** may change in later releases. Keep everything behind availability checks and the wrapper.
9. **Accessibility:** VoiceOver order across two panes, and Dynamic Type on 466-point pages.
10. **Store truthfulness:** the Duo badge and any store sentence must match what the reviewed build does.

---

## 14. What could not be verified

* The Xcode DocumentationSearch tool was not available; Apple's documentation was read from developer.apple.com instead (pages listed in section 1).
* The app was **not built or run** on the Duo simulator (plan only). The two current-behaviour problems (lost place on open/close; squeezed set list workbench) are **inferred from the code**, not observed.
* Fold width in points; the hinge angles that count as "partially open"; how `.tabViewBottomAccessory` looks with side bars; whether scene accessories need the multiple-scenes setting; the outer corner-radius units.
* Whether GitHub's macOS runner image has Xcode 27.1+.
* Xcode 27.1's Swift version (Xcode 27.3 here has Swift 6.4.4), so a compiler-version switch cannot reliably tell 27.0 from 27.1.
* The owner's one-word addition "Language" was read as both design language and content language.
* Real-device behaviour of everything above, including the inner camera occlusion and hinge feel.

Simulator housekeeping: one iPhone Duo simulator (`1F758625…`) was booted for these checks, its outer screen was switched off and on again, and it was shut down. No app was installed. Test screenshots are in the session scratchpad only.

---

## 15. Owner decisions

Settled from the owner's principles and standards, not asked: deployment target stays iOS 26 with availability checks (B9); the outer screen is not used while open (Apple allows it only for camera capture, section 6.3); Duo screenshots go in with the first release that contains the Duo work (D-021 rules out "optional"); no hinge-driven effects (no user value).

**OD-1 · Move GitHub's Apple check to Xcode 27.1 or later.** *Blocks steps 3 onwards from passing GitHub's check.*
Why it needs deciding: the new Duo tools exist only in the iOS 27.1 SDK, and `apple.yml` is pinned to Xcode 26.
| Option | Effect |
|---|---|
| A. Move the check to the newest Xcode 27 on GitHub's runner, and fail clearly if none is installed (**recommended**) | GitHub keeps checking every change. Store builds are already made on your Mac with Xcode 27.x (D-015), so nothing else changes |
| B. Keep GitHub on Xcode 26 and hide the Duo code from older compilers | fragile: Xcode 27.0 and 27.1 cannot be told apart reliably, so builds could break or silently drop features |
| C. Stop GitHub's Apple check and rely on local checks | loses the automatic safety net (B11) |
Recommendation: A. Reply: "A", "B" or "C".

**OD-2 · App layout container on iPhone and iPad.** *Blocks step 5.*
Why: today the app swaps between two different layouts by width, which loses the open song when a Duo opens or closes, and also changes the iPad look.
| Option | Effect on people |
|---|---|
| A. One tab container: tab bar when closed, sidebar when open; list and song side by side inside it (**recommended**) | the place is never lost; open the phone and see list plus song like a book. iPad gets the same modern layout (sidebar, then list and song) instead of today's three columns. Mac and Vision unchanged |
| B. Keep both layouts, only remember the place | smaller change; still swaps layout on every open/close (a visible jump), and does not follow Apple's Duo pattern as closely |
Recommendation: A, because it is Apple's named pattern for this device and removes the jump. Reply: "A" or "B".

**OD-3 · How a song uses the open screen.** *Blocks step 11; does not block phase 1.*
| Option | Effect |
|---|---|
| A. Words on one page, a companion page (sheet music, translation or details) on the other (**recommended**) | built from Apple's split arrangement; cheap and predictable; useful to musicians and bilingual congregations |
| B. Words flowing across both pages like a printed hymnal | the most "book-like", but a custom layout (L size); harder to keep predictable as the phone folds |
| C. A now, B later as a tracked idea | — |
Recommendation: C. Reply: "A", "B" or "C".

**OD-4 · Show the words on a connected projector or TV from iPhone or iPad.** *Does not block phases 1-2.*
| Option | Effect |
|---|---|
| A. Build it with Apple's external-display accessory (**recommended**) | a church can plug a phone into the projector (or AirPlay) and show clean words while the phone is the console. Works on all iPhones and iPads, Duo included. Store builds still show only confirmed public-domain songs |
| B. Keep Apple TV as the only big-screen route | no new work; churches without an Apple TV cannot project from the app |
Recommendation: A: it is the SDK's real "second screen" and the owner asked for second-screen support. Reply: "A" or "B".

**OD-5 · Two iHymns windows side by side (inner screen and iPad).** *Does not block anything else.*
| Option | Effect |
|---|---|
| A. Yes, in phase 3 (**recommended**) | e.g. a set list in one window and a different song in another; also turns on multiple windows on iPad. Needs per-window navigation (M size) |
| B. No | one window only; still fully supported in split screen with other apps |
Recommendation: A, after phases 1-2. Reply: "A" or "B".

---

**Closing line:** Shipped on the local branch `chore/llm-rules-v3.7.0` (not pushed) as the commits listed on issue #2283 (phases 1-3 and the keep-place work); seen on the iPhone Duo and iPad simulators only, real devices not yet checked. Historical from here.
