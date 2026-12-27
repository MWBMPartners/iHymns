# Handoff — current state (overwritten each time; the 24 December 2026 version is `.claude/sessions/2026-12-24-HANDOFF.md`)

**Updated:** 2026-12-26 · **Main AI tool:** Claude Code · **Working branch:** `chore/llm-rules-v3.8.0` (HEAD is the commit that carries this file; code last changed in `66c8ed70`) · **Standards that apply:** B1–B4, B6, B7, B8, B9, B11–B14 (web, PHP, MySQL, Swift; Android/Kotlin later)

## PICK UP HERE
- **State:** the simpler Apple accounts sync (D-060, D-061, #2300; plan `docs/plans/apple-accounts-simple-sync-2300.md`) is fully built: S1 `9b1ce5c8`, S2 `7ebfba12`, S3 `c322a75c`, S4 `97e04a80`, S5 `6e518844`, S6 `5b1e5c16`, S7 `8b8dc18c`, S8 `05262a83`, S9 `b9d14e74` (Connecting line, "Not saved" label, plainer device-items wording), S10 `66c8ed70` (old queues, hold, set-aside box and old-table code deleted; the four old tables are dropped on open only when every old row has a new one), S11 (changelog, What's New, privacy paragraph, rules #54/#56/#62, this file).
- **Review round 1 (Opus) fixed:** the seven findings S1 to S7 plus extras tests (see `CHANGELOG.md`, "Follow-up to the Opus review").
- **Second tool (Codex) review, round 1 of 3:** nine findings, all fixed in the commits after `9257f842` (see `CHANGELOG.md`, "Second-tool review of the simpler account sync, round 1"). Found, not done: a repeat request can be lost if the run it joined fails or pauses; other lows from the Opus list.
- **Second tool (Codex) review, round 2 of 3:** four round 1 fixes passed (2, 6, 7, 8); the six remaining points are fixed in the commits after `394130ce` (see `CHANGELOG.md`, "round 2"). Not run: the PHP version-save tests need a real MySQL.
- **Round 3 (owner approved one more round, D-063):** two points fixed (see `CHANGELOG.md`, "round 3").
- **Round 4 (owner approved a fifth round, D-064):** two points fixed (see `CHANGELOG.md`, "round 4").
- **Next:** (1) Codex check of only the round 4 fixes. Run Codex from the repo: `codex exec -s read-only --effort high -c 'approval_policy="never"' -o <file> "<prompt naming specific files to read with cat/sed>" < /dev/null`. (2) Hand checks on a device. (3) Tracker issue for remaining lows.
- **Server answer:** `resolution: account` is sent only when the refused copy was stored in Earlier versions (plan section 5); without it the device keeps its own copy as a new unsent list.
- **Tests:** Swift only through `bash appApple/Scripts/swift-test-isolated.sh [--filter X]`. The full IHFeatures run has about 16 to 23 failures in the Projection and TV suites that pass when run alone (#2365, open). `node tools/run-node-tests.js`: all suites pass.
- Keep the `iHymnsWatch.xcscheme` working-tree change out of commits. Push only with an explicit refspec to `chore/llm-rules-v3.8.0`.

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
