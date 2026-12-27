# D-065 · Simplify the two remaining sign-out edge cases instead of patching again

**Date:** 2026-12-27

**Question:** The fifth second-tool review round still found gaps in two sign-out edge cases (a waiting set-list delete, and one person's display settings reaching another's). Patch a sixth time, or change approach?

**Answer:** Change approach. A planner finds the simplest safe rule for each case, a builder rebuilds them, and one narrow second-tool check follows. The owner chose "Simplify these two edges" and then approved the build on 2026-12-27. The plan is `docs/plans/signout-edges-simplify-2300.md`.

**Rules out:** A sixth patch round on the current design.

**Where:** #2300 (Apple accounts).

**Supersedes:** Nothing.

**Related:** D-060, D-063, D-064.
