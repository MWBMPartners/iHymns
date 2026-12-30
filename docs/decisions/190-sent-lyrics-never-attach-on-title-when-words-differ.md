# D-190 · Sent-in lyrics never attach on a title match when the words differ

**Date:** 2026-12-30

**Question:** Another program can send lyrics to the site. Today they are attached to a song with the same title, and can replace that song's words. When the words do not match, or the existing song has none, what should happen?

**Answer:** Make a separate song, unverified, for a person to review. Never attach on a title match in either case. The same fix also goes to the live, beta and alpha sites.

**Rules out:** Attaching sent-in lyrics to an existing song on its title alone, or to a song with no words to compare against.

**Where:** Not built yet (`appWeb/public_html/includes/lyrics_ingest.php`, `lyricsIngest_resolveSong`).

**Supersedes:** Nothing.

**Related:** #2461, #2441, D-188.
