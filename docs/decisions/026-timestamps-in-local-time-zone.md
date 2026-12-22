# D-026 · Every timestamp is shown in the person's own time zone, UTC if it cannot be read

**Date:** 2026-12-22

**Question:** The Song Editor's Revisions tab shows server time. Show times in each person's own time zone, everywhere?

**Answer:** Yes, everywhere in one go (admin area and public site). Times are still stored as UTC; only what people see changes. The browser reports the time zone; if it cannot, show UTC labelled "UTC". One shared formatter is used, not a copy per page.

**Rules out:** Changing what is stored; showing a time with no zone label; formatting times separately on each page.

**Where:** #2290.

**Supersedes:** Nothing. Related: the diagnostics download file name already uses the person's time zone.
