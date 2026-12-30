# D-203 · Every action and API call is recorded in the activity log

**Date:** 2026-12-30

**Question:** Owner's instruction, unprompted.

**Answer:** All activity in iHymns, including API calls, is recorded in the `tblActivityLog` database table, whether it succeeded or failed, and the two are told apart.

**Rules out:** An action or API call that leaves no record. A failure that reads the same as a success.

**Where:** Not built yet. #2497.

**Supersedes:** Nothing.

**Related:** D-116, D-117, D-126 (how long log data is kept and cleaned).
