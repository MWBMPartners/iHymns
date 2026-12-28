# D-121 · Command-[ is the Mac keyboard shortcut for going back

**Date:** 2026-12-28

**Question:** Pushed screens on the Mac have no obvious keyboard shortcut for "go back". Should one be added, and which?

**Answer:** Add Command-[ only, as a "Back" item in the Go menu. It is greyed out when there is nothing to go back to.

**Rules out:** Binding Escape to go back (Escape must keep closing sheets); any other new back shortcut.

**Where:** `IHymnsApp.swift` (Go menu), `AppNavigationState+Paths.swift` (`goBack`, `canGoBack`), guard `tests/test-apple-gestures.js` (#2404).

**Supersedes:** Nothing.

**Related:** D-120.
