# D-115 · Country lookup uses admin-configurable sources in a set priority order

**Date:** 2026-12-28

**Question:** Which country list should be used?

**Answer:** All four, in this priority order: 1) Cloudflare's country label, 2) MaxMind GeoIP (paid), 3) MaxMind GeoLite2, 4) DB-IP Lite. A system Global Admin configures them; any source that is not configured is unavailable. Licences and attribution for each must be checked before it is switched on (DB-IP Lite's licence is not on the approved list).

**Rules out:** A single fixed source.

**Where:** Analytics expansion (#2398, plan docs/plans/analytics-expansion-2398.md).

**Supersedes:** Nothing.

**Note:** 

**Related:** D-113.
