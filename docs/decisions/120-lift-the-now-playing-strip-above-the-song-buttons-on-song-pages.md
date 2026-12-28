# D-120 · The now-playing strip is lifted above the song buttons on song pages

**Date:** 2026-12-28

**Question:** On iPhone the now-playing strip is drawn over the song's bottom buttons, and on iPad over the bottom bar. The system draws the song buttons at the very bottom and ignores the space the strip reserves. How should it be fixed?

**Answer:** On a song page only, lift the strip so it sits just above the song buttons. Both stay visible and tappable. Every other page is unchanged.

**Rules out:** Hiding the strip while a song is open; leaving the overlap.

**Where:** Apple song screen and `BottomStatusHost` (#2403).

**Supersedes:** Nothing.

**Related:** D-118.
