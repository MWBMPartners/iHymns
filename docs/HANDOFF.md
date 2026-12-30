# Handoff — current state (overwritten each time; the 24 December 2026 version is `.claude/sessions/2026-12-24-HANDOFF.md`)

**Updated:** 2026-12-30 · **Main AI tool:** Claude Code · **Working branch:** `chore/llm-rules-v3.8.0` (HEAD is the commit that carries this file; others commit here too) · **Standards that apply:** B1–B4, B6, B7, B8, B9, B11–B14 (web, PHP, MySQL, Swift; Android/Kotlin later)

## PICK UP HERE
- **Order of work (D-199):** backend and web/PWA gaps first; then the Apple app up to standard; then real-use testing and TestFlight; then full launch; then Android (based on the Apple app, maybe not for several rounds); then other platforms.
- **Live:** Find Duplicates ticks no song by default, on main, beta and alpha (#2464 to #2466). Stricter rules for sent-in lyrics are merged on all three too (#2467 to #2469).
- **What's New** is current, headed 1.9.0 (the squash title for that release is `feat:` without `!`). Decisions run to D-199.
- **Built and checked (#2441):** linked details steps 9c to 11 (compare, planner, apply, undo, API) plus accept-a-difference; import media fixes and D-196; the `229f4eff` timing fixes. No screen yet for linked details.
- **Built, not reviewed (#2441):** title-and-words plan steps 5 and 6 (a second yes to merge different words; auto-link lists before it links). Steps 7 to 11 not built (`docs/plans/title-and-words-matching-2441.md`).
- **Book import (#1766, `docs/plans/book-import-inbox-1766.md`):** steps 3a to 3f built and checked. 3g (corrections, review list, D-185) built and checked; the running-order fix from that check (approving moves running orders with their sections, and asks before emptying one) and the public-domain warning flag (D-198) are built, not yet checked. Not yet reviewed: `ec8595c6`, split and join (`63ce2b6f`; our reading, not an owner decision, plan 4.7). Next: 3h (new and hidden books), 3i (guard and documents). No screen uses the inbox yet. Open: #2475 to #2478, #2490 (small findings), #2489 (the editor has the same running-order gap).
- **ProPresenter Album tags (#2486, D-197):** steps 1 to 3 built and checked (plan `docs/plans/propresenter-album-text-2296.md`); steps 4 to 9 not built. Release album tags wait on #2487.
- **Also built on this branch, not yet live:** ProPresenter fixes (#2452, #2296), Go Live, notch and set-list fixes, analytics privacy, locked words kept out of search and previews (#2454), new editor gaps (#2453), old Song Editor removed (#1601, D-173), shared details steps 2 to 6 (#2441), lock switch (D-179), export rule steps 1 to 9 (#2439; switched off, 4 to 9 not reviewed; steps 10 to 12 and M0 to M10 not built, #2479). Then: website #2291 #2377 #2297, admin #2375 #2294 #2295 #2405; one Codex review last (D-100). No pull request before local checks pass (D-165). Push only with an explicit refspec to `chore/llm-rules-v3.8.0`.
- **Tests:** database tests need `docker start ihymns-test-mariadb` and `IHYMNS_TEST_DSN`. `test-song-save-whole-rollback.php` fails on that container (`innodb_snapshot_isolation`). Some tests use fixed database names, so two full runs at once give false failures. Swift only through `bash appApple/Scripts/swift-test-isolated.sh`; the IHFeatures run is flaky (#2365). `test-apple-testflight-blockers.js` fails while the Xcode project file has uncommitted changes. Keep those (`iHymnsWatch.xcscheme`, `project.pbxproj`) out of commits.
- **NOT RUN:** live servers, phones and devices, VoiceOver, Codex review; real browsers, except five offline-download checks in Edge.
- **Older work, still open:** website offline downloads (#2433, #2432); screenshot blocking in the apps and Apple offline steps A0 to A7 not built (#2418, #2416); groups and access (#2419, #2425, #2426, #2430); web sessions steps 8 to 11 (#2395); request-log clean-up never run on real data (#2401); the #2300 sign-out fix re-check result is unknown; Apple song screen next step is `docs/plans/apple-ux-review-2382.md` step 2 (#2394); Apple accounts follow-ups (#2300: a theme chosen before first sign-in is not copied to the account until next changed; waiting settings changes have no 30-day limit).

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
