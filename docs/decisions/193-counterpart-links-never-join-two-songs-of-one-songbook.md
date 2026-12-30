# D-193 · Two songs of one songbook are never linked as counterparts

**Date:** 2026-12-30

**Question:** "Link as counterparts" means the same hymn in different songbooks, and the song page then says "Also appears in…". The button also worked for two songs in the same songbook, which names the book you are already in and hides the pair from Find Duplicates. Should same-songbook linking be refused?

**Answer:** Refuse it.

**Rules out:** Any new link that brings two songs of one songbook into one counterpart group: by hand on any screen or the API, by joining two groups, by "Auto-link by shared ID", or by a merge carrying a link over. Links made before this decision are left as they are.

**Where:** `appWeb/public_html/includes/song_link_admin.php` (`songLinkSameBookRefusal()`), `includes/tools/auto-link-hard-id-counterparts.php`, `includes/duplicate_song_admin.php` (merge), `manage/duplicate-songs.php` (only Merge or Dismiss offered for such picks).

**Supersedes:** Nothing.

**Related:** #2441, D-187, D-188.
