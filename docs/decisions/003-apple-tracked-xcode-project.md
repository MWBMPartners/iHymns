# D-003 · Bring the October Apple project move up to date

**Date:** 2026-11-29

**Question:** Six unpushed changes from 22 October keep the Apple app's Xcode project file in the repository instead of rebuilding it with XcodeGen. `alpha` had since gained a build script that depends on XcodeGen. What should happen to them?

**Answer:** Bring them up to date: rebuild them on top of current `alpha` in a new copy, adjust the build script, test on the Mac, and leave the original six changes as they are.

**Rules out:** Copying only the fixes and keeping XcodeGen, or dropping the work. It is not approval to push or release.

**Where:** Branch `chore/apple-native-project`, `appApple/dev-docs/Native-Xcode-Migration.md`. Issue #2219.

**Supersedes:** nothing.
