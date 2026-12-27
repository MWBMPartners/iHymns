# D-066 · Sign in with a confirmed email address or a username

**Date:** 2026-12-27

**Question:** Sign-in takes a username and password only. Accounts that have an email address should also be able to sign in with it. Two points needed an answer: what happens when several accounts share one address, and whether an unconfirmed address may be used.

**Answer:** Both username + password and email + password work, on every sign-in surface, through one shared lookup. An email address signs in only when it is confirmed. When more than one account uses the address, email sign-in is refused with the same generic answer as a wrong password, and the sign-in screen suggests the username. The owner chose "Refuse, ask for username" and "Confirmed addresses only".

**Rules out:** Signing in by trying the password against each account that shares an address; signing in with an unconfirmed address; a second copy of the lookup on any surface; any message that reveals whether a name or address exists.

**Where:** #2367.

**Supersedes:** Nothing.

**Related:** D-035.
