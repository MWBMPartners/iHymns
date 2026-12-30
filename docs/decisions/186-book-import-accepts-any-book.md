# D-186 · Book import accepts any book, with the "I have checked" tick

**Date:** 2026-12-30

**Question:** Book import only took books with evidence they are out of copyright (the Archive's copyright field, or published in 1930 or earlier) unless an admin wrote an override. How should it treat newer books?

**Answer:** Any book, with no conditions beyond the logged "I have checked" tick. No publication-year or out-of-copyright evidence is needed, and there is no written override. Whatever year or copyright information is known is still recorded, for staff. Before answering, the owner was told that the content lock is off unless it is switched on for a site, so imported copyrighted words are then visible to everyone, and that a church licence does not necessarily cover publishing words on a website.

**Rules out:** A year limit or evidence test that stops an import; asking for a written reason to import a newer book. It does not change these: import never marks a song public domain (D-017 to D-020); borrow-only books stay refused (D-166); import is for System Admins and Global Admins only (D-172).

**Where:** `docs/plans/book-import-inbox-1766.md` section 4.1, step 3b. The Archive import code already on the branch has no year or evidence test, so nothing there changes.

**Supersedes in part:** D-034 (only the out-of-copyright evidence, the 1930 year and the override; the rest stands).

**Related:** #1766.
