# Native feel for the iHymns web app

Set up for the set-list service work (#2305, plan phase N1, decisions D-037 and D-038). The
owner's review asked that the web app **feel like an app on a phone**: someone leading a service
with one hand on a music stand must not meet a zoom, a bounce, a tiny button or a bar hidden under
the notch. This page says what that means, how to check each rule, and where the code lives.

`tests/test-native-feel.js` checks the rules a machine can check (numbers R1 to R12 below). The
rest is checked by eye, on a real phone, using the list at the end. The polish checklist
(`.claude/polish-checklist.md`) points here.

Each rule says **what**, **why**, **how to check**, and **where in iHymns**. A rule marked
*pending* is not met yet; the issue number is in `tests/test-native-feel.js` and the audit
(`docs/analysis/native-feel-audit-2026-12.md`).

## Machine-checked rules

**R1 Viewport.** The page says `width=device-width, initial-scale=1.0, viewport-fit=cover`, and
never turns pinch-zoom off or caps it below 5. *Why:* `viewport-fit=cover` is what makes the
notch and home-bar insets work at all; blocking zoom shuts out people with poor sight (the way to
stop *accidental* zoom is R8). *Check:* guard. *Where:* `appWeb/public_html/index.php`, the
`viewport` meta tag.

**R2 Installable, full screen.** `manifest.json` has `display: standalone` (with `standalone` in
`display_override`), `start_url`, `scope`, both colours, names, and a maskable icon of at least
192 px. *Why:* standalone removes the browser bar; a maskable icon stops Android putting the logo
in a white square. *Check:* guard. *Where:* `appWeb/public_html/manifest.json`. (The deploy step
rewrites the name keys by JSON key, see `tests/test-polish-guard.js` check 9.)

**R3 Home-screen tags.** `mobile-web-app-capable`, `apple-mobile-web-app-capable`, an
`apple-touch-icon`, the manifest link, and a `theme-color` for light and for dark. *Why:* iOS does
not read every manifest field; the two theme colours tint the status bar to match dark mode.
*Check:* guard. *Where:* `index.php`, the "PWA & MOBILE META TAGS" block.

**R4 Fixed bars respect the notch and home bar.** Every `position: fixed` rule that sits on a
screen edge uses `env(safe-area-inset-top|bottom|left|right)` in its offset or padding. *Why:*
without it a bar can sit under the notch, the rounded corners or the home indicator. *Check:*
guard (reads every fixed rule in `app.css` and `admin.css`; a selector split across a phone-only
block counts as one). *Where:* `.service-strip`, `.playlist-bar`, `.service-cue`,
`.setlist-end-screen` in `css/app.css` are the model. Nothing in the service / set-list family
may be allow-listed.

**R5 Fingertip size.** Every tappable class in the service and set-list family
(`.service-*`, `.setlist-end-*`, `.setlist-note-*`, `.playlist-bar-*`) is at least 44 px tall.
*Why:* Apple's guideline is 44 pt, WCAG 2.5.8 asks for 24 px as a floor; a leader tapping without
looking needs the bigger size. *Check:* guard (reads the class list from `app.css`; classes that
are not tapped are listed with a reason). *Where:* `css/app.css`; the Present-mode and editor
buttons are outside this guard and are looked at by eye.

**R6 Full height means `dvh`.** A height written with `100vh` also has a `100dvh` line after it.
*Why:* on phones `100vh` is the height with the browser toolbar hidden, so a sheet runs under the
toolbar. *Check:* guard. *Where:* `.app-main` is the model (`min-height: 100vh; min-height: 100dvh`).

**R7 No accidental bounce or pull-to-refresh (pending, #2310).** `html` or `body` sets
`overscroll-behavior`. *Why:* a pull down at the top of the installed app can reload the page and
lose the place. Sheets that scroll on their own keep `overscroll-behavior: contain` (as
`.lang-filter-scroll` does).

**R8 No double-tap zoom on controls.** Links, buttons and form controls set
`touch-action: manipulation` (#2311; checked by the guard). *Why:* a quick second tap on Next must not zoom. Never set it on the
lyric text; that stays pinch-zoomable.

**R9 No grey tap flash.** (#2312; checked by the guard.) `-webkit-tap-highlight-color` is set on links and
buttons, and the pressed look comes from `:active`. Chrome of the app (header, footer, bars) is
`user-select: none`; **text people read (lyrics are already protected, notes, titles in lists) may
still be selected where copying makes sense.**

**R10 Reduce motion.** One global `@media (prefers-reduced-motion: reduce)` block shortens every
animation and transition. *Why:* people who ask the phone for less motion get it everywhere,
including new animations, with no per-feature work. New animations may run only inside
`@media (prefers-reduced-motion: no-preference)` or rely on that block. *Check:* guard. *Where:*
`css/app.css`, the block that sets `animation-duration: 0.01ms !important` (also see the in-app
"reduce motion" setting, `body.reduce-motion`).

**R11 Focus ring.** A global `:focus-visible` ring exists. *Why:* keyboards, switches and pedals
need to see where they are. *Check:* guard. Never remove an outline without giving another one.

**R12 Haptic tick (pending, #2313).** A short `navigator.vibrate` on Next, Previous, end of list
and Start/End service, from the one set-list step route, behind a setting that starts on. *Why:*
the Apple app does it; a leader feels the song change without looking. iOS Safari has no web
vibration, so this is Android and installed PWAs only; the screen must never depend on it.

## Rules checked by eye or by other tests

- **Offline:** the installed app starts and the set list and saved songs open with no network.
  `tests/test-offline-cache-policy.js`, `tests/test-service-ready.js` ("Ready for Worship").
- **Standalone behaviour:** links stay inside the app window; no browser-only wording ("open in a
  new tab") on screens an installed app shows. Check in an installed copy.
- **Orientation:** the manifest says `any`; never lock it. Every service screen works in portrait
  and landscape, and a cue card's title scales (`clamp()`), see `.service-cue-title`.
- **Dark mode:** both themes and high contrast; use Bootstrap tokens, never fixed colours (the
  service CSS shows how).
- **Focus handling:** a sheet moves focus in, traps it, returns it on close, and closes on Escape
  (`service-mode.js`, `confirm-dialog.js`).
- **Momentum scrolling and scroll chaining:** a scrolling sheet uses `overflow-y: auto` and
  `overscroll-behavior: contain`.
- **Tap delay:** none, as long as R1 and R8 hold.
- **Form fields:** text inputs are at least 16 px on phones, otherwise iOS zooms in on focus.
- **Keyboard open:** a bar must not be hidden by the on-screen keyboard (`visualViewport`).
- **Torn-down overlays:** fixed pieces on `<body>` are removed first on every navigation (rule #32).
- **No inline script in a page fragment** (rule #30); **guards derive from the tree and are
  mutation-proven** (rule #34); **cross-file agreement uses a mechanism** (rule #35).

## Needs a real device (NOT RUN by any machine)

iPhone and Android, installed from the browser: the look at the notch and home bar; landscape;
the keyboard open on the note box; pull down at the top; double tap on Next; a long press on a
button; dark mode contrast; airplane-mode start. Tracked as #2314.

## Adding to this standard

A new rule gets a number, the four parts above, and either a check in
`tests/test-native-feel.js` (with a mutation) or a line in the "by eye" list. A gap that is not
fixed in the same change goes into the guard's `PENDING` list **with an issue**.
