# D-138 · Website downloads resume on the next visit; no browser background hand-over

**Date:** 2026-12-28

**Question:** The website's "keep downloading after you close the page" step (Background Fetch) is refused by Microsoft Edge when started from the service worker, and the Chrome team announced in November 2025 that the feature may be removed. What should the website do?

**Answer:** Remove the hand-over. A website download carries on where it stopped the next time iHymns is opened. The progress bar says "Keep iHymns open to finish" in every browser. What's New, the privacy page, Settings and the plan are corrected. The Apple and Android apps still download in the background properly.

**Rules out:** Relying on Background Fetch for the website; promising that a website download continues after the page is closed.

**Where:** Removal to be built (#2416); finding list from the Opus review of 39d78c24 and 556d938c.

**Supersedes:** Nothing.

**Related:** D-128, #2416.
