# D-268 · Imports may reuse a permanently removed song's number

**Date:** 2027-01-02
**Question:** A permanently removed song's number stays reserved. Should that also apply to imports, so that purging a bad import and importing the file again leaves the song out?
**Answer:** No. An import may take a permanently removed song's number again. An old link or bookmark to it then opens the newly imported song.
**Rules out:** Imports treating a removed song's number as in use. Numbers that forward to a moved song stay reserved (#2612). The editor is unchanged.
**Where:** `appWeb/public_html/includes/song_importers.php`; #2612.
**Supersedes:** Nothing.
