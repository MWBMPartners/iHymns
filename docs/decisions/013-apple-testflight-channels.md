# D-013 · Apple builds are local, and each branch has its own audience

**Date:** 2026-12-21

**Question:** How should Apple builds be made and distributed?

**Answer:** Built and uploaded from the owner's Mac. `alpha` → TestFlight for hand-picked accounts only; `beta` and `release-candidate` → public TestFlight with registration; `main` → App Store. Prepare icons, screenshots and App Store-compliant text with each release; all Apple platforms ready for TestFlight; commit and update the handoff after each phase; many of these become standing rules, here and machine-wide (A22, rules v3.8.0).

**Rules out:** Signing or uploading from GitHub; sending a build to a wider audience than its branch allows.

**Where:** `.llm-rules/00-core-rules.md` A22; `.claude/standing-directives.md` §16; issue #2273.

**Supersedes:** nothing.
