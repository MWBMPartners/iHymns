# D-175 · The one serious lock fault left after the third review round is fixed and checked

**Date:** 2026-12-29

**Question:** The leak fixes had their third check, the limit set. One serious fault was left, older than that work: with content locking on and a special rule locking one song, the website song page still showed the words when opened by its share link. The fix is one line. How to finish?

**Answer:** Fix that line and check it.

**Rules out:** Leaving the fault for later. Opening a fourth general review round.

**Where:** Every place that took a song's id as typed now asks about the song's real id (the song page, the share picture, signed audio and the `content_access` request). Test: `tests/php/test-lock-check-failure.php`.

**Supersedes:** Nothing.

**Related:** #2419, D-176.
