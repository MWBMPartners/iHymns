# D-191 · A separate song made from sent-in lyrics is public, marked unverified

**Date:** 2026-12-30

**Question:** When sent-in lyrics do not match the song with the same title, a separate, unchecked song is made (D-190). Such a song is visible to visitors at once, as songs sent with a brand-new title already are. Is that all right?

**Answer:** Yes. It is public and marked unverified, like other sent-in songs.

**Rules out:** Holding such a song hidden until somebody approves it; using deletion as a holding state.

**Where:** `appWeb/public_html/includes/lyrics_ingest.php` (`lyricsIngest_createSong` sets it unverified).

**Supersedes:** Nothing.

**Related:** #2461, D-190.
