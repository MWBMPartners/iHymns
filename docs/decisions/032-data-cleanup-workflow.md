# D-032 · Data cleanup of old auto-save junk

**Date:** 2026-12-22

**Question:** How do we find and fix junk records made by the old frequent auto-save?

**Answer:** A new page `/manage/data-cleanup`, counted in the Needs-attention panel. It suggests a fix per item and the admin approves each (select-many, type-to-confirm for big batches). Checks: half-typed registry names and unused rows; songs with blank or placeholder title, no lyrics or no songbook; revision bursts and duplicated child rows; spelling variants. Removed records are quarantined (hidden, restorable) for 30 days, then an admin removes them for good; the fix log is kept for ever.

**Rules out:** Automatic fixes; deleting without a quarantine; mixing this into the data-health page.

**Where:** #2295.

**Supersedes:** Nothing.
