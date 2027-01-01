# D-237 · A merge moves the removed copy's chords only when it is certain, and otherwise asks first

**Date:** 2027-01-01

**Question:** When two copies of a song are merged and both already have words, chords held only by the removed copy are deleted without a warning. What should happen to them?

**Answer:** If both copies have exactly the same lines in the same order and the kept copy has no chords, the chords move across (and the D-236 question then covers them). In every other case the screen says they would be deleted and asks before merging.

**Rules out:** Deleting them without a word, and never moving them at all.

**Where:** The duplicate songs merge screen and the admin_song_merge API action; #2508.

**Supersedes:** Nothing.

**Related:** D-236.

**Superseded by:** D-238 (in part: nothing is deleted now, so a merge no longer asks before deleting chords; moving them when certain still holds)
