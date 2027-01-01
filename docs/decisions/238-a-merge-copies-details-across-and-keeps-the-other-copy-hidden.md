# D-238 · A merge copies details across when confident, asks when unsure, and keeps the other copy hidden

**Date:** 2027-01-01

**Question:** When two copies of a song are merged, what should happen to details that only the other copy has, and to that copy?

**Answer:** Try to copy them to the kept song when confidence that they are right there is high. If unsure, ask. In a run of several merges, let the person accept all at once. The other copy is not deleted: it goes to Deleted songs with whatever was not copied, and its old link opens the kept song.

**The owner's words:** "If any additional details of a sekeres song so bit exist in the kept song, try to copy them to the merit song, if confidence on validity is high. If unsure ask. When asking, in a bulk or multiple/consequtive merge allow the user to accept all in bulk" (read as: details of a secondary song that do not exist in the kept song; the merged song). Then, on the other copy: "Keep it, hidden".

**Rules out:** Deleting the other copy during a merge, and dropping its details without asking.

**Where:** The duplicate songs merge screen and the admin_song_merge API action; #2508.

**Supersedes:** The part of D-237 that asks before deleting chords: nothing is deleted now. D-237's rule for moving chords when certain still holds.

**Related:** D-188, D-236, D-237.
