# Handoff — current state (overwritten each time; the 24 December 2026 version is `.claude/sessions/2026-12-24-HANDOFF.md`)

**Updated:** 2026-12-26 · **Main AI tool:** Claude Code · **Working branch:** `chore/llm-rules-v3.8.0` (HEAD is the commit that carries this file; code last changed in `66c8ed70`) · **Standards that apply:** B1–B4, B6, B7, B8, B9, B11–B14 (web, PHP, MySQL, Swift; Android/Kotlin later)

## PICK UP HERE
- **State:** the simpler Apple accounts sync (D-060, D-061, #2300; plan `docs/plans/apple-accounts-simple-sync-2300.md`) is built (S1 to S10, last `66c8ed70`). The Apple development team is set in the shared xcconfig (D-062). Second-tool review rounds 1 to 5 are done (D-063, D-064); round 5 still found gaps, so the owner chose to simplify (D-065, plan `docs/plans/signout-edges-simplify-2300.md`).
- **D-065 build (this session):** rule A, a set-list delete is saved when tapped, Undo restores through a receipt: `b59e36cb` (store), `7cce20a4` (screens, worker hold, sign-out). `a72a7c69`: reloading the settings screen no longer saves. Rule B, one `land` writer and `takeOver(userId:)` before any request: `e83b7d29`. Privacy page, WHATS-NEW, CHANGELOG and rule #56 updated in the commit after it. Every new test was proven red by a one-line break (recorded in the commit messages).
- **Next:** (1) one narrow second-tool (Codex) check of only the D-065 build, run by the main assistant: `codex exec -s read-only --effort high -c 'approval_policy="never"' -o <file> "<prompt naming specific files>" < /dev/null`. (2) Hand checks on a device. (3) Two small tracker issues: a settings change made offline is not counted at sign-out; waiting settings changes never expire.
- **Server answer:** `resolution: account` is sent only when the refused copy was stored in Earlier versions; otherwise the device keeps its own copy as a new unsent list.
- **Tests:** Swift only through `bash appApple/Scripts/swift-test-isolated.sh [--filter X]`. The full IHFeatures run is flaky in the Projection and TV suites (#2365, open). `node tools/run-node-tests.js`: all suites pass except `test-apple-testflight-blockers.js`, which fails on the uncommitted Xcode project-file change (not from this work).
- Keep the `iHymnsWatch.xcscheme` and `project.pbxproj` working-tree changes out of commits. Push only with an explicit refspec to `chore/llm-rules-v3.8.0`.

## Done (details: tracker, `CHANGELOG.md`, git log)
- Web accounts programme W0 to W14 (#2300), Apple accounts A1 to A7 and the simple-sync rebuild above, brand and app icons (D-054 to D-057), Apple TV work (#2331), P0 Keychain safety (#2317, #2318; D-040).
- Rules 54 to 56, 61, 62 in `.claude/CLAUDE.md` describe the accounts design.

## In flight / not reviewed
- Almost all Apple accounts work has **not been reviewed by a second AI tool** (Codex review owed, A6).
- Public-domain gating (#2280), iPhone Duo (#2283), editor safety (#2286), Apple blockers and screenshots (#2275, #2278, #2282), local checks (#2272), Apple release flow (#2273), tags and releases (#2270): see the 24 December handoff and the tracker.
- **NOT RUN:** real MySQL tests (daily deletion run, claims, locks); Simulator, device, VoiceOver and live-server runs of the Apple account screens; real Apple TV, Watch and Siri runs.

## Waiting on the owner
- **Before the deletion switch:** the real-database tests must pass once against a real MySQL.
- **Daily deletion call (after the code is live on alpha, beta AND production, since they share one database):** press the accounts database card on `/manage/setup-database`; on `/manage/configuration` under Account deletion press Generate key; add ONE daily job (about 03:15), production address only: `curl -fsS -X POST -H "X-Account-Deletion-Key: <key>" "https://<production address>/account-deletion-run"`; run it once by hand; tick the sites that offer the 30-day option. After restoring a database backup: pause the job, press "Move all waiting deletions back by 30 days", restart it.
- **Apple TV Top Shelf:** needs an App Group in the Apple developer account and a Top Shelf extension target in Xcode (project-file change needs approval). Plan `docs/plans/apple-tv-programme.md`; runbook `appApple/dev-docs/Provisioning-Runbook.md`.
- **#2096:** make the repository private or pay for a history rewrite.
- Create `release-candidate` on GitHub from `main` (blocked for AI tools). Approval is needed for any push to protected branches, pull request, tag or upload.
- Apple release setup: `appApple/dev-docs/Apple-Credentials-Setup-Guide.md`. Keychain recovery tool: disposable VM work is #2319; never run it on this Mac.
- Wiki pages (no local `iHymns.wiki/` folder): Accounts and sign-in, Settings, Set lists, Deleting an account, Public profile, Apple TV, API (`account_delete` `when`), permissions (#1715).
