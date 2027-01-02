# D-261 · The Apple song-requests fault is fixed now, with one design

**Date:** 2027-01-02

**Question:** Song requests in the Apple app do not send the sign-in, and a list can be loaded before the app knows who is signed in. When should this be fixed?

**Answer:** Now, with one design: song requests send the sign-in, and lists load only once the app knows who is signed in. Planned first, then built and checked once.

**Rules out:** Leaving it until the Apple stage; patching each case separately.

**Where:** #2607.

**Supersedes:** Nothing.
