# D-144 · Close the gaps in Song Editor v2, then retire v1 in its own later change

**Date:** 2026-12-29

**Question:** Can Song Editor v1 be safely deleted, and is v2 complete?

**Answer:** Not yet. An audit of the code (issue #1601) found one blocking gap (v1 is the only screen that adds, edits or removes whole-song translation links) and five items to fix first (restoring an old version saved by v1 can skip fields and clear the running order; v2's import size limit of 25 MB against v1's 100 MB; `.rtf` Proclaim import missing from v2's file picker; no one-song iHymns JSON export; no whole-book/EasyWorship export button). The owner chose to close these gaps first. Then v2 runs on all sites, server logs are checked for use of v1 (`?legacy=1`, `/manage/editor/api`), and v1 is retired in its own change, which the owner approves before it is made. The address `/manage/editor/` stays as a redirect.

**Rules out:** Deleting v1 before the translation-links panel exists in v2; deleting v1 in the same change as the gap work; removing the `/manage/editor/` address.

**Where:** Not built. Tracked on #1601.

**Supersedes:** Nothing.

**Related:** #1601, rules #33, #34.

**Superseded in part by:** D-173.
