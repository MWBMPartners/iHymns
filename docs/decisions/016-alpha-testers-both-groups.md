# D-016 · Alpha TestFlight has an internal group and a private external group

**Date:** 2026-12-21

**Question:** Should alpha builds go to Apple's internal testing, to a private external group, or both?

**Answer:** Both. An internal group for the team (instant, no review) and a private external group with no public link for guests (after Apple's light beta review). Both are filled by hand by the owner.

**Rules out:** Putting alpha behind a public sign-up link.

**Where:** `fastlane/Fastfile` alpha lane and `appApple/Scripts/check.sh release alpha` (the release agent is told internal-only first; adding the external group is part of #2277); `appApple/dev-docs/Apple-Credentials-Setup-Guide.md` step A7.

**Supersedes:** the "internal" default in D-015 (D-015 only recorded internal as a default while this was unclear).
