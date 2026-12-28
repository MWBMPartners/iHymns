# D-119 · A copied sign-in cookie also counts as recently used when the real person types their password

**Date:** 2026-12-28

**Question:** When a person types their admin password, the sign-in they already have is kept and marked as used in the admin area (so the public app is not signed out). If somebody had stolen a copy of that same sign-in cookie, their copy shares the same sign-in and so also counts as recently used. Do we accept that?

**Answer:** Yes. The password proves who the person is; the sign-in is one shared record, and it cannot tell two holders of the same cookie apart. Giving the person a brand-new sign-in instead would sign the public app out every time they type their password (the problem round 3 fixed). A stolen cookie is still ended by "sign out everywhere", a password change, or the sign-in running out.

**Rules out:** Ending the old sign-in on every password entry; telling holders of one cookie apart.

**Where:** `adminReuseOwnLiveSignIn()` in `appWeb/public_html/manage/includes/auth.php` (comment names this record). Final re-check item 4 of #2408.

**Supersedes:** Nothing.

**Related:** D-105, D-106, #2395, #2408.
