# D-204 · Frequent live-service checks are logged as a summary line

**Date:** 2026-12-30

**Question:** How are the checks each phone makes every few seconds during a service recorded?

**Answer:** One line per phone every 10 minutes with a count of successful checks. Every failure gets its own line.

**Rules out:** A line for every successful check. Leaving the checks out.

**Where:** Not built yet. Plan `docs/plans/activity-log-everything-2497.md`, #2497.

**Supersedes:** Nothing.

**Related:** D-203.
