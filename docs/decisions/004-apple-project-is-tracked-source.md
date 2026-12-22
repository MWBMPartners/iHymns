# D-004 · The Apple app's Xcode project is tracked source

**Date:** 2026-10-22

**Question:** Should the Apple app's Xcode project be kept in the repository, or rebuilt each time from a specification by the XcodeGen tool?

**Answer:** Keep it in the repository and edit it in Xcode. The owner approved the move on an isolated branch, then authorised finishing it with the baseline repairs (record: `.claude/sessions/2026-10-22-NATIVE-XCODE-HANDOFF.md`).

**Rules out:** Regenerating the project from the archived specification. It was not approval to push or release.

**Where:** `appApple/iHymns.xcodeproj`, `appApple/dev-docs/Native-Xcode-Migration.md`. Issue #2219.

**Supersedes:** nothing.
