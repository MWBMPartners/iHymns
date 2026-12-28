# D-126 · The log clean-up decides what is an email or a set-list secret in PHP; no database pattern reads text a visitor can type

**Date:** 2026-12-28

**Question:** The fifth check of the log clean-up (#2401) found that on MySQL 8 one log line with an at-sign and about 160,000 letters (a church admin can type that into the add-a-member box) could still stop every real run, while the dry run looked clean. How should it be fixed?

**Answer:** The owner chose "fix it, but also do the email detection checks in PHP first". The database now only does cheap tests (age, "holds an at-sign", "holds the word setlist", "has this key"). PHP decides, row by row, with a finder whose time grows only with the length of the text. The dry run takes the same decisions through the same functions, so its counts match a real run. A text over 100,000 bytes that holds an at-sign is removed whole instead of scanned. The set-list path pass moved to PHP too, because MySQL 8 also failed on it (stack overflow on a long run of slashes). The account step, the song-line step and the set-list step are all decided this way.

**Rules out:** Any database pattern (`REGEXP`) over a Details, EntityId, path or Referer value; a dry run that uses a different decision from the real run; scanning a very long text for an email.

**Where:** `activityLogRetentionEmailSpans()`, `_activityLogRetentionAccountPass()`, `_activityLogRetentionSetlistPass()` in `appWeb/public_html/includes/activity_log_retention.php` (#2401). Guard: `tests/php/test-activity-log-retention-slow.php` (source check that no `REGEXP` remains; real rows on MariaDB, MySQL 8.0 and 8.4).

**Supersedes:** Nothing (extends D-116).

**Related:** D-116, D-117, #2401, #2414.
