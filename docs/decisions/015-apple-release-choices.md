# D-015 · Apple release choices from the readiness audit

**Date:** 2026-12-21

**Question:** The eight owner decisions (D1-D8) in `docs/analysis/apple-testflight-readiness-2026-12-21.md`.

**Answer:**
- **Build number:** keep the date-time stamp (`Config/Versioning.xcconfig`). This is a recorded exception to machine rule A18; the owner chose it over the commit-count counter.
- **Mac:** both the Mac App Store/TestFlight and a notarised DMG (so D-013 and A17 both hold).
- **Category:** Music, with Reference second.
- **Alpha testers:** internal TestFlight (the owner also ticked "private external group"; to be clarified, internal is the default meanwhile).
- **Review account:** a dedicated password account, with the human check relaxed for it.
- **App Privacy answers:** declare what the code sends today.
- **GitHub Apple upload workflows** (`apple-deploy.yml`, `apple-dmg.yml`): disable, with a "do not use, see D-013" note.
- **Server per channel:** alpha uses `dev.ihymns.app`; beta uses `beta.ihymns.app`; release-candidate uses `rc.ihymns.app` (not set up yet); main uses `ihymns.app`.

**Rules out:** The commit-count build number for Apple; signing or uploading from GitHub; every build talking to the live site.

**Where:** Issues #2273, #2277, #2278; the build setting for the server is part of #2278.

**Supersedes:** nothing (the build-number choice is an exception to rule A18).

**Superseded in part by:** D-016
