# D-213 · Only the setup page creates the first account

**Date:** 2026-12-30

**Question:** May public sign-up create the first account on a site?

**Answer:** No. Public sign-up never creates the first account; only the setup page does.

**Rules out:** Any sign-up or sign-in route creating the first account, or giving the top administrator role to whoever arrives first.

**Where:** `appWeb/public_html/api.php` (sign-up and Apple sign-in), `appWeb/public_html/manage/includes/auth.php` (email sign-in); `tests/php/test-setup-first-install.php`.

**Supersedes:** Nothing.

**Related:** D-206.
