# Handoff — current state (overwritten each time; history is in `.claude/sessions/`)

**Updated:** 2026-12-22 · **Main AI tool:** Claude Code · **Standards that apply:** B1–B4, B6, B7, B8, B9, B11–B14 (web, PHP, MySQL, Swift; Android/Kotlin later)

## Where the work is
- **Working branch:** `chore/llm-rules-v3.7.0` (local only, not pushed), branched from `alpha` at `ec339be2`.
- **On it (#2271):** machine rules copied into `.llm-rules/` (v3.7.0), D-010 (tag every release), model-tier and handoff-location decisions.
- **Local-only branches kept:** `chore/standing-rules-and-fixes` (10 commits not on alpha, e.g. #2111, #2125), `chore/native-xcode-20261022` (6 old commits), `backup/alpha-before-sync-2026-11-29`.

## In progress
- Local checks on the owner's Mac (#2272) (PHP, JS/CSS, Swift, Kotlin, SQL, workflows, secrets) so GitHub checks are only a backstop.
- Local Apple release from this Mac (#2273): DMG, TestFlight, GitHub (Android later).
- Tags and GitHub Releases for every release (#2270, D-010): plan first, then change the workflows.

## Waiting on the owner
- Create the `release-candidate` branch on GitHub from `main` (blocked for AI tools by the settings).
- Approval before any push, pull request, tag or upload.

## Public-domain gating (#2280, D-017..D-020, built in part, not reviewed by a second AI tool)
**Built (commits 2f1925a6, fb968082, 9073a56b, e1b9dd29, 64ea3e05, 69af3c59, b2f65b59, d56d64f9, 5fd8348c):** confirmation columns + migration (not run anywhere); one write core `includes/pd_confirm.php`; entitlement `confirm_public_domain` (admin+); `/manage/public-domain-review` + API `admin_pd_confirm`; scope core `includes/pd_scope.php` (restricted = signed out or no right to copyrighted songs; the tier's copyrighted-songs ability is read live from `tblAccessTiers`, error means restricted, no tier named in code, D-020); `SongData::_visible`, full-song payload, song/audio media bytes, bulk audio manifest, sitemap, songs_index ETag, shared-cache fragments, `X-iHymns-Content-Scope` + `Vary`, `contentScope` in `app_status`/`auth_me`, songbook list/counts, lock-screen title; channel card on `/manage/configuration` (`pd_scope_channels`, default none); Apple Release builds send `X-iHymns-Content-Scope: public-domain` (Info.plist `IHContentScope`). Later commits: 71b91732 (every remaining public song read, guard, Song-not-available placeholders, Live Follow flag, Editor2 confirm line), 6e2cbc51 (PWA cache emptying), 6db2605e (Apple emptying), plus the docs commit that follows.
**NOT DONE (tracked on #2280):** Android (step 10: header, cache emptying; skipped by instruction); second-AI-tool (Codex) review; real-MySQL runs of the migration, SQL predicates and endpoint/media/cache suites (no database exists here, so the SQL was never executed); browser and service-worker runtime checks (PWA emptying, Editor2 confirm line, set-list placeholder were not browser-tested); service worker empties all song caches on a scope change rather than marking entries; Apple Now-Singing live activity not emptied on a scope change; a device's own favourites and set lists are not emptied on a scope change (sign-out clears them as before); no WHATS-NEW bullet yet (the rule is dormant until the owner turns it on; add one then).
**Owner steps at deploy (per environment):** (1) run the "Public-domain confirmation (#2280)" card on `/manage/setup-database`; (2) on `/manage/tiers` set the **Free tier's "Copyrighted" ability OFF** (D-020: a database setting, no migration); also check `Public` is off and which paid tiers keep it on; (3) give admins `confirm_public_domain` (default admin+), then confirm songs on `/manage/public-domain-review` (nothing is auto-confirmed, so store apps show no songs until you do); (4) tick channels on `/manage/configuration` > "Public-domain songs only" (alpha first; production hides copyrighted songs from signed-out visitors and search); (5) make sure the Apple review account holds no licence and is in no organisation.
Pre-existing failing checks, not caused by this work: `tests/test-decision-register.js` (supersede links on D-017..D-021), `tests/test-repo-toplevel.js`, memory limit in `test-ccli-resolver.php` and `test-orphan-inventory.php` under `tools/run-php-tests.php` (both pass with `-d memory_limit=-1`).

## iPhone Duo phases 1-2 (#2283, D-021/D-022, plan `docs/plans/iphone-duo-2283.md`, not yet reviewed by a second AI tool)
**Phase 1 built:** steps 1-10 (commits 97be2cfa..8270ef53): fold-aware `IHAdaptivePair`/`IHFoldInfo`, one `.sidebarAdaptable` shell, list-and-song split per section, toolbar priorities, set list/songbook/compare pieces.
**Review fixes + phase 2 (commits 342b1ec9, 3afe2ec7, 74811e46, a9146590, plus the step-12 commit; keep-place steps: fbdf55fe c70f5c07 5e754141 ba282a84 67a192ee c2270e5a):** GitHub Apple check needs stable Xcode 27.1+ (fails loudly otherwise; workflow never run on GitHub). Saved paths: deep links, intents and Spotlight open a song IN PLACE in a list section (path survives opening/closing a Duo). **Taps (design A, D-023):** a tap on a list row or Home/Songbook card sets the section's selection (`SectionRoute`); the song side shows it and `@SceneStorage("ihymns.place")` keeps it across Duo open/close and Home; force-quit forgets it. Back while closed clears the pick. Non-song deep links still use the sheet. Bars: the tab-bottom accessory is NOT drawn beside the vertical tab strip, so now-playing/live banner are a bottom safe-area strip; one app-wide song sheet. One sidebar button on iPad. Reading spread (`SongCompanionView.swift`, `SongDetailView+Spread.swift`): Spread button on wide screens only when a companion (sheet music, translation, details) exists; it hides the list column. Step 12: Live Follow status floats over the words (overlay); TV remote splits song/line controls from display/look/mirror cards; the host console is a List section (arrangement view not allowed there) so it is unchanged. UI-test target `iHymnsUITests` (`appApple/UITests/DuoPoseTests.swift`, hand-edited into the project) sets hinge poses on the **iOS 27.3** Duo sim `A3871C53-A3CA-49E6-A2AD-4A3C4F5D8429` (27.2 Duo cannot set a hinge).
**SEEN running (UI tests, 27.3 Duo, all 5 pass; iPad 1 pass):** song kept across closed/flat/half-open/closed; tap after link shows tapped song; now-playing and live bars visible clear of the tab strip; spread with words + translation/details companion; no spread without companion; one sidebar button on iPad. **Only compiled:** step 12 views (never seen), sheet-music companion (demo has no PDF; translation demo points at another song), Mac/Vision/Watch/TV builds of the new files (they build). `swift test`: 197 tests pass; it prints a note "IHLiveTests reported failures" with no failing test named (not investigated; likely pre-existing). `loc-budget.sh` prints a `wc` directory error (not investigated). Real device behaviour unknown.
**Not started:** phase 3 (13 projector/AirPlay, 14), step 16 docs, 17 screenshots/store text. Songbooks stays two panes (owner).


## Apple native readiness (phase 0 survey, 2026-12-21)
- Xcode 27.3 on macOS 27.3; all SDKs installed (iOS, tvOS, watchOS, visionOS, macOS). CoreSimulator self-updated during the survey; `xcodebuild -list` now works.
- Targets: iHymns (iPhone/iPad/Mac/Vision families 1,2,7), iHymnsTV, iHymnsWatch, iHymnsWidgets. Bundle IDs `app.ihymns`, `.watchkitapp`, `.widgets`.
- Gaps: no app icon anywhere in `appApple/`; no App Store Connect key or `~/.config/ihymns/apple-release.env` yet; TestFlight workflow off; `check.sh release` never run for real; one valid code-signing identity found.
- Tracked in the Apple v1.0 milestone and board #18; see the issues after #2273.

## Apple blockers fixed in phase 2 (#2278, not yet reviewed by a second AI tool)
Watch companion key, iPad/iPhone orientations, Mac sandbox entitlements + music category + hardened runtime, privacy manifests (main + TV), placeholder widget removed, server per channel (`IH_API_CHANNEL`, alpha dev / beta / rc / main), Mac + Vision lanes and `release rc`, alpha to internal AND external group (D-016, names from `TESTFLIGHT_*_GROUP` in apple-release.env), GitHub Apple workflows manual-only. Guard: `tests/test-apple-testflight-blockers.js`. Not run: fastlane lanes (not installed), any signing or upload, Mac sandbox behaviour at runtime, `deliver` platform values `xros`/`osx`.

## Apple screenshots (#2275, commits 76e91293 and 6efdea8d, not yet reviewed by a second AI tool)
31 store screenshots in `appApple/fastlane/screenshots/en-US/` (iPhone 18 Pro and Pro Max, iPad 13, Mac, Apple TV, Vision), made by a Debug-only demo mode with public-domain hymns (Release has none of it; checked). Not covered: Apple Watch screenshots (launch crash now fixed, #2282; screenshots still to take), iPhone Duo (simulator gives no screenshot), Apple TV Search/projection. Needs the owner: confirm the hymn dates in the README (D-017). Also fixed a launch crash (`RootContainerView` environment order). Regenerate: see `appApple/fastlane/screenshots/README.md`.

## Watch launch crash fixed (#2282, not yet reviewed by a second AI tool)
Cause: the WatchConnectivity send-failed callback was written inside a main-thread class, so Swift asserted main-thread when the phone link called it on its own queue (watchOS 27.0 simulator, phone not reachable). Fix: handlers built in a `nonisolated` function in `WatchRemoteController.swift`. Proved on the watchOS 27.0 simulator: crashed before, runs after. Guard: `tests/test-apple-launch-crash-shapes.js` (also covers the #2281 environment-order shape).

## Waiting on the owner (Apple)
- Add the four `TESTFLIGHT_*_GROUP` names to `~/.config/ihymns/apple-release.env`; create `rc.ihymns.app` on the server.
- Create the App Store Connect key, settings file, Apple Distribution certificate and TestFlight groups: `appApple/dev-docs/Apple-Credentials-Setup-Guide.md` steps A1-A7.
- Note: `Apps/*/Assets.xcassets` do not exist yet, although the project names `AppIcon`; the icon phase (#2274) must add catalogs and wire them into the project.

## Apple phases (commit and update this file after each)
0 survey (done) · 1 icons (#2274, committed 5ec4fed2; macOS, iOS+Watch, tvOS builds pass; visionOS build also passes; package builds NOT RUN) · 2 platform readiness fixes (#2278: upload blockers fixed in commits 82e3fd92..0e058445; remaining polish items from the audit still open) · 3 screenshots (#2275) · 4 store text (#2276: written and committed in 7f9f6918 and 18b8b94d; `appApple/fastlane/metadata/`, `appApple/dev-docs/app-store/`, `appApple/Scripts/check-store-text.sh`; NOT submitted, not reviewed by a second AI tool; blocked from submission until #2280 makes store builds public-domain only) · 5 channel release scripts and a dry run (#2277).

## Local checks (#2272)
`tools/local-check.sh fast|full|list` exists and is mutation-proven for PHP and JS (a deliberate syntax error turns it red). Pre-push hook support is opt-in: `git config ihymns.localCheckOnPush true` (needs `git config core.hooksPath tools/githooks`). phpstan, stylelint, ktlint, detekt and sqlfluff were installed with Homebrew on 2026-12-21 (owner agreed). PHPStan (level 0) and Stylelint pass on the whole tree; Kotlin steps are advisory until older findings are cleaned; sqlfluff skips schema.sql (too big). Semgrep's PHP rules need the network the first time.

## Next
1. Plan and build `tools/local-check.sh` (fast mode on pre-push, full mode on request).
2. Plan the Apple local release flow on top of `appApple/Scripts/` (check/release exist from #2216).
3. Plan tags and releases (#2270), including how the never-resetting build number sits with tags.
4. Review the 10 local commits on `chore/standing-rules-and-fixes` and port what alpha still lacks.

## Tracker
Issues #2270 (tags), #2271 (rules), #2272 (local checks), #2273 (Apple releases from this Mac) are in the milestones *Pre-release hardening & compliance* and *Apple v1.0*. There is no GitHub Project board for iHymns yet; ask the owner whether to create one.
