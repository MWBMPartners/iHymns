# D-189 · "Skip songs already there" compares the words as well

**Date:** 2026-12-30

**Question:** A file import with "skip songs already there" ticked skips a song when the title matches (D-163), even if it is a different hymn. Given that the same title does not mean the same song, what should happen?

**Answer:** Compare the words too. Same title and matching words: skip. Same title and different words: import. Same title but the words cannot be compared: skip, and say so in the import report.

**Rules out:** Skipping a song on its title alone; skipping a song that could not be compared without reporting it.

**Where:** Not built yet. To be built with `docs/plans/title-and-words-matching-2441.md`.

**Supersedes:** D-163.

**Related:** #2441, D-188.
