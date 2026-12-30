# D-195 · Joining two imported songs always lists the title

**Date:** 2026-12-30

**Question:** When two songs in the book import inbox are joined, should the computer guess whether the later half's title was really a sung line, and put it back into the words?

**Answer:** No. Always list the title as left out, for a person to judge.

**Rules out:** Guessing by comparing or counting lines. For now it also rules out recording the exact line that was taken for a title at the time of reading, and removing joining.

**Where:** `_importJoinDrafts()` in `appWeb/public_html/includes/import_inbox_split.php`; plan `docs/plans/book-import-inbox-1766.md` section 4.7.

**Supersedes:** Nothing.

**Related:** #1766, D-172.
