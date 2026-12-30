# D-200 · The restore repair goes to the live sites on its own, once built and checked

**Date:** 2026-12-30

**Question:** Restoring a database backup currently empties the database on the sites, and has a security weakness. Should the repair go to the live sites (main, beta and alpha) on its own, once built and independently checked?

**Answer:** Yes, fix live too.

**Rules out:** Waiting for the normal promotion of the working branch.

**Where:** `docs/plans/backup-restore-2375.md`. The pull requests are opened after the independent check.

**Supersedes:** Nothing.

**Related:** #2375, D-159, D-161, D-167.
