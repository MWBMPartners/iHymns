# D-020 · The free-tier change is a database setting, not a code or migration change

**Date:** 2026-12-22

**Question:** (Owner clarification of D-019.) How does the free tier become public-domain-only?

**Answer:** "Changing the free tier to public domain only is a db based config change of the tier." The tier's abilities are rows in the database (`tblAccessTiers`, edited on `/manage/tiers`). The change is made there, as data, at deploy time by an owner or admin. No migration rewrites the tier, and `schema.sql` defaults do not change for this. The code only has to read the tier's abilities from the database and treat anything that is not allowed as restricted (and fail closed on any error).

**Rules out:** A migration or code edit that changes the free tier; hardcoding which tier is restricted.

**Where:** `docs/plans/public-domain-store-gating-2280.md` (the build reads the tier's copyrighted-songs ability); the owner step "set the free tier's copyrighted-songs ability off on each environment" goes in the deploy checklist in `docs/HANDOFF.md` and #2280.

**Supersedes:** The "free tier" wording in D-019 (how it is done, not what).
