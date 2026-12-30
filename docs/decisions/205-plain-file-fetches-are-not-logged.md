# D-205 · Fetching plain files is not recorded in the activity log

**Date:** 2026-12-30

**Question:** Are pictures, scripts and style files sent by the web server recorded?

**Answer:** No. They stay in the host's access log. Pages, API calls, song files, profile pictures, logos and QR codes are recorded.

**Rules out:** Passing every plain file through our own code to log it.

**Where:** Plan `docs/plans/activity-log-everything-2497.md`, #2497.

**Supersedes:** Nothing.

**Related:** D-203.
