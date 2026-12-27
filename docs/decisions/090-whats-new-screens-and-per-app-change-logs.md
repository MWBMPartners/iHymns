# D-090 · What's New screens for native apps, driven by a change log kept for each app

**Date:** 2026-12-27

**Question:** Can the native apps show a short "What's New" set of screens after an update that adds substantial features (like Shake to Shuffle), in the style of the first-start tour, decided automatically, with a change log for each native app?

**Answer:** Yes. Each native app keeps its own plain-language change log, and a release's entry marks which items are substantial. The app shows the screens once per release that has such items, in the style of the first-start tour, and never for a release with none. Which items count as substantial is derived from the change log's own markers, not typed again in the app. The exact file layout and marker are my reading and open to change.

**Rules out:** One repository-wide change log for every app; showing the screens on every update; a hand-typed second list inside each app.

**Where:** #2388.

**Supersedes:** Nothing.

**Related:** D-033, D-086.
