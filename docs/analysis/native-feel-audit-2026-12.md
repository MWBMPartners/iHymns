# Native-feel audit of the web app, 2026-12-23

Phase N1 of `docs/plans/set-list-service-2305.md`. Measured against `docs/standards/native-feel-web.md`.
Epic: #2307. Method: the guard `tests/test-native-feel.js` read `app.css`, `admin.css`, `index.php`,
`manifest.json` and every file under `js/`. Nothing was run in a browser or on a device.

## Met (guard passes)

- R1 viewport (`viewport-fit=cover`, zoom not blocked), R2 manifest (standalone, maskable icons),
  R3 home-screen tags and both theme colours, R10 one global reduce-motion block, R11 focus ring.
- R5 every service and set-list button class is 44 px or more.
- R4 for the service family: `.service-strip`, `.playlist-bar`, `.service-cue` already allow for
  the notch and home bar.

## Fixed in this change (the guard demanded it, one line each)

- `.setlist-end-screen` (end-of-list overlay) had no safe-area padding: now `max(1rem, env(...))` on all sides.
- `.service-list-card` (the List sheet) used only `100vh`: now also `100dvh`.

## Gaps filed (not fixed; each is in the guard's pending lists with its issue)

| # | Finding | Issue |
|---|---|---|
| 1 | Ten fixed elements ignore the notch and home bar: `.page-loading-bar`, `.song-markup-popover`, `.presentation-countdown`, `.quick-jump-indicator`, `.quick-jump-picker`, `.shortcuts-overlay`, `.gesture-peek`, `.analytics-consent-banner`, Present `.present-nav` and `.present-close` | #2308 |
| 2 | Seven `100vh` heights with no `100dvh`: three in `app.css` (the two header dropdown menus, `.song-markup-popover-box`), four in `admin.css` (`.admin-layout`, `.admin-sidebar`, `.auth-center-page`, `.editor-wrapper`) | #2309 |
| 3 | No `overscroll-behavior` on the page: pull down can reload or bounce the installed app | #2310 |
| 4 | No `touch-action: manipulation`: quick double tap can zoom on iOS | #2311 |
| 5 | No tap-highlight colour; buttons and bars can be selected or show the long-press menu | #2312 |
| 6 | No haptic feedback (`navigator.vibrate` never called) | #2313 |
| 7 | Checks no machine made (see below) | #2314 |

## NOT RUN

Real iPhone and Android installed-app checks; landscape phone; on-screen keyboard over the note
box; input font sizes under 16 px; focus return from every sheet; offline start of the installed
app (covered in code by `tests/test-offline-cache-policy.js`, not run on a device here); dark and
high-contrast look of the service screens. Tracked as #2314. The Playwright spec
`tests/browser/setlist-service.spec.js` was not run.

## Notes

- The guard is mutation-proven inside itself (15 mutations run on every execution).
- R4 and R6 allow-lists are keyed by selector and fail when an entry stops matching, so fixing a gap
  without removing its entry also fails the test.
- Admin pages (`manage/*`) are only covered by R4/R6 (their stylesheet); the standard is aimed at the public app.
