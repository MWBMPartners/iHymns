# D-198 · Approving an imported correction on a confirmed public-domain song warns, and keeps it confirmed

**Date:** 2026-12-30

**Question:** Some songs carry a "confirmed public domain" stamp: a person has checked the words are free to show to anyone, including in the store apps. A book import can propose corrected words for such a song, and an admin approves them. Should approving remove the stamp until someone confirms the new words?

**Answer:** Warn, and stay confirmed, the same as when words are edited by hand today. The review list's answers say the song is confirmed so that a screen can warn.

**Rules out:** Removing the stamp on approval; asking each time whether to keep it; approving with no way to warn.

**Where:** `appWeb/public_html/includes/lyrics_review_queue.php` (`pdConfirmed` in the get and approve answers). No screen uses it yet. The same rule for copied details is D-194.

**Supersedes:** Nothing.

**Related:** #1766, D-018, D-019, D-185, D-194.
