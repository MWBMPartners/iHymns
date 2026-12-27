# D-063 · One more second-tool review round for the Apple account sync

**Date:** 2026-12-27

**Question:** After three Codex review rounds of the new Apple account sync, round 3 still found two serious problems (a failed read of unsent items at sign-out could still discard queued deletes and settings; the 10-second Undo for a deleted set list checked the owner too early). Stop, or continue?

**Answer:** Fix just those two, then run one more Codex check of only those two fixes (round 4). The owner chose "Fix these two, one more check". If round 4 still finds serious problems, stop and ask again.

**Rules out:** Skipping the re-check; widening the scope beyond the two named problems.

**Where:** #2300 (Apple accounts).

**Supersedes:** Nothing.

**Related:** D-059, D-060.
