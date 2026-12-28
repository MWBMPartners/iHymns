# D-130 · A large iPhone turned sideways puts the song buttons in the top bar

**Date:** 2026-12-28

**Question:** On a large iPhone turned sideways the tab bar stays on screen (the screen counts as wide), so the song's bottom buttons sat underneath it and could not be tapped ("Aa" opened Favourites). The Back button needs the top bar, so hiding the tab bar was not an option. Where should the buttons go?

**Answer:** The owner chose to fix all three faults found in the fourth check. When the screen is wide and short, the song and Compare buttons go to the top bar. Everywhere else they stay at the bottom. The now-playing strip sits above the larger of the tab bar and the song buttons (plus a set-list bar), and is never lifted past 120 points so it cannot reach the top bar at large text sizes. Ordinary pages leave room at their end so the last row can be scrolled clear of the strip, and the set-list Undo button sits above the strip. Going Back from a song no longer makes a closed phone forget the songbook.

**Rules out:** Hiding the tab bar on a wide phone; leaving the buttons under the tab bar; lifting the strip without a limit.

**Where:** `SongButtonPlan.usesBottomBar`, `SongDetailToolbarContent`, `SongComparisonView`, `AppNavigationState.bottomLift`, `AdaptiveTabShell`, `SetlistsView`, `compactColumnBinding` (#2403). Guard: `tests/test-apple-song-screen-round5.js`.

**Supersedes:** Nothing.

**Related:** D-118, D-120, D-124, D-125, #2403.

**Superseded in part by:** D-134 (the 120-point cap)
