# D-061 · An earlier person's unsent changes are held 30 days, owner only; sign-out always asks when something is unsent

**Date:** 2026-12-26

**Question:** (A) When someone signs in on a shared Apple device while an earlier person's account still has changes that never reached the server, what happens to those changes? (B) When someone signs out with unsent changes, does the app always ask first?

**Answer:** (A) They are held out of sight for 30 days and shown only if that same person signs in again; then deleted. One sentence is added to the privacy page. (B) Always ask ("Try again / Sign out anyway") whenever something is unsent, whether or not the newer account sync is switched on.

**Rules out:** deleting them at once; a device-wide "Recently deleted" list they could be seen in by the next person; asking only where the newer sync is on.

**Where:** design `docs/plans/apple-accounts-simple-sync-2300.md` (open decisions A and B, build step S8); not built yet.

**Supersedes:** Nothing.

**Related:** D-060, D-036, D-049, rule #54.
