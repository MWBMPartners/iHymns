# D-187 · Find Duplicates ticks no song; the curator picks

**Date:** 2026-12-30

**Question:** On the Find Duplicates admin page, songs in a group arrived already ticked, ready to Link or Merge (Merge deletes songs). Fixes to the matching had not stopped it ticking different hymns together. How should it be fixed, and should the fix go to the live, beta and alpha sites now?

**Answer:** Tick nothing by default: the curator ticks what they mean to Link or Merge. The same small fix goes to the live, beta and alpha sites now, as three separate small changes.

**Rules out:** Any song arriving ticked on that page, whatever its score. Waiting for the matching to improve before changing the live site.

**Where:** `appWeb/public_html/manage/duplicate-songs.php`; checks `tests/test-duplicate-songs-picks.js` and `tests/php/test-duplicate-songs-page.php`. As built: Link and Merge each need at least two ticked songs, and for Merge the song being kept must be one of them (the builder's reading of "the curator ticks what they mean to Merge").

**Related:** #2441.
