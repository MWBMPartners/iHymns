# D-101 · Signing in with Apple or Google does not remove the account's own password; Google can confirm Gmail and Google-hosted addresses; ask before creating a new account

**Date:** 2026-12-28

**Question:** (1) May a Google sign-in confirm an email address we hold but never confirmed? (2) Before an Apple or Google sign-in confirms an unconfirmed account, should its old password be removed? (3) When no account matches, should we ask before creating one? (4) When does the Google button reach the Apple apps?

**Answer:**
1. Yes, but only for Gmail addresses and addresses on domains Google hosts. For any other address Google does not vouch, so nothing is linked and the person signs in the usual way first.
2. No. The account's own ("local") sign-in stays active. The person can sign in with the local account or with Apple or Google. The old password is not removed. (This is the owner's answer; the risk it leaves is recorded below.)
3. Yes. Ask first: "No iHymns account found. Create a new one, or sign in to your existing account and link Apple or Google."
4. Apple first everywhere; Google on the website next; Google in the Apple apps after the first App Store approval.

**Rules out:** Removing a password when Apple or Google confirms an account; creating a new account without asking; Google confirming addresses it cannot vouch for; Google in the first App Store build.

**Where:** #2371, plan `docs/plans/apple-google-sign-in-2371.md`.

**Supersedes:** D-069, in part (the "ends all its sign-ins and removes its old password" part only).

**Note:** the rest of D-069 stands (Apple confirms a known address only when Apple says it is confirmed; a shared address links nothing). Known risk the owner accepted: if someone registered an account with another person's address and never confirmed it, they keep that password after the real owner links Apple or Google.

**Related:** D-066, D-067, D-069.
