# D-001 · Remove the two required checks on main that nothing produces

**Date:** 2026-11-24

**Question:** The rules protecting `main` (the live version) require two checks, "Frontend (ubuntu-latest)" and "Backend (ubuntu-latest)", that no automation produces. Remove them, or keep merging with an administrator override?

**Answer:** Remove them. (Recorded in the description of pull request #2215: "you chose to remove them, still to be done".)

**Rules out:** Leaving the two checks in place and relying on the override every time. It does not remove any other protection on `main`.

**Where:** A GitHub setting, not code. Issue #2212. NOT yet done on 2026-11-29: an assistant's attempt was blocked by its own permission check, so the owner has to make the change.

**Supersedes:** nothing.
