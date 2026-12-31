# D-235 · Release the upload folder check to four branches; leave the upload sign-in as it is

**Date:** 2026-12-31

**Question:** May the deploy's upload folder check go by pull request to alpha, beta, main and release-candidate, and should the upload sign-in also be limited on GitHub to main, beta and alpha?

**Answer:** Release it to all four branches, once the latest change to it has been checked. Leave the upload sign-in as it is.

**Rules out:** Changing where the upload sign-in is stored, and removing older branches for this reason.

**Where:** .github/workflows/deploy.yml, .github/workflows/changelog.yml; #2560.

**Supersedes:** Nothing.

**Related:** #2560.
