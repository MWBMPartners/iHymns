# D-202 · After launch, each platform gets one long-lived work branch

**Date:** 2026-12-30

**Question:** After launch, how should work be split across branches (separate lines of unfinished work that later join the test version, alpha)?

**Answer:** Short-lived branches (`wip/<platform>-<piece>`) merge into one long-lived branch for each platform, starting with `wip/web` (backend and web together) and `wip/apple`. Others are made only when their work begins; Fire OS stays inside Android. A platform branch merges into alpha when a useful piece is ready. The owner's words: "yes, if thats a wise, feasible approach (with no major drawbacks)". The advice given: it is feasible; the costs are updating each branch from alpha every week, and the platforms being tested together only on alpha.

**Rules out:** A separate `wip/backend` branch; branches for platforms whose work has not begun; platform branches merging into each other.

**Where:** Not set up. It starts after launch. The conditions are on its GitHub issue. Setting it up will change rule A7.3 and `.claude/standing-directives.md` section 2; neither changes before then.

**Supersedes:** Nothing yet.

**Related:** D-199.
