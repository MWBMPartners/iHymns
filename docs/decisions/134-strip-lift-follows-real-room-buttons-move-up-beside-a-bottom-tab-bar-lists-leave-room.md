# D-134 · The strip's lift follows the real room; song buttons move up beside a bottom tab bar; a list beside a song leaves room

**Date:** 2026-12-28

**Question:** The fifth check of the iPhone song screen found three more faults: the fixed 120-point limit on how high the now-playing strip is lifted made it cover the top of the set-list bar (and Previous and List at large text); an open iPhone Duo held tall still had the tab bar over the song buttons; and a list beside an open song could not be scrolled clear of the strip.

**Answer:** The owner chose to fix all three and run one more narrow check. (1) The fixed 120-point limit is removed. The strip is lifted by what is really under it, but never higher than the screen's measured height, less 80 points kept for the top bar, less the strip's own height. (2) The song and Compare buttons also go to the top bar when the screen is wide and a tab bar of at least 20 points is drawn at the bottom (an open Duo held tall), not only when it is wide and short. (3) A list beside an open song leaves room at its end equal to the strip's height plus how far the strip is lifted above the tab bar.

**Rules out:** A fixed lift limit; buttons under a bottom tab bar; a list whose last row stays under the strip.

**Where:** `AppNavigationState.liftRoom`, `.shellHeight`, `.tabBarAtBottom`, `.listColumnBottomMargin`, `SongButtonPlan.usesBottomBar`, `SongDetailToolbarContent`, `SongDetailView`, `SongComparisonView`, `AdaptiveTabShell` (#2403). Guards: `tests/test-apple-song-screen-round5.js`, `BottomLiftTests`, the song-screen UI tests.

**Supersedes:** Nothing.

**Related:** D-130, D-125, #2403.
