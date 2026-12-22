# D-029 · Song export: proof method, fix order, arrangements, untested formats, help, old samples

**Date:** 2026-12-22

**Question:** How do we make song export (especially ProPresenter 7+) work properly and prove it?

**Answer:** (1) Automatic field-by-field check against files made by the real ProPresenter (the owner supplies exports of the same songs), plus a short open-in-ProPresenter test before each release (owner does it; the build Mac has no ProPresenter). (2) ProPresenter 7 first, then the other formats (#2068) in one pass. (3) Export every arrangement and mark the song's chosen one as default; one-order formats get the chosen one. (4) EasyWorship, Proclaim and any format never opened in the real app stay but are labelled "Experimental" until real samples prove them. (5) Add a "how to open this in X" line per format first, then a slide preview. (6) Copyrighted sample files in git history (#2096): the owner chose "rewrite history to remove them". That needs force-pushes to protected branches, which the machine rules block until the owner changes their own settings, and GitHub Support would have to purge cached copies. Until then: no new copyrighted files are committed, and their tests are skipped in CI.

**Rules out:** Tests that use our own exporter's output as the right answer (rule #47); committing copyrighted samples; claiming a format works because our own importer re-reads it.

**Where:** #2296 (also #2068, #2066, #1081, #2096).

**Supersedes:** Nothing.
