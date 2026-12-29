# D-159 · The restore-year fault is fixed on the live site now

**Date:** 2026-12-29

**Question:** The live site turns "First published year" into 1 (or a blank into 0) on restore, duplicate and new-from-draft. Fix it now?

**Answer:** Yes, fix it on the live site, unless it already works on `alpha` (checked: it does not; `alpha` has the same fault).

**Rules out:** Waiting for the normal promotion of builds.

**Where:** PR #2442 into `main` (the year only); the fuller fix is on the working branch.

**Supersedes:** Nothing.

**Related:** #2441.
