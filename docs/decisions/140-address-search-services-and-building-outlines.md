# D-140 · Address search services (OpenStreetMap, then Azure Maps, then Google) and building outlines

**Date:** 2026-12-29

**Question:** Which map services should address and venue search use, should a church's building outline be saved, and who may see it? (Also: what happens to Google answers in WebMS-Intra.)

**Answer:**
- **Order:** OpenStreetMap first, falling back to Azure Maps, then Google Maps. Bing Maps is not built (it is closing; Azure Maps replaces it). Each service is switched on only with its own key and its own setting. Where a service's terms forbid keeping its results (Google), its results are for looking at only and are never saved onto a venue; typing an address by hand always works.
- **Apple Maps:** the owner asked whether it is possible and what the rules are for showing other maps' data on Apple devices. This is being researched; not yet decided.
- **Outlines:** a church's building outline from OpenStreetMap is fetched automatically for all organisations, and re-checked periodically for corrected outlines. (Warning given to the owner: bulk fetching raises OpenStreetMap licence questions; keep source and id on every outline, credit OpenStreetMap, one outline per church.)
- **Who sees an outline:** only that church's admins and iHymns staff.
- **Paid-service limit (applied from the owner's principles, not asked):** stay inside each paid service's free monthly amount, then fall back to the free services.
- **WebMS-Intra:** OpenStreetMap becomes the default for location search and mapping; Google Maps, Azure Maps and Apple Maps stay as options that Global Admins can select. Recorded in WebMS-Intra's own decision register when that repo is next worked on.

**Rules out:** Bing Maps as a new service; saving Google results onto a shared venue; showing outlines to the public; any paid service on without a key and a setting.

**Where:** plan in #2434 (to be written into `docs/plans/`), built in steps; WebMS-Intra in its own repo.

**Supersedes:** Nothing.

**Related:** D-083, D-139, #2386, #2434.
