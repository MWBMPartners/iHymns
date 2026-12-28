# D-129 · Exceptions to the screenshot block are set by global admins, by user group

**Date:** 2026-12-28

**Question:** Developers and internal testers (alpha) need to take screenshots of copyrighted lyrics and sheet music to give feedback. How should the screenshot block in D-127 allow for them?

**Answer:** Global admins can configure exceptions to the screenshot block by user group (and by other criteria such as channel). A new group for internal, non-developer testers will be created in the admin area. Members of a group that is allowed can take screenshots; everyone else is blocked as in D-127.

**Rules out:** A hard-coded list of people or build types that may capture; an exception only global admins' own developers can change; any exception by default for ordinary readers.

**Where:** Not built yet (#2418). Needs the group to exist and the setting to live with the other access rules (see the gating review, D-129 follow-up).

**Supersedes:** Nothing.

**Related:** D-127 (this adds exceptions to it), #2418.
