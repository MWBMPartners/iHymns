# D-047 · Apple TV animated colour backdrops

**Date:** 2026-12-24

**Question:** Should the Apple TV app offer slowly moving, shaded colour backdrops behind the lyrics (for unbranded use), and how should they be switched on, how lively should they be, and when should they be built?

**Answer:**
1. **Yes, as an option.** Extra choices in the phone's backdrop menu plus an "Animated backdrops" switch in the TV's Settings, **off by default**. Reduce Motion always gives a still image.
2. **Very slow and calm by default, and configurable.** The speed may follow the song's tempo where the song has one (`tblSongKeys.Tempo`, which can be empty; how many songs have it is not yet measured).
3. **Random colour changes and configurable colours** are both offered.
4. **Built after the brand redesign** (#2298) so the palette matches; the engine and its readability tests do not have to wait.

**Rules out:** turning it on automatically by guessing the TV model; any animation that cannot meet 7:1 contrast against the lyrics on every frame; using it with a church's logo or brand until the brand redesign sets the palette.

**Where:** issue #2357 (epic #2331); builds on L2 (#2338, `ProjectionBackdrop`).

**Supersedes:** Nothing.

**Related:** D-043, D-031.
