# D-139 · A church admin's picked address is copied into the venue, not saved to the shared places list

**Date:** 2026-12-29

**Question:** Church admins can now add venues and search for an address. Saving a picked address into the shared places list (used by every church and editor) is limited to editors, so a church admin's pick was silently lost and the venue got no map pin. How should a picked address be saved for a church admin?

**Answer:** Copy the picked address and map position into the venue itself (its own address fields and latitude/longitude). Nothing is written to the shared places list by a church admin. The guided venue set-up sends the map position too.

**Rules out:** Letting church admins add to the shared places list; leaving the pick silently lost.

**Where:** `manage/venues.php`, `js/modules/place-search.js` (value mode), guided venue set-up; #2423.

**Supersedes:** Nothing.

**Related:** D-132, D-135, #2423.
