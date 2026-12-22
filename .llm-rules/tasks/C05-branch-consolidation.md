# C5. Branch consolidation

**Part of:** LLM Standing Rules, Part C (standing tasks). See `../00-core-rules.md`.
**When:** when several work-in-progress branches exist and the user agrees to consolidate them (A7.3).
**Follows:** all of Part A, especially A14 (protecting local work). Uses the sources listed under "Sources every task uses" in `../00-core-rules.md`.

**Input:** the branches to audit (for example `<branch-1>`, `<branch-2>`, `<branch-3>`). If none are named, audit every branch except the four protected ones.

1. For each branch, work out: what it was for, how it relates to the others, whether its work is finished or still in progress, and which branch is the most recently active.
2. Do a full code comparison against `alpha` and `main`, not commit messages alone, to make sure merging will cause no conflicts and will lose or break no features.
3. Merge them into one new consolidated WIP branch that will later target `alpha`.
4. Show the exact list of branches to be deleted, then delete each branch whose work is now fully contained in the consolidated branch, both locally and on GitHub. The user's request for this task is the approval (A7.4). Never delete protected branches.

**Done when:** a single WIP branch remains, nothing has been lost, and the branch list is clean.
