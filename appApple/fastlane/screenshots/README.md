# App Store and TestFlight screenshots (issue #2275)

These are made with the real app running in a **Debug-only demo mode**. The demo mode feeds the
real screens a tiny built-in library of public-domain hymns through a pretend server inside the app.
No account, no personal data, no live server. The code is in
`appApple/Packages/iHymnsKit/Sources/IHFeatures/ScreenshotDemo/` and is wrapped in `#if DEBUG`, so a
Release build (TestFlight, App Store) does not contain it. This was checked: a Release build of the
iOS app has no occurrence of the demo switch or its pretend server. App Review therefore sees no hidden
mode. Turn it on with the launch argument `-IHYMNS_SCREENSHOT_DEMO` (extra arguments:
`-IHYMNS_DEMO_SCREEN songbooks|search|settings|song`, `-IHYMNS_DEMO_SONG HYM-0001`, `-IHYMNS_DEMO_QUERY the`,
`-IHYMNS_DEMO_DARK` on Mac).

## What was used

| Folder (`en-US/`) | Device and system (simulator unless stated) | Pixels | Store size class |
|---|---|---|---|
| `iPhone-18-Pro` | iPhone 18 Pro, iOS 27.0 | 1206 x 2622 | iPhone, Dynamic Island (medium), the required one |
| `iPhone-18-Pro-Max` | iPhone 18 Pro Max, iOS 27.0 | 1320 x 2868 | iPhone, Dynamic Island (large) |
| `iPad-Pro-13-inch-M5` | iPad Pro 13-inch (M5), iOS 27.0 | 2064 x 2752 | iPad 13 inch, required |
| `Mac` | This Mac (macOS 27.3), real app window | 1440 x 900 | Mac, 16:10 size |
| `Apple-TV-4K` | Apple TV 4K (3rd generation), tvOS 27.0 | 3840 x 2160 | Apple TV |
| `Apple-Vision-Pro` | Apple Vision Pro, visionOS 27.0 | 3840 x 2160 | Apple Vision Pro |

Locale: English (en-US) simulator default. Status bar on phones and iPad: 9:41, full battery and signal
(`simctl status_bar override`). Xcode 27.3. Light and dark: files named `...-light` / `...-dark`.
Apple TV has no dark variant and only two screens (see "Not covered").

## Songs shown, and why each is public domain

All were written long ago by authors who died long ago (before 1930), and the texts were published
before 1930 (in the United States they are public domain, and the authors have been dead 70+ years, so
also in the UK/EU). The text shown is the traditional wording; nothing modern (no recent translation,
arrangement, or tune) is shown.

| Song | Writer (died) | First published |
|---|---|---|
| Amazing Grace | John Newton (1807) | 1779 |
| Holy, Holy, Holy! | Reginald Heber (1826) | 1826 |
| Nearer, My God, to Thee | Sarah Flower Adams (1848) | 1841 |
| It Is Well with My Soul | Horatio Spafford (1888) | 1873 |
| Abide with Me | Henry Francis Lyte (1847) | 1847 |
| Come, Thou Fount of Every Blessing | Robert Robinson (1790) | 1758 |
| O God, Our Help in Ages Past | Isaac Watts (1748) | 1719 |
| All Hail the Power of Jesus' Name | Edward Perronet (1792) | 1779 |
| Rock of Ages | Augustus Toplady (1778) | 1763 |
| Now Thank We All Our God | Martin Rinkart (1649) | 1636 (English by Winkworth, 1858) |
| Silent Night | Joseph Mohr (1848) | 1818 |
| O Come, All Ye Faithful | John Francis Wade (1786) | 1751 |
| Joy to the World | Isaac Watts (1748) | 1719 |
| Away in a Manger | Anonymous | 1885 |
| Hark! The Herald Angels Sing | Charles Wesley (1788) | 1739 |
| Swing Low, Sweet Chariot | Wallace Willis (died c. 1880) | c. 1865 |
| Steal Away to Jesus | Wallace Willis (died c. 1880) | c. 1862 |

The songbook names "Classic Hymns", "Carols and Seasonal" and "Spirituals and Gospel" are made up for the
demo; they are not real publications. The dates above are from general knowledge and have not been
checked against a source in this session; the owner should confirm them before submission (D-017
requires confirmed status).

## How to regenerate

```
cd appApple
# iPhone / iPad / Vision (Debug build, then capture):
Scripts/build-demo.sh iHymns "platform=iOS Simulator,id=<UDID>"
Scripts/screenshots.sh <UDID> fastlane/screenshots/en-US/<Folder>
# Vision: build with platform=visionOS Simulator, then XROS=1 Scripts/screenshots.sh ...
# Apple TV: Scripts/build-demo.sh iHymnsTV "platform=tvOS Simulator,id=<UDID>"
#           Scripts/screenshots.sh <UDID> <out> iHymnsTV app.ihymns
# Mac: Scripts/build-demo.sh iHymns "platform=macOS"; Scripts/screenshots-mac.sh <out>
#      (the terminal needs Screen Recording permission)
```
**iPhone Duo** (two screens, so say which one with `SIM_DISPLAY`):
```
SIM_DISPLAY=primary   Scripts/screenshots.sh <DUO-UDID> <out-outer>   # closed, 1398 x 2034
SIM_DISPLAY=primary-1 Scripts/screenshots.sh <DUO-UDID> <out-inner>   # phone must be open, 2007 x 2853
```
A fresh Duo simulator starts closed. `simctl` cannot open it; use Device Hub in Xcode 27.1+ or a UI test.

Build output goes to `appApple/build/dd` (ignored by git; delete it afterwards). List simulators with
`xcrun simctl list devices available`.

## Not covered (and why)

* **Apple Watch (required by Apple for a watchOS app):** the Watch app crashes at launch in the simulator
  (`EXC_BREAKPOINT`, unpaired watch simulator; not caused by demo mode, which the Watch app does not use).
  No honest screenshot could be taken. Needs a paired iPhone and Watch simulator, or a real watch.
* **iPhone Duo (required from April 2027 for apps built with the iOS 27.1 SDK or later):** not yet captured.
  The earlier failure (`simctl io screenshot` returning "Invalid argument") happened because the Duo has two
  built-in screens and the command will not pick one. It works when told which: `SIM_DISPLAY=primary` gives
  the outer screen (1398 x 2034) and `SIM_DISPLAY=primary-1` the inner screen (2007 x 2853); both sizes were
  checked on the simulator (#2283). See "iPhone Duo" under "How to regenerate". The real shots wait for the
  Duo layout work and for confirmed public-domain demo hymns.
* **Apple TV:** only "Choose a Song" and "Songbooks" were captured. The Search tab and putting a song on the
  projection screen did not work in the simulator (Search returned to the tvOS home screen), so those are
  missing and need a look.
* **HomePod / home hub** has no App Store screenshots.
* **Not yet produced:** Settings screens, favourites/set lists (signed-in only), iPad dark Home,
  other locales, framed or captioned marketing images.
* On iPad, Mac and Vision the song screen opens as a sheet over the Home screen (the app's own link
  handling), so the Home screen is visible dimmed behind it.
* The Mac "Your Activity" card is squashed in the narrow sidebar (visible in the Mac and iPad shots). The
  small "Your Activity" numbers on iPad/Mac come from using the demo (a handful of views), not from a person.
