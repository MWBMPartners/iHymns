# D-176 · While content locking is on, a failed lock check hides the words

**Date:** 2026-12-29

**Question:** If the database check for a song's lock rules itself fails (a rare error), the song page and the song data showed the words; search hid them. What should happen when content locking is switched on?

**Answer:** Hide the words.

**Rules out:** Showing words, handing out files or saving offline copies when the check could not be made, while locking is on. It changes nothing while locking is off. A rules table that was never created still means "no rules", not a failure.

**Where:** `appWeb/public_html/includes/access_check_failure.php` and its callers (song page, song data, random song, audio, offline and whole-book downloads, previews, search, share picture). A failed check never tells a device to delete a copy it already saved. Test: `tests/php/test-lock-check-failure.php`.

**Supersedes:** Nothing (it replaces the "a fault must not block a song" habit for this one case only).

**Related:** #2419, D-132, D-175.
