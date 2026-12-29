# D-179 · If the content locking switch cannot be read, hide the words and keep saved copies

**Date:** 2026-12-29

**Question:** If the database read of the "content locking is on" switch fails, what should happen?

**Answer:** Treat locking as on until it can be read. Saved copies are never deleted because of it.

**Rules out:** Showing locked words because the switch could not be read. The accepted cost: a site with locking off also hides words briefly during such a fault.

**Where:** Being built.

**Supersedes:** Nothing in the register; it replaces the code's earlier "fail off" note for this switch.

**Related:** #2419, D-132, D-176 to D-178.
