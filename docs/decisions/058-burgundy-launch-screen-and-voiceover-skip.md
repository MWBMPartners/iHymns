# D-058 · Burgundy launch screen on iPhone, iPad and Vision; the opening is skipped when VoiceOver is running

**Date:** 2026-12-25

**Question:** Should the plain launch screen be replaced by a brand-burgundy one so it hands over smoothly to the opening? And should the opening play for people using VoiceOver?

**Answer:**
1. **Launch screen:** **yes**, a burgundy launch screen with the Hymn Board mark (owner's answer). Built through the app's own launch-screen settings, not a launch-image set (those are deprecated on Apple TV).
2. **VoiceOver:** the opening is **skipped when VoiceOver is running**. This is **my reading of the owner's accessibility principles, not their own decision**; they can reverse it.

**Rules out:** a plain white launch screen; an opening that plays over VoiceOver.

**Where:** commit 54c861a8 (launch screen and VoiceOver skip); `tests/test-apple-opening.js`; #2298, #2275.

**Supersedes:** Nothing.

**Related:** D-051, D-057.
