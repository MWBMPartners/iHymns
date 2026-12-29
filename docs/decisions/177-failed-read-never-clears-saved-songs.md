# D-177 · A failed licence check never clears songs saved on a device

**Date:** 2026-12-29

**Question:** The third check of the content-lock fixes left two serious faults. No words leaked, but both could delete songs saved on a device when a licence lookup in the database failed: for someone following a live church service, and for a licensed member of a site or store app that also shows only public-domain songs. Fix them?

**Answer:** Fix both, and check just those changes.

**Rules out:** Telling a device its reading rights shrank, or that a saved song is unavailable, when a database read behind that answer failed. It never widens which words are shown.

**Where:** `appWeb/public_html/includes/service_mode.php`, `appWeb/public_html/includes/pd_scope.php` (`pdScopeContentScopeField()`), `appWeb/public_html/api.php` (`app_status`, `auth_me`), and the service title list in the Apple app. Test: `tests/php/test-lock-check-failure.php`.

**Supersedes:** Nothing.

**Related:** D-175, D-176, #2419, #2280.
