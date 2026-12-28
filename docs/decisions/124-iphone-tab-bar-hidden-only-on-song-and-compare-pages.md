# D-124 · On iPhone the tab bar is hidden only on song pages and Compare; it comes back on pages opened from a song

**Date:** 2026-12-28

**Question:** D-118 hides the iPhone tab bar while a song is open. What about a page opened from a song (a writer's or composer's page, a related songbook)? And what about the page that compares two songs, which has its own bottom buttons?

**Answer:** This is the builder's reading of the owner's principles (flexible, sensible, nothing hidden without a reason), NOT an owner answer. The tab bar is hidden only on pages that draw their own bottom buttons: the song page and Compare. A page opened from a song (a person's page, for example) shows the tab bar again, because nothing is hidden underneath it. The shell makes the call from one list of open song pages (one entry per page), so it also holds for a song reopened after the app was closed. The owner can overrule this.

**Rules out:** Hiding the tab bar on every page opened from a song; hiding it only inside the song page's own code (which missed a song reopened after the app was closed).

**Where:** `AdaptiveTabShell` (`toolbarVisibility` on each tab), `AppNavigationState.songPages`, `SongPageRegistration`, `SongDetailView`, `SongComparisonView` (#2403). Guard: `tests/test-apple-song-screen-round2.js`.

**Supersedes:** Nothing.

**Related:** D-118 (unchanged), D-120, #2403.
