# Apple Native Universal App — programme state record

## 2026-11-29 — the Xcode project is now tracked; XcodeGen is no longer used

`appApple/iHymns.xcodeproj`, its shared schemes, Info.plists and entitlements are source, edited in Xcode (decided
2026-10-22, being brought onto current `alpha`; nothing pushed). Every mention below of XcodeGen, `project.yml` or a
generated project is history. Details and what was checked: `appApple/dev-docs/Native-Xcode-Migration.md`.

## 2026-11-24 — one sign-in per device, Apple side built (PR 3b, branch `claude/account-pr3b`, rule #56)

Steps I1 to I6 of `.claude/account-profile-pr3-plan.md` are built, with Swift tests, but **nothing was compiled or run**: the sandbox has no Swift toolchain, so CI (`apple.yml`, macOS) is the first compile. Expect to fix compile errors there. The Node guards `tests/test-apple-*.js` read the source and passed. What a person can see: the Account screen has "Sign Out Everywhere" and "Sign in automatically on my other Apple devices" (only where the site has the switch on); signing out asks first if some changes did not reach the account (only where the new account sync is on); five settings follow the account. Still no app icon and no signing (#2100, #2101), so there is still no TestFlight build. Checks only a real device can do are in plan section 5.


> **This is NOT the session handoff.** There is exactly ONE session handoff and it lives at
> `.claude/sessions/<date>-HANDOFF.md`; read that first to find out where work stopped.
> This file is narrower: the standing state of the **Apple native programme** — what shipped,
> what is waiting on the owner, and how to resume that programme specifically without re-planning.
>
> Renamed from `apple-native-handoff.md` on 2026-08-01. Two documents both called "handoff" meant a
> resumer could open either and believe they had the whole picture; the owner asked for one.
> Apple-programme content last updated 2026-07-07 — **and largely superseded. A dated correction
> block sits immediately below this note (2026-09-07); read that before anything else in this file.**


---

## ⛔ CORRECTION — 2026-09-07 — most of this file is out of date, read this first

**Everything below the next heading was written on 2026-07-07/08 and much of it is no longer true.**
It was re-checked on 2026-09-07 by reading the tree, querying GitHub and probing the live site — not
by trusting any document, this one included. Where a claim below is wrong, the original text has been
left in place and flagged rather than quietly reworded, so the drift stays visible.

The single biggest thing to know: **the Apple app has never been uploaded anywhere.** Not to
TestFlight, not to the App Store. The reasons are now tracked under epic **#2105**.

### What was believed vs what is actually true

| # | This file says | Actually true on 2026-09-07 | Evidence |
|---|---|---|---|
| 1 | The work is "all local/unpushed/no-PR" on branch **`feat/apple-universal`**, "44 commits ahead of alpha". | **All merged long ago; that branch no longer exists.** 72 commits have touched `appApple/`, most recently 2026-09-05. | `git ls-remote --heads origin` returns only `alpha`, `archive/alpha`, `beta`, `main`. |
| 2 | "**NEXT ACTION**: Cut `feat/apple-universal` … Build P0-1 (XcodeGen project) + P0-2 (iHymnsKit scaffold)". | **All of Phase 0, Phase 1, the deferred backlog and Phase 2 are built.** 451 Swift files, ~69,500 lines, 1,067 tests. Following those five steps would recreate work that already exists. | `find appApple -name '*.swift' \| wc -l` → 451. |
| 3 | The backend-for-Apple PHP is on `alpha` only and "must reach the web docroots … before the native app can authenticate". | **On `main` and `beta` too, and live in production.** | `git show origin/main:appWeb/public_html/api.php` contains `auth_apple`, `account_delete`, `analytics_ingest`, `apns_register`, `access_tiers`. `curl https://ihymns.app/api?action=app_status` → HTTP 200. |
| 4 | Universal Links are unprovable because the AASA file "serves the `TEAMID` placeholder today". | **All four hosts *and* Apple's own cache serve the real identifier `Y5XK559SV9.app.ihymns`.** | `curl` against `dev.`, `beta.`, `ihymns.app`, `www.ihymns.app` and `app-site-association.cdn-apple.com/a/v1/ihymns.app` — all HTTP 200 with the real value. |
| 5 | "**GitHub org already has the Apple secrets** (APPLE_CERTIFICATE/…/ASC_API_KEY/ISSUER/KEY_ID) → use direct-cert-import Fastlane". | **Not at repository level** — `gh secret list` shows only the SFTP and opcache secrets. The one real archive attempt (2026-07-10) failed with `No Accounts` and `No profiles for 'app.ihymns' were found`. ⚠️ **Organisation level could not be checked** (`HTTP 403: You must be an org admin`), so confirm rather than assume. | #2101. |
| 6 | (Not mentioned at all.) | **The TestFlight pipeline is switched off.** `APPLE_DEPLOY_ENABLED` is unset, so the build-and-upload job is skipped — while the run still shows a green tick, because the guard job succeeds. | #2101. Run `31958364727`, 2026-08-16: `Build + upload (Fastlane): skipped`. |
| 7 | (Not mentioned at all.) | **There is no app icon.** Not one image file exists anywhere under `appApple/`. App Store Connect refuses an upload without one. This is the hardest blocker and it appeared in no document before now. | #2100. |
| 8 | "488 tests" (and "333", "375", "449", "495" earlier in the same file). | **1,067 tests across 156 suites.** | `grep -rhoE '^\s*@Test' appApple/Packages/iHymnsKit/Tests/ \| wc -l`. |
| 9 | The comment in `RootContainerView.swift:73` — "tvOS/watch keep `PhaseZeroSkeletonView`". | **Stale.** All three app shells render real views (`RootContainerView`, `TVRootView`, `WatchRootView`); `PhaseZeroSkeletonView` is now dead code that nothing instantiates. | Read the three `@main` files under `appApple/Apps/`. |
| 10 | (Implied throughout — "PHASE 1 COMPLETE", "all client parity".) | **Four Phase-1 issues were reopened on 2026-08-01** after an audit found their "ALL COMPLETE" checklists false: **#180** (no presentation auto-scroll, no reading-progress indicator, lyrics freely copyable), **#181** (no tag screen, no batch operations, no set list duplicate, no import/export, no macOS printing), **#182** (no global font size, no default songbook, no Reduce Motion/Transparency), **#190** (legal pages are not bundled offline). Those audits are current and correct. | The reopening comments on each issue. |

### Things this file gets right and that are still true

- Phase 0, Phase 1 and Phase 2 are genuinely built, and the CI build is genuinely green — run
  `33973411634` (2026-09-05) passed every step: quality gates, SwiftLint, the full test suite, the
  macOS app build, the tvOS app build, and the iOS and watchOS package cross-compiles.
- The architecture described in the strategy document is the architecture that exists: four thin app
  shells over one shared Swift package, XcodeGen-generated project, Swift 6 strict concurrency,
  minimum OS 26 everywhere.
- The owner-provisioning list is still the right list, and
  `appApple/dev-docs/Provisioning-Runbook.md` §1 is still accurate *as a procedure* (its §2 status
  claims are not — that file carries its own correction note).
- `#1412`'s OpenDyslexic fonts really are bundled, and the CarPlay entitlement really was granted.

### How to actually resume the Apple programme

Read **epic #2105** first, then #2100 (app icon) and #2101 (deploy switch) — in that order, because
turning the deploy switch on before the icon exists means the first upload is rejected. Do not follow
the "HOW TO RESUME" line or the "NEXT ACTION" section below; both describe a starting point that was
passed months ago.

---
## ▶ HOW TO RESUME AFTER QUOTA RESET (paste this one line)

> ⚠️ **DO NOT PASTE THE LINE BELOW (noted 2026-09-07).** It names branch `feat/apple-universal`,
> which no longer exists, and describes the work as unpushed with no pull requests — it was all merged
> months ago. Its test count and its "next steps" are both wrong. Kept verbatim only so the drift stays
> visible. To resume, read epic **#2105**, then **#2100** and **#2101**.
> **"Resume the Apple native app build — read `.claude/apple-native-status.md`, don't re-plan, autonomously continue (don't ask each step), NO PRs without consent. PHASE 0 IS DONE (#1393–#1401). PHASE 1 IN PROGRESS on `feat/apple-universal`: DONE = #180 song display, #1436 search, #1437 songbooks browse, #183 SOTD+Home, #1398 login/account, #181 favourites+setlists, #182 Settings, #1412 dyslexia+CVD/theme modes, #188 a11y, #187 offline caching+storage UI, #184 audio/PDF/MIDI/MusicXML media, #186 Universal-Links deep-link routing + sharing + Handoff, #185 nav/UX consolidation, #189 consent-gated analytics (no-ATT), #190 onboarding+help/legal/acknowledgements (333 tests, 0 lint, macOS BUILD SUCCEEDED) + backend #1401/#1402/#1403. **★★ PHASE 1 + THE #1438–#1450 BACKLOG + THE PHASE-1 REVIEW GATE + ALL ACTIONABLE FOLLOW-UPS ARE COMPLETE** (all client #180–#190/#1412 + backend #1401/#1402/#1403/#1448 + 12 backlog + review-gate fixes + follow-ups #1451/#1452/#1453/#1454/#1455/#1457/#1460; **488 tests, 0 lint, macOS BUILD SUCCEEDED**; all local/unpushed/no-PR; 44 commits ahead of alpha, 61 platform-apple issues closed). NEXT = OWNER decisions only, nothing left to autonomously build: (1) **deploy/promote** the backend-for-apple PHP (#1401/#1402/#1403/#1448/#1452/#1453) to live docroots; (2) **owner provisioning** (SIWA Key ID+`.p8`, OpenDyslexic OTF, real Team ID, App-Store-Connect + CarPlay long-leads per `apple-native-owner-runbook.md`); (3) **on-device/simulator testing** (#1458; local CoreSimulator is Xcode-26.6-skewed); (4) **owner-decision follow-ups** #1456 (server stats — conflicts with anonymous-analytics privacy model), #1459 (review residuals), #1461 (web `/compare` route needs a web comparison feature first); (5) full Wiki/README/CHANGELOG sync at promotion time. Then the Phase-1 dev-team-review gate. Verify each via swift build/test + `xcodebuild -sdk macosx` (simulator can't run locally — CoreSimulator is a point-release behind; macOS build is the proof)."**

## 🆕 2026-08-03 — #1752 catalogue-expansion decode/render (on `claude/wave3-fixes`, NOT `feat/apple-universal`)
The #1741 catalogue expansion reached the Apple client (commit `a35ddcd0`), landed on the pre-merge
`claude/wave3-fixes` branch alongside the rest of the epic (NOT the Apple-programme branch):
- **`SongDetail`** now decodes `subtitle`/`disambiguation`/`firstPublishedYear`/`copyrightYears`/
  `copyrightHolder` + `externalIds` (`[SongExternalId]`), all Optional/`decodeIfPresent` (pre-#1750
  payloads + persisted `CachedSongDetail` blobs still decode). Rendered: disambiguation + subtitle
  header, a rights section (first-published + PD-wins-over-© copyright), externalIds in the authority
  disclosure. One shared `CopyrightDisplay.swift` fold (also used by `Work`).
- **`Work`** decodes the nine P4b keys; **`CreditPerson`** gains `identifiers` (IPI/ISNI) — and the
  client **switched the frozen `credit_person` action → canonical `musician`** (envelope key too).
- **`/musician/` deep link now resolves** (was the one AASA-claimed path bouncing to Safari);
  `CanonicalURL` emits `/musician/`.
- Web side (the only server change): `SongData::getMusician()` now emits `identifiers` (existence-gated).
- ⚠️ **NOT compiled** here (no Swift toolchain on `claude/wave3-fixes`'s env) — source-reviewed +
  guarded (`tests/test-native-identity-contract.js`) + the web half live-probed; `swift test`/Xcode is
  a tracked pre-merge step. Fixture is hand-edited pending #1759's live refresh.
- Deferred (filed): **#1756** Android Phase-2 API client, **#1757** native Tune screen + `?action=tune`,
  **#1758** alias-route Universal Links, **#1759** fixture refresh.

## 🔄 PHASE 1 PROGRESS (2026-07-07)
DONE on `feat/apple-universal` (local commits, no PRs): **#180** song display (chords toggle, metadata/credits, per-line translations, works panel, related songs), **#1436** search (+ by-number `CatalogueNumberQuery`, recent searches), **#1437** songbooks browse (official/unofficial badge, series, Collections), **#183** Song-of-the-Day + Home, **#1398** login screen + AccountView, **#181** favourites + setlists (private CRUD + LIVE share, offline queue), **#182** Settings screen (theme + CVD + privacy/analytics consent + account + DEBUG env picker; `IHSettingsStore`/`SettingsViewModel`; app-wide `.preferredColorScheme`; commit `f2ef6c42`), **#1412** dyslexia-friendly reading mode (`IHReadingMode` env + `IHLyricTypography` wiring; light/dark/CVD half via #182; **OpenDyslexic OTF not bundled yet** — `Font.custom` falls back to system + increased spacing, FONT-PENDING note in code; commit `45c9e925`), **#188** a11y (VoiceOver heading-rotor traits + audit of the strong existing coverage; commit `a2a204b0`; deferred high-contrast palette tokens + device VoiceOver sweep → **#1438** `for consideration`), **#187** offline caching + data management (GRDB migration v4 `saved_song` table caching the full `SongDetail`; "Save for Offline" toolbar toggle; `.offline`/`.maintenance` read-fallback → cached copy + "showing saved copy" indicator; "Storage & Offline" Settings screen — size, per-song swipe-remove, remove-all; commit `a458d9d8`; deferred songbook-level "save all" → **#1439** `for consideration`), **#184** media (real backend contract = `SongDetail.media[].streamUrl` → `/song-media/<id>` served by `appWeb/public_html/song-media.php`, gated by dormant `checkContentAccess()`; `kind` = `audio|sheet-music|midi|musicxml`; audio streams w/ HTTP Range, others are attachment downloads). Shipped: AVFoundation audio player (state-machine tested), PDFKit sheet-music viewer, MIDI/MusicXML download+`ShareLink` w/ path-traversal-sanitised filenames, a "Media" card on `SongDetailView`, `UIBackgroundModes: audio` in `project.yml`; commit `862834c2`; deferred → **#1440** offline media caching, **#1441** persistent now-playing bar, **#1442** watchOS/tvOS bg-audio Info.plist keys. **280 tests, 0 lint, macOS BUILD SUCCEEDED.**), **#186** sharing + deep links (routes verified byte-for-byte vs `appWeb/public_html/index.php`: `/song/<SongId>` `/songbook/<abbr>` `/songbooks` `/setlist/shared/<hex>` → typed destinations; `/work/<slug>` + `/person/*` `/live/*` = AASA-claimed but unrouted → graceful Safari fallback. New: `CanonicalURL` shared builder [IHAppSupport], `SharedSetlistView` [browse/import a LIVE setlist], `DeepLinkDestinationView` [sheet + fresh NavigationStack], `IHymnsApp.onOpenURL`/`.onContinueUserActivity` wiring, `project.yml` Associated-Domains + `activitycontinuation` entitlement, `SongDetailView` Handoff via `NSUserActivityTypeBrowsingWeb`, `SharePreview` on song/songbook/setlist shares; commit `c408b821`; deferred native Work/person/Live screens → **#1443**), **#185** nav/UX consolidation (new `IHLoadErrorView` shared retry-error card wired into all 8 loadable screens; pull-to-refresh across all 8 network lists; `SongPagerView` + pure `SongNavigationContext` = real swipe/keyboard-arrow song paging in songbook + setlist lists; `AppNavigationState` + macOS `.commands` menu ⌘1–⌘7/⌘F/⌘/ + `KeyboardShortcutsOverlayView`; **fixed a real bug — the compact `TabView` had no `selection:` binding so nothing could programmatically switch tabs**; commit `fa8da219`; deferred genuinely-new features → **#1444** writer/composer pages, **#1445** song comparison, **#1446** usage-stats dashboard, **#1447** missing-song request form). **310 tests, 0 lint, macOS BUILD SUCCEEDED.** Each issue closed with evidence; epic #895 ticked.
**#189** consent-gated first-party analytics (no ATT) — `IHAnalyticsEvent`/`IHAnalyticsSink` (IHAppSupport, default inert DEBUG log sink) + `@MainActor IHAnalyticsService`, verified no-op when consent OFF, wired into Root/SongDetail/Search; NO backend endpoint yet → **#1448** (client-queued only for now); commit `ddd59f29`. **#190** first-run onboarding (once-only via `IHSettingsStore.hasSeenOnboarding`) + Help + Legal (real `https://ihymns.app/{privacy,terms,help}`) + Acknowledgements (GRDB + OpenDyslexic-OFL-pending) + app version; commit `c5ec061b`; privacy-manifest audit → **#1449**. **333 tests, 0 lint, macOS BUILD SUCCEEDED.**

★ **PHASE 1 COMPLETE** — all client parity (#180–#190, #1412) + backend App-Review blockers (#1401/#1402/#1403). Remaining = the deferred Apple backlog (below) + the Phase-1 review gate + a full standing-tasks doc/Wiki/ProjectBrief/DEV_NOTES sync (deferred through the branch work).

DEFERRED APPLE BACKLOG (work with the right model per task; Fable 5 for the deep-planning ones, sequential):
- ✅ DONE: **#1440** offline media caching (GRDB v5 `cached_media`, files-on-disk, `fdf8246f`) · **#1441** persistent now-playing mini-bar (`7a5a4bc0`) · **#1442** watchOS/tvOS bg-audio Info.plist (`45531860`) · **#1439** songbook Save-All-for-Offline (`SongbookBulkSaveViewModel`, progress/cancel/failure-collect, media opt-in; `8de0a101`) · **#1450** media-cache revalidation (sizeBytes+24h-TTL heuristic, GRDB v6 `lastValidatedAt`, safe-offline; `6aa30d9c`) · **#1449** PrivacyInfo.xcprivacy (4 manifests; only `UserDefaults`/CA92.1 declared, NSPrivacyTracking=false; `72041b30`). **375 tests, 0 lint (201 files), macOS BUILD SUCCEEDED.** New follow-ups **#1451** (CI guard: required-reason API → manifest), **#1452** (backend ETag/Last-Modified on `/song-media/<id>`).
- ✅ DONE (batch 2): **#1443**+**#1444** ONE shared `CreditPersonDetailView` + a `WorkDetailView` + deep-link routing for `/work`,`/person` (Live-join stays Safari-fallback = Phase 2 IHLive); added backend `?action=work` + `?action=credit_person` JSON endpoints (more backend-for-apple PHP on the branch); fixed a real `Work` decode bug + a deep-link nav gap; commit `0a0bf657`. **#1447** missing-song request form wired to the ALREADY-EXISTING `?action=song_request` (#280), linked from search no-results; commit `d908b516`. **389 tests, 0 lint, macOS BUILD SUCCEEDED.** New follow-up **#1453** (web AASA `/person/*` vs `index.php` `/people/<slug>` route mismatch).
- ✅ DONE (batch 3, Fable-planned `apple-comparison-usage-plan.md`): **#1445** side-by-side song comparison (paired-component-row Grid = scroll-sync by alignment, `TabView(.page)` on iPhone, toggleable normalised line-diff [not colour-only], `SongCompareEntryModifier`, pure `SongComparisonEngine`; commit `d38d1516`) · **#1446** LOCAL-ONLY "Your Activity" dashboard (`UsageActivityStore` UserDefaults JSON, `UsageStatsCalculator` pure, Settings→"Your Activity"; confirmed local-only — no consent gate, PrivacyInfo unchanged; commit `64f55772`). **432 tests, 0 lint, macOS BUILD SUCCEEDED.** New follow-ups **#1454** word-level diff, **#1455** shelf compare + `/compare` deep link, **#1456** server-synced stats (#1448-gated), **#1457** Home stat card + Swift Charts.
- ✅ DONE (batch 4, the last two): **#1448** backend `?action=analytics_ingest` (anonymous, `X-Requested-With`-gated, rate-limited, allow-listed event names, NO PII/IP column) + `tblAppAnalyticsEvents` (migration+registry+probe) + a Release-only consent-gated networked `IHAnalyticsNetworkSink` (rechecks consent at flush) closing the #189→#1448 loop; commit `73d6a1e9`. **#1438** high-contrast `Colors.xcassets` in IHDesign (`Accent` + `AccentHighContrast`, WCAG-AA verified 5.15:1/7.03:1) + a custom `\.ihIncreaseContrast` env (SDK's `colorSchemeContrast` is read-only) → `IHColorTokens.accent(increaseContrast:)`; commit `b0b78c4b`. **449 tests, 0 lint, macOS BUILD SUCCEEDED.** New follow-up **#1458** (on-device VoiceOver sweep + Dynamic-Type-vs-manual-scale decision — needs hardware).

★★ **THE APPLE-NATIVE DEFERRED BACKLOG (#1438–#1450) IS COMPLETE.** All of Phase 0 + Phase 1 (client #180–#190/#1412 + backend #1401/#1402/#1403) + the 12-item deferred backlog are shipped on `feat/apple-universal` (local, unpushed, no PRs). 449 tests, 0 lint, macOS BUILD SUCCEEDED throughout.

✅ **PHASE-1 DEV-TEAM-REVIEW GATE DONE (2026-07-08)** — two parallel Opus adversarial reviews (backend PHP + Swift client). **No critical/high defects.** SIWA auth/`account_delete`/all migrations/config card = clean (second-pass confirm). Fixed: analytics rate-limiter counted only successful ingests (MEDIUM A1) + body cap (A3) + 90-day retention purge (A4) → `41c550e2`; SongID path-traversal invariant + `sanitizedFileName` "/" + deep-link host case (all LOW) → `f615df6b` (+5 regression tests, 454 total). Owner-decision residuals (analytics param-value PII, deletion IP residue, `tblLoginAttempts` username/action namespace overlap [pre-existing], deep-link sheet serialization) → tracked in **#1459**.

✅ **ACTIONABLE FOLLOW-UPS DONE (2026-07-08)** — #1453 web `/person`→`/people` alias (`d212b7f0`), #1451 CI privacy-manifest guard (`54ce1c87`), #1452 song-media ETag/304 (`1d0d2273`), #1454 word-level comparison diff (`adff6424`), #1455 shelf "Compare" + app-internal `/compare` deep link (`2067d016`; web route → #1461), #1457 Home "Your Activity" card + Swift Charts (`6b373eaa`), #1460 client ETag conditional-GET media revalidation (`af4abf23`). **488 tests, 0 lint, macOS BUILD SUCCEEDED.**

REMAINING (owner decisions / can't-do-here — nothing left to autonomously build):
- Fresh `for consideration` follow-ups #1451–#1458 (spawned by the backlog work — parked for owner decision per policy; do NOT auto-build, else infinite regress).
- **Deploy/promotion** of the backend-for-apple PHP (#1401/#1402/#1403/#1448) to live docroots via the alpha→beta→main pipeline (owner decision, plan §8) — the app can't authenticate/ingest until then.
- **Owner provisioning**: Apple SIWA Key ID + `.p8` (config UI) + run the migration cards; OpenDyslexic OTF for #1412; real Apple Team ID for live Universal Links (#1401); the App-Store-Connect/entitlement long-lead items in `apple-native-owner-runbook.md`.
- **Device testing** (#1458): on-device VoiceOver + the simulator run (blocked locally by CoreSimulator/Xcode 26.6 skew).
- **Phase-1 dev-team-review gate** + full standing-tasks Wiki/README/CHANGELOG/DEV_NOTES sync — deferred until branch promotion (documenting unreleased branch work early is premature; `.claude/` docs are kept current).
- ⚠️ **OPERATIONAL (2026-07-08): the dev Mac's disk is nearly full** — an agent hit transient `ENOSPC` (~few hundred MB free; ~300GB in `~/Library`). Heavy `xcodebuild`/`swift test`/git runs risk failure/corruption until the owner frees space. Flag before running more build-heavy agents.

## 🔐 BACKEND-FOR-APPLE (PHP in `appWeb/`, rides `feat/apple-universal` per the #1401 precedent)
- **#1401 AASA** (done earlier) — `.well-known/apple-app-site-association.php`.
- **#1402 auth_apple (Sign in with Apple)** + **#1403 account_delete** — DONE (2026-07-08), planned via Fable 5 (`.claude/apple-backend-auth-plan.md`), implemented Sonnet, **adversarially security-reviewed by the main thread: PASS**. Commits `98836847`(schema) `f290f334`(payload refactor) `4cccbcdf`(`includes/apple_siwa.php`) `4f96b917`(auth_apple) `d5de6f4e`(account_delete) `6014ca5b`(config UI) `c170facb`(tests, 87 assertions). New tables `tblUserAuthProviders` + `tblAuthNonces`. Security verified: RS256 pinned reject-gate (kills alg:none/HS256-confusion), aud/iss/exp/nonce checks, nonce consumed AFTER verify (no victim-burn), 4-tier account map with strict anti-takeover email auto-link (email_verified + exactly-one + that-row-verified + not-already-linked), create mints `'user'` role only, link-mode requires an authed bearer; account_delete deletes ONLY `getAuthenticatedUser()`'s own id (no selector) behind CSRF + re-auth (SIWA sub-match) + rate-limit + last-global-admin guard, atomic FOR-UPDATE txn, PII-free audit. Both issues closed.
  - **OWNER PROVISIONING (required before SIWA is fully live):** on `/manage/configuration` → "Apple native app" card, paste the SIWA **Key ID** + **`.p8` private key** (validated server-side as PKCS#8 EC P-256; Team ID already set via #1401). Then run the "Sign in with Apple — provider links + nonce ledger" migration card on `/manage/setup-database`. Sign-in JWKS-verify works WITHOUT the key; only the refresh-token exchange + account_delete's Apple-revoke degrade gracefully until it's pasted.
  - **DEPLOY:** these ride `feat/apple-universal` and are NOT on any live docroot yet — they must reach the web docroots (via the alpha→beta→main pipeline, or a cherry-pick to a web-targeting branch) before the native app can authenticate against them. Owner decision on branch/promotion timing is flagged in the plan doc §8.
NOTE (stale issue checklists): #187, #184 AND #186 all shipped with GitHub checklists describing pre-API-driven mechanics or falsely claiming "ALL COMPLETE" (e.g. #186 claimed `SharedSetlistView`/Handoff/routing existed — none did). Each was closed WITH an explanation rather than reinterpreted — **strongly recommend an owner glance to correct the wording on the remaining P1 issues (#185/#189/#190) before building them.**
OWNER: Universal-Links deep linking is only fully provable on a signed real device once `tblAppSettings.apple_team_id` holds the REAL Team ID (AASA serves the `TEAMID` placeholder today, #1401). Full standing-tasks doc/Wiki/ProjectBrief sync is deferred to the Phase-1 review gate (the Apple work lives on a branch).
OWNER TODO surfaced this session: drop the licensed **OpenDyslexic-Regular.otf (SIL OFL 1.1)** into an IHDesign resource bundle + register it + add the OFL entry to `LICENSING.md` to light up the dyslexia font (mechanism is fully wired — zero code change needed; see #1412 / the FONT-PENDING note).

✅ **#1412 FONT-PENDING RESOLVED (2026-07-08)** — the owner placed all four OTFs (Regular/Bold/Italic/BoldItalic) + `OpenDyslexic-OFL.txt` at `Sources/IHDesign/Resources/Fonts/`; wired `Package.swift`'s `.copy("Resources/Fonts")` + a new `IHFonts.registerBundledFonts()` (CoreText registration, called from every app shell's `init()` — iHymns/iHymnsTV/iHymnsWatch; `iHymnsWidgets` deliberately skipped, its Phase-0 placeholder renders no lyric/song text yet) + the real hand-drawn `OpenDyslexic-Italic` face for chorus/refrain/bridge (`IHReadingMode.dyslexiaItalicFontName`, `lyricFont(italic:)`) instead of synthetic `.italic()`. `LICENSING.md` + `IHAcknowledgements` updated to drop the FONT-PENDING wording. 495 tests (488 + 7 new, incl. a real PostScript-name-resolution registration test), 0 lint, macOS BUILD SUCCEEDED. Local commit on `feat/apple-universal`, not pushed.

## ✅ PHASE 0 COMPLETE (2026-07-07)
Working app on `feat/apple-universal` (local commits, no PRs): XcodeGen multi-platform project + iHymnsKit (8 modules, GRDB) + models-from-live-API + networked APIClient actor + Keychain auth + live song-list→lyrics E2E + gates/CI + Fastlane deploy + backend AASA. 59 tests, 0 lint, macOS BUILD SUCCEEDED. Issues #1393–#1401 closed; epic #895 ticked. Local build note: `xcodebuild -sdk macosx` (this Mac's CoreSimulator is one point-release behind Xcode 26.6 → simulator destinations fail locally; a macOS update fixes it; CI uses fresh macos-26).

That single instruction is enough — everything else it needs is in this file + `.claude/apple-native-strategy.md` (the full plan) + the GitHub issues below.

## Backlog is CREATED (2026-07-06)
- **Epic #895** = master tracker (updated with the full phase checklist + `.md` links).
- **Milestone** "Apple v1.0"; **labels** `platform-apple` + `apple-phase-0..4` + `backend-for-apple`.
- **Phase 0**: #1393–#1400 (XcodeGen, iHymnsKit, gates, IHModels+fixtures, IHAPI, IHAuth, E2E, Fastlane+deploy) + #1401 (Backend AASA).
- **Backend critical path**: #1401 AASA, #1402 auth_apple(SIWA), #1403 account_delete, #1404 Safari-handoff, #1405 broadcast-v2, #1406 cheap-poll, #1407 device-code, #1408 control-token, #1409 token/device-metadata, #1410 APNs, #1411 iap_verify(future).
- **P1**: #180–#190 (update in place) + #1412 (a11y incl. **dyslexia toggle**). **P1.5**: #1413–#1419. **P2 LAN remote**: #1420–#1425. **P2 live**: #1426–#1429. **P3**: #1430–#1433. **Future**: #1434 StoreKit.
- **CodeQL**: config error worked on 2026-07-06 (disabled+re-enabled default setup → config refreshed, run green). If the "reporting errors" banner persists, the durable fix is to DISABLE default setup + add `.github/workflows/codeql.yml` (advanced) pinning ONLY `javascript-typescript`+`python`+`actions`, PR'd to `main`.

## Where we are
**PLANNING COMPLETE. Execution NOT started.** Awaiting owner approval to begin Phase 0.

- Full plan: **`.claude/apple-native-strategy.md`** (§1 Foundation/Architecture · §2 Features/UX/Native-edge/Remote · §3 Distribution/Security/Quality/Roadmap/dev-team). Planned with **Fable 5**, 3 sequential passes (2026-07-04).
- Context brief used for planning (scratchpad, may be gone after session): the distilled product/API/requirements. Regenerable from `.claude/ProjectBrief.md` + `api-docs.yaml` + this doc.
- Epic = **#895** (Apple rebuild-from-scratch). Sub-issues **#180–#190** = original Phase-1 spec (to be UPDATED in place, not recreated). #1104 (cast-from-phone) + #1115 (tvOS projection) re-scope into Phase 2.
- The existing `appApple/` (18 loose pre-reset Swift files, no xcodeproj) is **to be scrapped** (owner-approved clean slate).

## The load-bearing decisions (don't relitigate)
- **One Xcode project** under `appApple/` (tracked native project; XcodeGen dropped 2026-10-22); 3 app shells — **iHymns** (iOS/iPadOS/macOS-native/visionOS), **iHymns TV** (tvOS), **iHymns Watch** (watchOS, embedded in iOS) — + Widgets/Live-Activity extension. **Bundle id `app.ihymns` on every platform** (that's what makes universal purchase work). `app.ihymns.pwa` = PWA; `app.ihymns.apple` NOT needed.
- **~90% of code in one SwiftPM package `iHymnsKit`**: IHModels · IHAPI (actor, `Authorization: Bearer` + `X-Requested-With`) · IHAuth (Keychain token, **iCloud-Keychain global login**, SIWA, tvOS device-code pairing, Watch mirror) · IHPersistence (**GRDB + FTS5**) · IHLive (LiveFollow/ServiceMode actors) · IHDesign (Liquid Glass) · IHFeatures (shared SwiftUI + `@Observable` VMs) · IHAppSupport (DeepLinkRouter + Handoff). Shells only compose, never reimplement (LOC-budget CI guard).
- **Swift 6 strict concurrency; min OS = 26** (Liquid Glass native; pre-26 → the PWA).
- **API-native, NO whole-corpus**: `songs_index` + per-song `song_detail` + per-book `songs?abbr=`; offline via `bulk_songs`/`bulk_audio` only.
- **TWO DISTINCT remote features (owner correction 2026-07-06):** (a) **Native TV remote control = LAN-DIRECT, v1 Phase 2** — phone/iPad/Mac/Watch ↔ tvOS on the same LAN (VPN-into-LAN counts), peer-to-peer Bonjour `_ihymns-remote._tcp` + Network.framework TLS, sub-100ms, **NO backend**, security = an on-TV pairing ceremony (code+QR, cert-pinned, per-device trust NOT iCloud-synced). Watch relays via the paired iPhone (WatchConnectivity). Protocol IHRP/1 = navigation intent only; content stays API-driven (TV fetches `song_detail`). MultipeerConnectivity rejected (no watchOS; can't reach a VPN'd-in device). VPN mDNS-may-not-traverse → manual "connect by IP" is a first-class path. **Avoids the approval-gated multicast entitlement.** (b) **Live Follow #1268 / Service Mode #1335 = SERVER-mediated, for remote congregants** — native implements the client (join/poll/presence), unchanged. Optional: the operator's remote mirrors LAN-driven TV state to the server via existing `service_broadcast` (mirror-on-ack). Full design = strategy §2.4 (REVISED).
- **Global login = iCloud-Keychain synchronizable token**; tvOS = device-code pairing (interim = existing email 6-digit code); Watch = WatchConnectivity token mirror. Sign-out revokes server-side THEN deletes the sync'd item.
- **Deep links = Universal Links** on canonical web URLs (needs AASA on ihymns.app); Handoff via `NSUserActivity(webpageURL:)` (degrades to PWA when app absent).
- **Native-edge MVP**: Now Playing/AirPlay, Handoff, Widgets, App Intents/Siri/Spotlight, Watch complications, Quick Look/drag-drop. Fast-follow: external-display projection, Live Activities/Dynamic Island.
- **Versioning**: `MARKETING_VERSION = <webMajor>.<appleMinor>.<patch>` (webMajor from `infoAppVer.php`), build = UTC timestamp `YYYYMMDDHHmm`. Fastlane + ASC API key + `match`.
- **No ATT / no cross-app tracking**; first-party consent-gated analytics (re-scopes #189). **No cert pinning** (shared-host LE certs).

## Backend/API changes this epic needs (each = its own `backend-for-apple` issue; must be promoted alpha→beta→prod on the Apple critical path)
1. **AASA** file `/.well-known/apple-app-site-association` on all 3 docroots (P0).
2. **`auth_apple`** SIWA (JWKS+nonce+aud verify) + **`tblUserAuthProviders`** (VARCHAR Provider #20, schema.sql + migration card #19) (P1).
3. **`account_delete`** (re-auth + cascade/anonymise + Apple SIWA revocation) — App Review 5.1.1 blocker (P1).
4. **Safari-session handoff** — mint NEW one-time code, never reflect the cookie (P1.5).
5. Broadcast payload v2: `lineIndex`/`displayState`(VARCHAR)/`stateVersion` (P2).
6. Cheap-poll `service_poll?since=<stateVersion>`→204/304 + projector poll budget + server-declared `pollIntervalMs` (P2).
7. tvOS **device-code pairing** endpoints + `/link` approval page (RFC 8628, per-code rate-limit #26) (P2).
8. Session **control token** (scoped `broadcast`, near #1339) (P2).
9. Token/**device metadata** on `tblApiTokens` + "manage devices" (P2).
10. **APNs bridge** (`.p8` outside docroot, ES256, HTTP/2) for Live Activities (P2).
11. CarPlay entitlement application — **Apple-side, file at project START** (weeks lead).

## Execution process (owner constraints)
- Branch **`feat/apple-universal`** off `alpha`; **NO PRs** until owner says. One issue per task; one commit per task→its issue; close with SHA+evidence.
- Build with **Sonnet/Haiku** (Opus/dev-team only where flagged); **dev-team suite**: featurefind (P1.5+P3 exit), orchestrator (ONLY #187 offline / tvOS projector / visionOS space), security (Audit A post-P1, Audit B post-P2), review (every phase gate). **autopilot reserved** (not conducting the epic).
- Loop until: featurefind yields no new important gaps AND a review gate passes with zero unverified claims + zero open findings.
- Docs sweep (Wiki + DEV_NOTES/LICENSING/Project_plan/PROJECT_STATUS/README/SECURITY + .claude/) = P4 final task.

## NEXT ACTION (when owner approves)

> ⚠️ **SUPERSEDED — do not do any of this (noted 2026-09-07).** All five steps are done. The branch in
> step 1 was created, used and deleted; the XcodeGen project in step 3 exists and builds green in CI; the
> quality gates, `IHModels`, the contract fixtures, the `IHAPI` actor and the end-to-end slice in steps 4
> and 5 are all shipped. Following this list would recreate roughly 69,500 lines of existing code.
> The real next actions are **#2100** (there is no app icon) then **#2101** (the deploy pipeline is
> switched off) — in that order. Kept verbatim so the drift stays visible.

Execute **First 5 actions** from strategy §3.6:
1. Cut `feat/apple-universal`; "Apple v1.0" milestone + labels; create Phase-0 issues; update #895/#180–#190/#1104/#1115.
2. Owner portal runbook FIRST (App ID capabilities §3.1.2 + CarPlay application + GitHub-secrets web-UI names).
3. Build P0-1 (XcodeGen project) + P0-2 (iHymnsKit scaffold) → green multi-platform CI.
4. P0-3 quality gates, then P0-4/P0-5 (IHModels + contract fixtures + IHAPI actor).
5. P0-7 E2E slice (song list→detail, iOS+macOS, live alpha API) → dev-team-review P0 gate → HANDOFF → open P1 with #180.

## 2026-07-04 additions (owner) + status
- **New requirements folded into strategy §4** (additive, no re-plan): (4.1) **paid tiers once-off+subscription via StoreKit 2 + Apple Family Sharing** — FUTURE layer, reserve an `IHStore` module, purchases→server entitlement via a future `iap_verify` endpoint→existing `access_tiers` caps; Family Sharing ON at record creation. (4.2) **Accessibility modes: light/dark/CVD + a DYSLEXIA-FRIENDLY reading toggle** (bundle OpenDyslexic SIL-OFL → note in LICENSING.md; increased spacing, left-align, off-white; `Environment(\.ihReadingMode)`; a native-edge differentiator). (4.3) **CarPlay-as-TV** (stationary video) — the tvOS projector view could render on a CarPlay screen; needs the CarPlay video entitlement (stretch on the CarPlay application). (4.4) **Deploy automation** `apple-deploy.yml`: alpha/beta→TestFlight, main→App Store, using existing org secrets (direct cert import, NOT match).
- **CodeQL config error FIXED** (2026-07-04): repo used default setup with deprecated standalone `javascript`+`typescript` identifiers; reconfigured → the real languages `javascript-typescript`+`python`+`actions` all analyze clean; a triggered re-run succeeded. If the banner recurs on a scheduled run, switch to an advanced `.github/workflows/codeql.yml` pinning those 3 languages.
- **Owner runbook written**: `.claude/apple-native-owner-runbook.md` — the long-lead OWNER actions (App ID capabilities, ⏳ CarPlay entitlement, ASC record + Family Sharing, SIWA email domain, secrets mapping, backend-promotion note, deploy-automation design). GitHub org already has the Apple secrets (APPLE_CERTIFICATE/…/ASC_API_KEY/ISSUER/KEY_ID) → use direct-cert-import Fastlane, not match.
- **Planning docs committed** to branch `feat/apple-universal` (see git log). Execution (the Swift build) is the NEXT step — deferred here only because the session hit its usage cap mid-work; resume with strategy §3.6 First-5-actions.

## Fable usage note
Planning used 4 Fable-5 agents sequentially (~75k+73k+79k+67k subagent tokens; ~31% weekly Fable used as of 2026-07-04). If continuing planning/design, try Fable first, fall back to Opus 4.8 if capped. Implementation must use Sonnet/Haiku (Opus only where flagged in §3.4/§3.5). **Watch the 5-hour session cap** — the 2026-07-04 session hit 93%.
