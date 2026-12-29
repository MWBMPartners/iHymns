# D-182 · Older What's New entries are fact-checked, and every release is shown

**Date:** 2026-12-29

**Question:** The website's What's New page showed only the newest five releases, and the entries for 1.4.0 and older had not been checked against what the site really does. What should happen to them?

**Answer:** Check and show all. Older entries are fact-checked and corrected, and every release is shown on the page.

**Rules out:** Showing only the newest few releases; removing old releases to make room; leaving unchecked claims on the page; filling the page from the developers' changelog when the user notes are missing.

**Where:** `WHATS-NEW.md`; the "Extract What's New for the app" step in `.github/workflows/deploy.yml`; `tests/test-whats-new-extraction.js` and `tests/test-whats-new-logs.js`.

**Supersedes:** Nothing.

**Related:** #1583, D-180.
