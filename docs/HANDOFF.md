# Handoff — current state (overwritten each time; the 24 December 2026 version is `.claude/sessions/2026-12-24-HANDOFF.md`)

**Updated:** 2026-12-30 · **Main AI tool:** Claude Code · **Working branch:** `chore/llm-rules-v3.8.0` (HEAD is the commit that carries this file; others commit here too) · **Standards that apply:** B1–B4, B6, B7, B8, B9, B11–B14 (web, PHP, MySQL, Swift; Android/Kotlin later)

## PICK UP HERE
- **Stages (D-199, D-207):** GitHub milestones 1 to 8 and project board #18 (`docs/plans/roadmap-milestones-and-project.md`, `tools/roadmap-sync.py check`). Keep both current with the issues. New issues need a stage, Priority and Area (#2512, #2513 still do). Owner to switch on "Auto-add to project" and review `docs/plans/roadmap-ideas-for-review.md` (D-209).
- **Live on main, beta and alpha (30 December):** restore repair (#2375), editor section and running-order fixes (#2489, #2493), duplicate-merge fix keeping words and private notes (#2507). One song was damaged by the editor fault: MP-1151 (owner to fix in the editor).
- **In flight:** small log, error-page and setup-page hardening on `hotfix/log-hardening-{main,beta,alpha}` (worktrees in the session scratch folder, partly unpushed): independent check, then pull requests and merge (approved, D-206).
- **Next:** log every action (#2497, `docs/plans/activity-log-everything-2497.md`, D-203 to D-205); linked details 12c to 15 (12a, the backend, and 12b, the page with compare, answers and marks, are built, not reviewed); book import step 5, the screen that reviews the songs found (#1766; step 4, finding and reading a book at `/manage/book-import`, is built, not reviewed); export rule 10 to 12 (#2479); merge leftovers (#2508, #2512); #2501, #2506, #2513; Album tags small faults (#2505). Codex review once at the end (D-100), then the final summary.
- **Built and checked on this branch, not released:** backup and restore steps 3 to 6 and deleted accounts staying deleted (#2375, #2491; no review yet; wiki Database page not updated), ProPresenter import fixes and Album tags (#2486; setup card "Church export defaults"), book import 3a to 3i (step 3 done; 3i checked, its three small points closed; no screen shows the inbox yet), linked details 9c to 11, title-and-words 5 to 11 (7 to 10 and the new help and wiki text not yet checked by a second tool), upgrade setup fix, Find Duplicates and other earlier work.
- **Tests:** database tests need `docker start ihymns-test-mariadb` and `IHYMNS_TEST_DSN`; some need a 1 GB PHP memory limit; `test-song-save-whole-rollback.php` fails on that container. A copy of real data (anonymised) is in container `ihy-real-mysql`; remove it only with approval. Swift only through `bash appApple/Scripts/swift-test-isolated.sh`. Keep the two `appApple` project files out of commits.
- **Rules:** no pull request before local checks pass (D-165); push only with an explicit refspec to `chore/llm-rules-v3.8.0`; the owner moves releases to the public site (D-208).
- **NOT RUN:** live servers after these deploys, phones and devices, VoiceOver, real browsers for the new screens, Codex review.

## Apple app icon (#2274)
- Built (plan `docs/plans/apple-app-icon-2274.md`, steps 1 to 4 and 6; D-220 soft glass, D-221 high-contrast choice in Settings on iPhone and iPad). Guard `tests/test-apple-app-icon.js`. Unsigned builds only; not reviewed by a second tool.
- Next: the plan's step 5 checks (every appearance by eye, both design generations; a device or throwaway simulator, including switching the icon in Settings); #2100 closes after an upload is accepted.

## Done (details: tracker, `CHANGELOG.md`, git log)
- Web accounts programme W0 to W14 (#2300), Apple accounts A1 to A7 and the simple-sync rebuild (D-060, D-061), brand and app icons (D-054 to D-057), Apple TV work (#2331), P0 Keychain safety (#2317, #2318; D-040).
- Rules 54 to 56, 61, 62 in `.claude/CLAUDE.md` describe the accounts design.

## In flight / not reviewed
- Almost all Apple accounts work has **not been reviewed by a second AI tool** (Codex review owed, A6).
- Public-domain gating (#2280), iPhone Duo (#2283), editor safety (#2286), Apple blockers and screenshots (#2275, #2278, #2282), local checks (#2272), Apple release flow (#2273), tags and releases (#2270): see the 24 December handoff and the tracker.
- **NOT RUN:** real MySQL tests (daily deletion run, claims, locks); Simulator, device, VoiceOver and live-server runs of the Apple account screens; real Apple TV, Watch and Siri runs.

## Waiting on the owner
- **Each live site, when this branch ships:** run the migration cards (including request-language default, shared details, import inbox, `user-groups-multi`, content-lock sites, `PlannedEndAt`, "Admin sign-in last-used time", "Activity-log clean-up record"); release the groups work to all three sites close together and check who is in "Developers". After release, read the activity log for `auth.csrf_refused`, `auth.session_ended` and `auth.session_timeout`.
- **Request log:** check the live database version, take a backup, read the dry run on `/manage/activity-log`, and approve before any real clean-up.
- **Hand checks:** ProPresenter with `_temp/pp7-hand-test/`; Join live on real sites (report the exact message shown); two-device test (#1339).
- **Before the deletion switch:** the real-database tests must pass once against a real MySQL.
- **Daily deletion call (after the code is live on alpha, beta AND production, since they share one database):** press the accounts database card on `/manage/setup-database`; on `/manage/configuration` under Account deletion press Generate key; add ONE daily job (about 03:15), production address only: `curl -fsS -X POST -H "X-Account-Deletion-Key: <key>" "https://<production address>/account-deletion-run"`; run it once by hand; tick the sites that offer the 30-day option. After restoring a database backup: pause the job, press "Move all waiting deletions back by 30 days", restart it.
- **Apple TV Top Shelf:** needs an App Group in the Apple developer account and a Top Shelf extension target in Xcode (project-file change needs approval). Plan `docs/plans/apple-tv-programme.md`; runbook `appApple/dev-docs/Provisioning-Runbook.md`.
- **#2096:** make the repository private or pay for a history rewrite.
- Create `release-candidate` on GitHub from `main` (blocked for AI tools). Approval is needed for any push to protected branches, pull request, tag or upload.
- Apple release setup: `appApple/dev-docs/Apple-Credentials-Setup-Guide.md`. Keychain recovery tool: disposable VM work is #2319; never run it on this Mac.
- Wiki pages (no local `iHymns.wiki/` folder): Accounts and sign-in, Settings, Set lists, Deleting an account, Public profile, Apple TV, API (`account_delete` `when`), permissions (#1715).
