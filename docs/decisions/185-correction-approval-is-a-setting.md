# D-185 · Who may approve an imported correction is a site setting

**Date:** 2026-12-30

**Question:** A correction found by book import, to a song already in a songbook, waits in a review list. Who may approve it?

**Answer:** It is a site-wide setting on the Configuration page that only a Global Admin can change. The choices are "one administrator, who may be the sender" (the default) and "a second administrator, never the sender". Both the sending and the approving are recorded. If the setting cannot be read, or holds anything else, it behaves as "a second administrator". Only System Admins and Global Admins approve.

**Rules out:** A fixed rule either way; a different setting per songbook or per person; treating an unreadable setting as the looser choice; a page or API that skips the check.

**Where:** `docs/plans/book-import-inbox-1766.md` section 4.8, built in its step 3g (not yet built).

**Supersedes:** D-184.

**Related:** #1766, D-172.
