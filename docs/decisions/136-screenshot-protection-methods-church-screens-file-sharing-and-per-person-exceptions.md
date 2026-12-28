# D-136 · How far screenshot protection goes, church screens, file sharing and per-person exceptions

**Date:** 2026-12-28

**Question:** After the plan for screenshot protection (docs/plans/screenshot-protection-2418.md): how far should Apple apps go, which wins when a device cannot tell a church screen from a recording, should sharing of copyrighted sheet music files be stopped, and can an exception go to one person without a group?

**Answer:**
1. Apple apps use official methods only. The documented picture layer is tested first on real devices; if it does not stop screenshots, recordings are still blocked and a reminder shows after a screenshot. No password-box trick.
2. A church screen wins on iPhone and iPad (mirroring and projecting are not blocked). On Android, where the device cannot tell them apart, the block stays on; leaders use iHymns' own "Show on TV" (still to be built). This narrows D-127 on Android.
3. In the apps, sharing of copyrighted sheet music files is stopped, except for people with the exception. Website printing and export are left alone.
4. An exception may also go directly to one person, with a required end date, as well as through groups.

**Rules out:** The secure-text-field trick; blocking church mirroring on iPhone/iPad; a person-level exception with no end date.

**Where:** Not built yet (#2418). Plan: docs/plans/screenshot-protection-2418.md. Note: a person-level exception does not end when a group is left, so the end date is required (differs from the group rule in D-131).

**Supersedes:** Nothing.

**Related:** D-127, D-129, D-131, #2418.
