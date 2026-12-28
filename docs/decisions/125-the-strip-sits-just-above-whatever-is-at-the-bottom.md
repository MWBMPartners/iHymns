# D-125 · The now-playing strip sits just above whatever is at the bottom (tab bar, song buttons, set-list bar)

**Date:** 2026-12-28

**Question:** On iPhone the now-playing strip was drawn over the tab bar on ordinary pages, and over Previous, List and Next while a set list was open. D-120 only lifted it above the song buttons. What should it do?

**Answer:** The owner chose to lift the strip above the tab bar on ordinary pages, and to fix the set-list bar the same way. One rule now covers all of it: the strip sits just above whatever is at the bottom of the page. On a song page that is the song's own buttons (about 50 points) plus the set-list bar when one is open (measured); on every other page it is the tab bar (measured, so it is right on every phone). Where the tabs are not at the bottom (iPad, an open iPhone Duo) nothing extra is added. This extends D-120.

**Rules out:** Guessing the tab bar's height; leaving the strip over the tab bar; hiding the strip on ordinary pages.

**Where:** `AppNavigationState.bottomLift`, `BottomStatusHost`, `SongPageRegistration` (`registersBottomBar`), `SongPagerView` (#2403). Guard: `tests/test-apple-song-screen-round2.js`.

**Supersedes:** Nothing.

**Related:** D-118, D-120, D-124, #2403.
