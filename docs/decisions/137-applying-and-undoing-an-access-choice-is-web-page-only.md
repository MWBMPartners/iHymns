# D-137 · Applying and undoing a ready-made access choice is web page only

**Date:** 2026-12-28

**Question:** The ready-made access choices (Open, Public domain for visitors, Licensed and by level) can be applied by a program (the API) as well as on the web page. Your rule says the switches that turn content protection on or off stay web-only. Should applying and undoing a choice be open to apps and scripts?

**Answer:** No. Applying and undoing a choice can only be done by an admin on the web page, with its typed ENFORCE confirmation. Viewing the choices and previewing may stay available to apps.

**Rules out:** Any API action that applies or undoes an access choice; a script or native app changing live protection.

**Where:** Web page `manage/access` (Overview tab); API twins `access_preset_apply` and `access_preset_undo` are to be removed and mapped web-only in `tests/php/test-manage-action-api-coverage.php` (#2419).

**Supersedes:** Nothing.

**Related:** D-132, rule #48 (gating switches stay web-only), #2419.
