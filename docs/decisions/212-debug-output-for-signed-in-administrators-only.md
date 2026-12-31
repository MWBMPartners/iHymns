# D-212 · Debug output on the test sites is for signed-in administrators only

**Date:** 2026-12-30

**Question:** Who sees debug output (the technical error text) on the test sites?

**Answer:** Signed-in administrators only.

**Rules out:** Showing debug output to anyone who is not a signed-in administrator.

**Where:** `appWeb/public_html/includes/debug_mode.php`; `tests/php/test-debug-mode-admin-only.php`.

**Supersedes:** Nothing.

**Related:** D-206.
