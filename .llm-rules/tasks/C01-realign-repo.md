# C1. Re-align the local repo with GitHub

**Part of:** LLM Standing Rules, Part C (standing tasks). See `../00-core-rules.md`.
**When:** automatically at the start of every session (A3.5), or by hand when the user asks.
**Follows:** all of Part A, especially A14 (protecting local work). Uses the sources listed under "Sources every task uses" in `../00-core-rules.md`.

**Goal:** the local copy exactly matches the GitHub repo, without losing any local work.

1. **Fetch** everything from GitHub, and remove references to branches that were deleted there (`git fetch --all --prune`). This only removes GitHub-side branch references, never local work.
2. **Bring each local branch up to date** by rebasing it onto its GitHub version so the two match.
   - If a local branch has commits that aren't on GitHub, keep them and list them under **Blocked on me**.
   - If a rebase hits conflicts, stop and ask (A14.6).
3. **Local branches whose GitHub branch has been deleted:**
   - **Automatic mode (start of session):** don't delete anything. List them, with whether all their commits exist elsewhere, under **Blocked on me** for the user to approve.
   - **When the user runs C1 by hand:** show the exact list, then delete those whose commits all exist elsewhere. The user's request is the approval (A7.4). Ask first about any branch holding commits that exist nowhere else.
   - **Never delete** protected branches.

**Done when:** every local branch matches GitHub and no stale local branches remain, or any remaining ones are listed under **Blocked on me**.
