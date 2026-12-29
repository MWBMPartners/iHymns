# D-161 · The restore-year fix goes to alpha and beta now

**Date:** 2026-12-29

**Question:** Alpha and beta still have the year fault and share the database with the live site. How should they get the fix?

**Answer:** One small pull request into `alpha` and one into `beta`, holding only the fix, each merged once its checks pass.

**Rules out:** Waiting for the working branch to be merged; fixing alpha only.

**Where:** `hotfix/restore-fixes-alpha` and `hotfix/restore-fixes-beta`.

**Supersedes:** Nothing.

**Related:** D-159, D-162, #2441.
