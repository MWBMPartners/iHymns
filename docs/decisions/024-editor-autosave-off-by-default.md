# D-024 · Editor auto-save is off by default; leaving with unsaved changes asks first

**Date:** 2026-12-22

**Question:** Auto-save writes half-finished new songs, musicians, tunes and publishers to the live database and causes data-integrity problems. Turn it off, add an admin setting, and warn when someone leaves with unsaved changes?

**Answer:** Yes. (1) Auto-save is OFF by default; an admin setting turns it on with a delay of 10 to 120 seconds, default 15. (2) Leaving with unsaved changes shows a Save / Discard / Stay prompt inside the app, plus the browser's standard warning on tab close or reload. (3) The browser keeps a private draft copy of unsaved work and offers Restore on return; it is never stored in the database.

**Rules out:** Auto-save on by default; a browser-warning-only design; saving half-finished new records in the background.

**Where:** #2286.

**Supersedes:** Nothing.
