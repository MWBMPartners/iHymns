# D-069 · Sign in with Apple can confirm a known but unconfirmed email address

**Date:** 2026-12-27

**Question:** When someone uses Sign in with Apple and the email address Apple gives us already belongs to an account whose address was never confirmed, what should happen?

**Answer:** Treat Apple's sign-in as the confirmation, but only when Apple itself says the address is confirmed. The address is then marked confirmed and Apple is linked to that account. Because the account may have been created earlier by someone else using this address, linking an account that was unconfirmed also signs out every device on it and removes its old password, so the person must set a new one. If the address is shared by several accounts, nothing is linked and the person is told to sign in to the right account first.

**Rules out:** Refusing every time; making a second account for the same address; linking without ending the old sign-ins and password of an unconfirmed account; trusting an address Apple has not marked confirmed.

**Where:** #2371 (Apple and Google sign-in), #2370 (one address per account).

**Supersedes:** Nothing.

**Related:** D-066, D-067.

**Superseded in part by:** D-101 (only the "ends all its sign-ins and removes its old password" part; the rest stands).
