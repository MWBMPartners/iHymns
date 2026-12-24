# D-041 · Add the Handoff entry to the iPhone app's settings file

**Date:** 2026-12-24

**Question:** Apple only offers a custom Handoff (continuing a service on another device) if the app lists its type in `appApple/Apps/iHymns/Generated/Info.plist`. Should that one entry (`NSUserActivityTypes` holding `app.ihymns.service`) be added (#2305, phase A6)?

**Answer:** Yes, add it.

**Rules out:** Apple's web-page Handoff type (needs a public address per set list, an app-link file change and a new web page); leaving Handoff switched off. The activity still carries only the set list id and the slot number, never a title or words.

**Where:** `appApple/Apps/iHymns/Generated/Info.plist`; `ServiceHandoff.swift` (commit aadb3835); guard `tests/test-apple-service-handoff.js`.

**Supersedes:** Nothing.
