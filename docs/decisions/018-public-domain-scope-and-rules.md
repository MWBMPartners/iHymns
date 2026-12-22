# D-018 · Who sees only public-domain songs, and how words and music are treated

**Date:** 2026-12-21

**Question:** Which store-build users see only public-domain songs (refines D-017), what counts as confirmed, and what is shown when only the words or only the music are public domain?

**Answer:**
- **Who:** every store build (alpha, beta, release candidate, main). People who are *not signed in*, and the Apple Review account, see only public-domain songs and lyrics. Signed-in accounts tied to licences that allow it keep seeing non-public-domain lyrics, exactly as the existing database and API setup already decides. No other mention of non-public-domain songs in the review phase.
- **Confirmed:** a person confirmed the lyrics are public domain. A suggestion from dates does not count.
- **Words and music:** only the lyrics are public domain: show only the lyrics. Both are: show both. Only the music is: show nothing.
- **Where it applies:** the same rule for the web/PWA and for the API (the apps get their data through the API), not only the store apps.

**Rules out:** A hidden reviewer-only mode; showing music (sheet music, tune, audio, chords) for a song whose music is not confirmed public domain; counting a date-based suggestion as confirmed.

**Where:** Issue #2280 (plan and build). Store text and screenshots use only public-domain songs (#2275, #2276).

**Supersedes:** Narrows D-017 (D-017's "web is not changed" no longer holds: the words/music rule applies to the web too).

**Superseded in part by:** D-019
