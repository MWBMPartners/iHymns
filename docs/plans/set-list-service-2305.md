# Set lists in a service: build plan (#2305, decision D-037)

Written 2026-12-22 by an Opus planning agent from the real code. Tier: Sonnet builds each phase; Opus reviews.

## Facts checked in the code

1. Swipe and arrow keys follow the songbook, not the set (`gestures.js`, `app.js` `navigateSongDirection()`; `setlist.js` `_bindPlaylistKeys()` adds a second arrow listener, so one key press can navigate twice).
2. Two Previous/Next sets show at once: `#setlist-song-nav` and song.php's `.song-navigation`.
3. Touch targets are small (`btn-sm`, about 31px; the exit "x" is tiny; labels cut to 12 or 6 characters).
4. Present stops at the last slide (`present-mode.js` `next()`); it closes on every navigation.
5. No keep-awake on Apple (no `isIdleTimerDisabled` or `beginActivity` under appApple/).

Also found: the playback order is a one-time snapshot in sessionStorage; position is found by song id (a repeated song jumps to its first copy); the web wake lock lets go between songs; song.php is a shared-cache fragment so hiding its links must be client-side CSS; followers get only `currentSongId` and `pd_scope.php` check R6 relies on a poll never naming a song; cue cards need no new table (they are `tblUserSetlists.SlotsJson` slots); leader notes in SongsJson would be wiped by Apple's fixed `SetlistSongEntry` on its next sync (do A1 first); Apple already has `SongPagerView`, Live Activity, Watch, intents and Handoff to extend.

## One design rule for every phase

A pure, DOM-free module `js/modules/service-run.js`: build the running order (songs plus cue cards), find the place by position plus which copy of a song it is (never by song id alone, rule #51), step previous/next/end, and reconcile live edits. Node tests import the real module. Replace the copy-the-functions test `test-setlist-playback.js`.

## Phases

| Phase | What | Tier / size | Depends on |
|---|---|---|---|
| W1a | One direction route for swipe and keys (set first, songbook as fallback); delete `_bindPlaylistKeys`; hide `.song-navigation` while the bar shows; tree-derived funnel test and browser spec | Sonnet M | none |
| W1b | Re-read the order live and keep the person on their song with a toast; end-of-list screen (fixed overlay, rule #32); 44px targets and two-line titles; wake lock held for the whole service | Sonnet M | W1a, Q1 |
| W2a | Service mode screen: Start service, top strip, big Previous/Next with titles, List button, "Back to service" strip, End service confirm, Resume until midnight; new storage key joins sign-out clearing (rule #54) | Sonnet L | W1b |
| W2b | Two-level controls: pedal and keys scroll a screenful; end of song says "press again" | Sonnet M | W2a, Q4 |
| W3 | Present carries on: "Next: X" title slide, then re-opens Present on the next song | Sonnet M | W2a |
| W4 | Cue cards from plan slots, counted in "N of M" | Sonnet M | W2a, Q3, Q5 |
| W5 | Followers, server side: `run` block in `serviceMode_cleanState`; next title only after the public-domain and licence check; keep the `Channel` filter | Sonnet M (PHP) | Q2 |
| W6 | Followers, screens: "Song 3 of 7 · Next"; order sheet; leader's "Show the order" switch (default on) | Sonnet M | W5 |
| W7 | "Ready for Worship" offline check | Sonnet S | W2a |
| W8 | Leader's private notes per song; stripped from share copies; in own export | Sonnet M | Apple A1 first |
| W9 | Whole service on one page through the single print renderer (rule #39) | Sonnet S | W2a |
| N1 | Written native-feel standard for web plus audit and machine checks | Sonnet M | none |
| A1 | Apple: notes and plan round-trip untouched; keep-awake during a service | Sonnet S | none |
| A2 | Apple paging: finger-following pages, "3 of 7 · Next", bottom toolbar, haptics, "Swipe to change song" setting | Sonnet L | A1, Q6 |
| A3-A7 | Live Activity, Watch, Siri/Shortcuts/Action button/Pencil, Handoff, native-feel standard and audit | Sonnet | A2 |
| D1 | Android port of the core | later | #2293, D-028 |

Docs touched across phases: help/setlists.md, help/live-follow.md, the two wiki pages, WHATS-NEW.md, docs/HANDOFF.md, rules #26 and #32, and a new rule for the single direction route.

## Open questions (answers recorded as a new decision)

Q1 edits made on another device during a service; Q2 a follower whose app may not show the next song; Q3 songs not placed in any plan step; Q4 pedals; Q5 what the projector shows for a cue card; Q6 Apple "Swipe to change song" starting value.

## Status of the web phases (2026-12-22, added at close-out; the plan above is unchanged)

Each line says where the phase landed. Browser (Playwright) specs, real devices and second-AI review are NOT RUN for every phase; see issue #2305.

- W1a: landed in `b1903def` (replayed after the #2096 history rewrite; the old `80241e31` no longer exists).
- W1b: landed in `2ce7b310`.
- W2a: landed in `a169b581`.
- W2b: landed in `59830598`.
- W3: landed in `1700d09d`.
- W4: landed in `be2dd208`.
- W5: landed in `7075f0d2`.
- W6: landed in `41291c64`.
- W7: landed in `e142e455`.
- W8: landed in `73c0be42` (web side; Apple A1 round-trip is in `b1903def`).
- W9: landed in the commit titled "feat(setlist): service polish and plan close-out (#2305)" (the one after `73c0be42`).
- A2: landed in the commit titled "feat(apple): set-list paging and keep-awake wiring (#2305)" (Apple side; built for all five Apple simulators, not run on a device).
- N1: landed in the commit titled "docs(web): native-feel standard, guard and audit (#2305)" (standard `docs/standards/native-feel-web.md`, guard `tests/test-native-feel.js`, audit `docs/analysis/native-feel-audit-2026-12.md`; gaps are epic #2307, not fixed).
- A3 (first item of A3-A7, the Live Activity / Dynamic Island service line): landed in the commit titled "feat(apple): Live Activity shows the service position and next song (#2305)". Card only: the card's own Previous/Next buttons still move by section, and a server push clears the line until the next page turn. No project-file change.
- A4 (second item of A3-A7, Apple Watch): landed in the commit titled "feat(apple): Watch shows and drives the service (#2305)". The service line, big Previous/Next and Digital Crown ride the existing watch link (version 1, additive); no project-file change. Real Watch, pairing and Crown feel NOT RUN.
- A5 (third item of A3-A7, outside-app controls): landed in the commit titled "feat(apple): Siri, Shortcuts and keyboard controls for a service (#2305)". Next / Previous / What is next / Resume as App Intents plus Pencil double-tap and squeeze and ← → on the service bar, all through the pager's one step; no project-file change. Real Siri, Action button, Pencil and keyboard NOT RUN.
- A6 (fourth item of A3-A7, Handoff): landed in the commit titled "feat(apple): Handoff continues a service on another device (#2305)". Code, tests and guard are in; it is NOT YET LIVE because another device is only offered the activity once `NSUserActivityTypes` in `appApple/Apps/iHymns/Generated/Info.plist` lists `app.ihymns.service` (a project-file edit, waiting on the owner). Two real devices NOT RUN.
- A7 (last item of A3-A7, Apple native-feel standard and audit): landed in the commit titled "docs(apple): native-feel standard, guard and audit (#2305)". `docs/standards/native-feel-apple.md`, guard `tests/test-native-feel-apple.js`, audit `docs/analysis/native-feel-apple-audit-2026-12.md`, epic #2320 (#2321 to #2330). Two small fixes the guard demanded (Reduce Motion in the pager, TV notice colour). Device checks NOT RUN.
- D1: not started.
