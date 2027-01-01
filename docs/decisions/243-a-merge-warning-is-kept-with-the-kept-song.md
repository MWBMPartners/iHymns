# D-243 · What a merge must remember is recorded with the kept song

**Date:** 2027-01-01

**Question:** After a merge, words sent automatically for the removed copy must not replace the kept song's different words. The warning was stored under the removed copy's song number, which can change when a songbook is renamed, and the protection was then lost. How should this be fixed?

**Answer:** Record it with the kept song, so renaming, moving or permanently deleting the hidden copy cannot lose it.

**Rules out:** Patching every place that changes song numbers. Refusing all automatic changes after a merge unless they name the kept song.

**Where:** #2508; `docs/plans/non-deleting-merge-2508.md`.

**Supersedes:** Nothing.

**Related:** D-238.
