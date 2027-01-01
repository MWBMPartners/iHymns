# Handoff — current state (overwritten each time; the 24 December 2026 version is `.claude/sessions/2026-12-24-HANDOFF.md`)

**Updated:** 2026-12-31 · **Main AI tool:** Claude Code · **Working branch:** `chore/llm-rules-v3.8.0` (HEAD is the commit that carries this file; others commit here too) · **Standards that apply:** B1–B4, B6, B7, B8, B9, B11–B14 (web, PHP, MySQL, Swift; Android/Kotlin later)

## PICK UP HERE
- **Stages (D-199, D-207):** GitHub milestones 1 to 8 and project board #18 (`tools/roadmap-sync.py check` must be all zeros). Owner to switch on "Auto-add to project" and review `docs/plans/roadmap-ideas-for-review.md` (D-209).
- **Live on all three sites:** restore repair (#2375, #2491, both parts), editor section and running-order fixes, duplicate-merge fix. Backport workflow repaired on main (D-223); its conflicts are #2541–#2543. MP-1151 still to be fixed by the owner.
- **Running now (1 January):** built and checked, not released: merge that never deletes (#2508, to cef6dd43), lines per slide (#2569, to 73a49d65; open a 2-line export in ProPresenter before release). Collections export (#2570): built and checked. Fixed and checked: #2568, #2575, #2578, #2574 item 13, admin page fixes (ef38b03c..4a8b9930). #2436 checked (no serious faults). Book reading (#2546, #2458) built and checked. Merge copy points (#2572, 1-10, 15, 16) built and checked (aea98214). Musician and link fixes (#2582) checked; being ported to the four branches, then checked, then requests (D-250, D-251). Apple #2580 being re-checked. Being fixed: a musician save losing details. Admin page security fixes are live on all four branches (#2584 to #2587). Next: the musician data fix to all four with the public musician page link check (D-250), once checked. Queue plan: docs/plans/queue-2027-01.md. Released sites can still delete details on merge. Done, checked, not released: book import step 5, Title Case (run its card, again if already run), follow-up fixes, D-236/D-237. Live on all four branches: #2513, #2560. No deploy by hand on an older branch.
- **Do not yet:** run the empty-section card (#2506), run the title clean-up (#2544), or switch an imported songbook on (#1766, until all three sites have the code).
- **Built on this branch, not released:** restore/delete confirmation word and folder choice, same-origin check on api.php, linked songs (#2441), Apple app icon, backup encryption (#2521, switched off), admin pages pausing during a restore, Title Case (#2544), book import steps 4 and 5a to 5c (reviewing songs, proposed corrections, removing a withdrawn book's words), log and high-contrast fixes.
- **Small points worked through (31 December):** #2448, #2508, #2512, #2518, #2540, #2555 have their plain items fixed on this branch (not reviewed); what is left is written on each issue. #2519 needs real data (D-183); #2566 is fixed here and closes when released.
- **Next:** #2457–#2459; #2513, #2537, #2546–#2551; #2291, #2294, #2295, #2297, #2298, #2377, #2393, #2394, #2405, #2416, #2418, #2423, #2434, #2435, #2436, #1339; tags (#2270). Codex review once at the end (D-100).
- **Android (later, last):** epic #2545; one build for Google, Fire and AOSP (D-229, D-230). Vega OS separate, later.
- **Tests:** database tests need `docker start ihymns-test-mariadb` and `IHYMNS_TEST_DSN`; some need 1 GB of PHP memory; #2549, #2550 list known unreliable ones. Live database is MySQL 8.4. A copy of real data (anonymised) is in container `ihy-real-mysql`; remove it only with approval. Swift only through `bash appApple/Scripts/swift-test-isolated.sh`.
- **Rules:** no pull request before local checks pass (D-165); push only with an explicit refspec to the working branch; the owner moves releases to the public site (D-208).
- **NOT RUN:** real browsers for the new screens, live servers, phones and devices, VoiceOver, Codex review.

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
