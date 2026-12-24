# D-048 · Reporting a public profile page goes to a private route

**Date:** 2026-12-24

**Question:** The "Report this page" link on a public profile opened the project's public GitHub issues page, so a report about a person would have been visible to everyone and would not name the page. Where should reports go?

**Answer:** To a **private form that names the page automatically** and is seen only by site admins who may edit users. Not the public GitHub page, and not hidden.

**Rules out:** public reporting; a Report link with no private route behind it; showing a reporter to the person reported.

**Where:** follow-up to W12 `ba33c403` (#2300); built by the report-route follow-up.

**Supersedes:** Nothing.

**Related:** D-046.
