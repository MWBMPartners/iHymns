# D-045 · TV "Continue" history, TV permissions, "sing the song" search

**Date:** 2026-12-24

**Question:** (1) On the Apple TV Home, should "Continue" show the account's personal history from every device, or only what was shown on this TV? (2) May the TV app's Apple permissions be changed and a Top Shelf extension added? (3) How good must "sing the song" search be before people get it?

**Answer:**
1. "Continue" shows **only what was shown on this TV by default**, and this is **configurable**: the TV has a "This is my own TV" switch that, when turned on, also shows the signed-in account's history from other devices. The default stays private because a church-hall TV is seen by the whole room.
2. **Yes to all:** add the Top Shelf extension and the permissions for Apple's TV sign-in sheet and the nearby-device picker. This changes how the TV app is signed and needs the owner's Apple Developer account at build time.
3. Offer sung-word search **marked "experimental"**, and only once the right song appears in the first three results at least 7 times in 10 in a quiet room.

**Rules out:** showing an account's personal history on a shared TV by default; shipping sung-word search that has not met the 7-in-10 measure; promising tune recognition.

**Where:** `docs/plans/apple-tv-programme.md` (phases H1, H2, S3, S4, V2); epic #2331.

**Supersedes:** Nothing.

**Related:** D-043, D-044.
