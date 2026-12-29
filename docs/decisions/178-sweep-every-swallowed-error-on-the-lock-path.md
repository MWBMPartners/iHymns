# D-178 · Every swallowed database error on the lock path is dealt with at once

**Date:** 2026-12-29

**Question:** The check of the saved-song fixes found one more place of the same kind: a failed lookup of the administrator's licence types could still get a member's saved songs cleared. The faults kept coming back because many places quietly ignore database errors. How should this be finished?

**Answer:** Sweep them all at once.

**Rules out:** A `catch` on the path that decides whether words are shown, or a saved copy removed, that neither notes the failure nor says why ignoring it is safe. It does not change which words are shown when the database is working.

**Where:** `appWeb/public_html/includes/access_check_failure.php` and the `catch` blocks on that path. Test: `tests/php/test-lock-check-catches.php` (walks the code from the tree) and `tests/php/test-lock-check-failure.php`.

**Supersedes:** Nothing.

**Related:** D-176, D-177, #2419, #2280.
