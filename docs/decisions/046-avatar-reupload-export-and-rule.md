# D-046 · Profile pictures: re-upload after removal, data export, project rule

**Date:** 2026-12-24

**Question:** (1) After a site admin removes someone's profile photo, may that person upload another straight away? (2) Should the copy of their own data that a person can download include their uploaded photo? (3) Should a numbered rule for profile pictures be added to the project rules file?

**Answer:**
1. **Allow it.** The person can upload a new photo at once; every removal stays in the log with the admin's reason.
2. **Include the photo.** The downloaded copy of a person's data contains the picture file itself, not only a note that one exists. The privacy page wording that says the picture is left out must change in the same commit.
3. **Yes.** Add a numbered rule to `.claude/CLAUDE.md`: one shared services list, one photo-handling core, one serving address.

**Rules out:** blocking re-upload until an admin clears it; leaving the photo out of the data download.

**Where:** W11 `a55bb5ae` (built); the export change is a follow-up (#2300); rule #61 in `.claude/CLAUDE.md`.

**Supersedes:** Nothing.

**Related:** D-036, D-042.
