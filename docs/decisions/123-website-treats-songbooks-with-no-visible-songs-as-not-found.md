# D-123 · The website treats a songbook with no songs the reader can see as "not found"

**Date:** 2026-12-28

**Question:** The Apple apps hide empty songbooks (D-122). Should a direct web link to an empty songbook (`/songbook/<code>`) still open an empty page?

**Answer:** No. The website now answers an empty songbook exactly as it answers one that does not exist: HTTP 404 and the normal "Songbook not found" card, with no sharing preview. "Empty" is counted against what the reader may see: in public-domain-only mode a book whose songs are all hidden is treated as empty (D-017 to D-020). The sitemap never lists such a book. Staff screens still see empty books, and the song pages are unchanged. The Apple deep-link file still routes `/songbook/*` to the app, which makes its own choice (D-122).

**Rules out:** A second copy of the emptiness rule (the page reuses the same stored count and `_pdRestrictBooks()` that the home and Songbooks lists use); a different answer for web and apps.

**Where:** `SongData::getSongbook($id, true)` (the `$listableOnly` option), used by `includes/pages/songbook.php`, the sharing preview in `index.php` and `og-image.php`; `sitemap.xml.php` (HAVING count above 0 in every scope); test `tests/php/test-empty-songbook-hidden.php` (#2410). The editor's whole-book export is unchanged (staff use).

**Supersedes:** Nothing.

**Related:** D-122, D-017 to D-020, #2410.
