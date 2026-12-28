# D-010 · Tag every release, as the machine-wide rules say

**Date:** 2026-12-21

**Question:** The machine-wide rules (B12) tag every release and publish a GitHub Release. This repo's rule #46 says the web app deploys with no tags and no GitHub Releases. Which applies?

**Answer:** "Tag everything per the machine rules." Every release, web and native, gets a `vX.Y.Z` tag (with a stage suffix such as `-beta.1` before `main`) and a GitHub Release.

**Rules out:** The tag-free design in `.claude/CLAUDE.md` rule #46 (issues #1963 and #1965). Creating or pushing any tag, or a release, still needs the owner to name it each time.

**Where:** Issue #2270 (plan, then change the workflows and their tests). Not built yet: until it is, the workflows still behave tag-free.

**Supersedes:** The tag-free versioning design in rule #46 (not a register entry).
