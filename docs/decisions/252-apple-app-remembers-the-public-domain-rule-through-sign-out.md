# D-252 · The Apple app remembers the public-domain-only rule through sign-out

**Date:** 2027-01-01

**Question:** After a third check, signing out could lead the Apple app to remove the songs saved for offline use. How should it be put right?

**Answer:** One small fix: the app keeps remembering the public-domain-only rule through sign-out, so saved songs stay. When a licensed person signs out, unlicensed songs are cleared straight away, before anything new is saved. Then one check of just that.

**Rules out:** Never clearing saved songs when the rule first appears; keeping the removal and adding a notice.

**Where:** #2580.

**Supersedes:** Nothing.
