# D-145 · ProPresenter comes next, and the public site gets an export-only fix

**Date:** 2026-12-29

**Question:** Where does the ProPresenter work sit in the queue, and how does the fix for empty slides reach the public site?

**Answer:** ProPresenter export and import is next, ahead of the other queued items. The public site (branch `main`) gets an export-only fix: a new branch made from `main` carrying just the ProPresenter export files, tested, then one pull request into `main`. This allows a second working branch for that fix. Merging the pull request is approved separately.

**Rules out:** Promoting all of `beta` to `main` to deliver this fix; adding other changes to the fix branch; merging without a further yes.

**Where:** Branch `hotfix/pp7-export-main` (being built). Full review against the original requests in progress (#2296).

**Supersedes:** Nothing.

**Related:** #2296, D-029.
