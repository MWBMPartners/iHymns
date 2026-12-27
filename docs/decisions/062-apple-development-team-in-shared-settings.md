# D-062 · The Apple development team is set in the shared build settings

**Date:** 2026-12-27

**Question:** Xcode refused to build the iPhone, Watch and widget targets to the owner's own devices ("Signing requires a development team"). Should the project name its team itself?

**Answer:** Yes. The owner said: "We are still missing signing of the Native Apple app, preventing build and deploy to my local devices (via Xcode) for testing." `appApple/Config/Shared.xcconfig` now sets automatic signing and the team ID (MWBM Partners LTD), so every native target inherits it. The team ID is not a secret. No certificate, key or password is stored anywhere. Release builds still set both values themselves (`fastlane`, `Scripts/check.sh`), so shipping is unchanged. The owner must still be signed into Xcode with their Apple ID, and the App Group and bundle IDs must exist on the Apple Developer site (their own steps).

**Rules out:** Leaving the team unset "on purpose" (the earlier reading in `docs/analysis/apple-testflight-readiness-2026-12-21.md`, item 24); storing any signing credential in the repository.

**Where:** `appApple/Config/Shared.xcconfig` (Signing section); #2300.

**Supersedes:** Nothing.

**Related:** Item 24 of the TestFlight readiness analysis (a reading, not an owner decision).
