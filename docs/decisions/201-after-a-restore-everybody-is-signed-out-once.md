# D-201 · After a database restore, everybody is signed out once

**Date:** 2026-12-30

**Question:** A restore also brings back old sign-ins, so a lost phone that had been signed out would work again. After a restore, should everybody be signed out once?

**Answer:** Sign everyone out.

**Rules out:** Only showing a note; keeping the sign-ins the backup holds.

**Where:** `appWeb/.sql/restore.php`, through the one function that ends sign-ins (rule #55), and the website sessions.

**Supersedes:** Nothing.

**Related:** #2375, D-200.
