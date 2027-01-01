# D-245 · The older branches get newer build tools with the next releases

- **Date:** 2027-01-01
- **Status:** In force
- **Question:** `alpha`, `beta` and `release-candidate` have older copies of some developer-only build tools than `main`. Copy the update down now, or let it arrive with releases?
- **Answer:** Let releases carry it. No separate pull request.
- **Rules out:** separate backport pull requests for #2539 (#2541, #2542, #2543).
- **Where:** nothing to build. The working branch brings newer versions when it is released.
