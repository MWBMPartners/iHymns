# D-218 · Old unencrypted backups are encrypted, checked, then deleted

**Date:** 2026-12-31

**Question:** What happens to the unencrypted backup files already on the server?

**Answer:** An encrypted copy of each is made and checked to match, then the unencrypted one is deleted. The exact list is shown before anything is deleted.

**Rules out:** Leaving unencrypted files to expire; deleting without a checked copy or without the list.

**Where:** `docs/plans/backup-encryption-2521.md`. Not built yet.

**Supersedes:** The note in the backup and restore plan (#2375) that older files are not converted or deleted.

**Related:** #2521, D-214.
