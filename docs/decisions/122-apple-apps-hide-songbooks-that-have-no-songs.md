# D-122 · The Apple apps hide songbooks that have no songs in them

**Date:** 2026-12-28

**Question:** Should the iPhone, iPad, Mac, TV, Watch and Vision apps list a songbook that has no songs in it?

**Answer:** No. A songbook with no songs is not listed anywhere songbooks are listed. It is counted against what the reader can see: in public-domain-only mode (store builds, signed-out people), a book whose songs are all hidden by that mode is hidden too (D-017 to D-020). A book is hidden only once its count is known to be zero, so nothing disappears while the list is still loading. A link to an empty or hidden songbook shows the normal "Songbook Not Found" screen.

**Rules out:** Showing empty books as greyed-out tiles; each screen keeping its own copy of the rule.

**Where:** `SongbookListing` (the one rule) applied inside `AppRootViewModel.songbooks()` (the one place every list gets its books); guard `tests/test-apple-empty-songbooks.js`; tests `SongbookListingTests` (#2410). The server already counts only songs the reader may see, and the website's home and Songbooks pages already skip books with a count of 0.

**Supersedes:** Nothing.

**Related:** D-017 to D-020, #2376, #2377, #2399.
