# D-019 · Who is "licensed" for the public-domain rule, and three smaller choices

**Date:** 2026-12-22

**Question:** What does "a signed-in account with a qualifying licence" mean for seeing non-public-domain lyrics (plan O1), plus plan O3, O4 and O5 in `docs/plans/public-domain-store-gating-2280.md`.

**Answer:**
- **O1:** change the *free* tier so it is public-domain-only. Licences (for example CCLI) and tiers that include copyrighted songs add more. (The plan's own recommendation was "count only holders of a licence that covers lyrics"; the owner chose to change the free tier instead.)
- **O3:** congregants in a live service run by a licensed church count as licensed, like the existing Service Mode unlock.
- **O4:** curators may confirm a whole songbook at once; each bulk confirmation is logged and can be undone.
- **O5:** a song the viewer may not see, inside a set list or live session, shows a neutral "Song not available" with no title.

**Rules out:** The free tier being allowed copyrighted songs; showing a hidden song's title; unlogged bulk confirmation.

**Where:** Issue #2280; the free-tier change is a migration plus the `TIER_CAPS` registry (rule #28), and affects the web site as well as the apps.

**Supersedes:** The free-tier setting in `appWeb/.sql/schema.sql` (not a register entry). Refines D-018.

**Superseded in part by:** D-020
