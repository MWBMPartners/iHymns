# D-060 · Simplify the Apple account sync design instead of patching it further

**Date:** 2026-12-26

**Question:** Six review rounds by two tools kept finding new gaps in the automatic "combine what is on this device with what is in the account" logic. Keep patching, or replace it with a simpler rule set?

**Answer:** Replace it with a simpler design with far less hidden state. An Opus planner drafts it first (`docs/plans/apple-accounts-simple-sync-2300.md`), a builder then replaces the code, and Codex reviews the smaller result.

**Rules out:** Further patch rounds on the current merge logic; calling the current Apple set-list and favourites sync verified; shipping it beyond internal testing before the replacement is reviewed.

**Where:** #2300; plan file above; the replacement code is not built yet.

**Supersedes:** Nothing.

**Related:** D-059 (second-tool review), D-035 to D-049 (accounts decisions).
