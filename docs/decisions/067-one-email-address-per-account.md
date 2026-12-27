# D-067 · One email address belongs to at most one account, enforced by the database

**Date:** 2026-12-27

**Question:** The database allows several accounts to share one email address. Should it stop that?

**Answer:** Yes. The database will refuse a second account with the same address. An empty address (no email) stays allowed for any number of accounts. The change is planned so that no existing data is altered automatically: if two accounts already share an address, the change does not apply and the owner is shown the list to settle first. Until then, D-066 keeps refusing email sign-in for a shared address.

**Rules out:** Merging or editing accounts automatically; a form-only check with no database rule behind it.

**Where:** #2370.

**Supersedes:** Nothing.

**Related:** D-066.
