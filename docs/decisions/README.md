# Decisions — one file each

Each record names the GitHub issue it governs. The register was started on
2026-11-29; apart from D-004, earlier decisions have not been copied in yet and are still in the
handoffs under `.claude/sessions/` and on the issues.

Every decision is reachable **both ways**: each record names the issue it
governs, and each open issue a decision governs carries a comment naming the
decision. This folder is the record that travels with the code; the issues are
where it is discussed.

**This file is APPEND-ONLY, and it is SEARCHED BEFORE ANY QUESTION IS PUT TO THE
OWNER.** The rule lives in `~/.claude/CLAUDE.md`, so it binds every project on
this machine.

## How to use it

**Before asking the owner anything, search this folder.** If a decision covers
the question, follow it and say so. Do not ask again.

**A re-ask is legitimate only when a MEASURED fact makes the recorded answer
unworkable.** Then the question must quote the decision, state the fact, and ask
whether it still stands. "I think there might be a problem" is not a measured
fact.

**Never edit a record.** A decision taken again is a NEW file naming the one it
supersedes, so "we decided this twice" is visible rather than hidden.

**What every record carries:** the date, the question in plain words, the
answer, what the answer rules OUT, where it is implemented, and what it
supersedes.

## Maintenance

At every documentation sweep, read the register against the code and against
the instruction files, and realign what has drifted. Three kinds, none
machine-detectable:

- [ ] a decision whose record no longer matches the code
- [ ] a superseded decision still being followed somewhere
- [ ] an instruction file restating a decision instead of pointing at it

## The register

| No. | Date | Decision | Status |
|---|---|---|---|
| [D-001](001-main-required-checks.md) | 2026-11-24 | Remove the two required checks on main that nothing produces | In force |
| [D-002](002-second-branch-local-only.md) | 2026-11-29 | A second working branch from alpha, kept on the owner's Mac | In force |
| [D-003](003-apple-tracked-xcode-project.md) | 2026-11-29 | Bring the October Apple project move up to date | In force |
| [D-004](004-apple-project-is-tracked-source.md) | 2026-10-22 | Apple Xcode project is tracked source | In force |
| [D-005](005-admin-override-for-2215.md) | 2026-11-29 | Admin override for #2215 only | Done |
| [D-006](006-disk-cleanup.md) | 2026-11-29 | Disk cleanup A, B, C, D, H | Done |
| [D-007](007-push-apple-branch.md) | 2026-11-29 | Push the Apple branch and open its pull request | In force |
| [D-008](008-do-not-wait-for-codex.md) | 2026-11-29 | Keep working without waiting for Codex | In force |
| [D-009](009-adopt-computer-wide-rules.md) | 2026-11-29 | Repository adopts the computer-wide rules (recreated 2026-12-22; parts overtaken by D-010 to D-012) | In force |
| [D-010](010-tag-every-release.md) | 2026-12-21 | Tag every release per the machine rules (replaces rule #46's tag-free design) | In force, not yet built (#2270) |
| [D-011](011-handoff-in-docs.md) | 2026-12-21 | Handoff lives in docs/HANDOFF.md | In force |
| [D-012](012-machine-rules-win-on-models.md) | 2026-12-21 | Machine rules decide which model builds | In force |
| [D-013](013-apple-testflight-channels.md) | 2026-12-21 | Apple builds are local; each branch has its own TestFlight / App Store audience | In force |
| [D-014](014-apple-icon-platforms-category.md) | 2026-12-21 | Icon from web icon; Duo = adaptive layouts; homeOS later; Music/Reference 4+ | In force |
| [D-015](015-apple-release-choices.md) | 2026-12-21 | Apple release choices: date-time build number (exception to A18), Mac both routes, Music category, per-channel server | In force |
| [D-016](016-alpha-testers-both-groups.md) | 2026-12-21 | Alpha TestFlight: internal group plus private external group | In force |
| [D-017](017-store-apps-public-domain-only.md) | 2026-12-21 | Store apps (Apple, Google Play, Fire OS) serve only confirmed public-domain songs | In force, not yet built (#2280) |
| [D-018](018-public-domain-scope-and-rules.md) | 2026-12-21 | Public-domain scope: signed-out and reviewer see PD only; words-only shows words; music-only shows nothing; web and API too | In force, not yet built (#2280) |
| [D-019](019-public-domain-who-is-licensed.md) | 2026-12-22 | Free tier becomes public-domain-only; live-service congregants and bulk confirm allowed; hidden songs show 'not available' | In force, not yet built (#2280) |
| [D-020](020-free-tier-is-database-config.md) | 2026-12-22 | Free-tier change is a database setting edited on /manage/tiers, not code or a migration | In force |
| [D-021](021-iphone-duo-is-a-real-apple-device.md) | 2026-12-22 | iPhone Duo gets full proper support per Apple's SDK (corrects D-014) | In force, built and seen on simulators; real-device check pending (#2283) |
| [D-022](022-iphone-duo-plan-answers.md) | 2026-12-22 | Duo plan answers: Xcode 27 check, one adaptive layout, words plus companion page, projector output, two windows | In force, built; seen on simulators except projector/AirPlay output and a second window, which need a real device (#2283) |
| [D-023](023-duo-keep-place-for-taps.md) | 2026-12-22 | A tapped song is kept across Duo open/close (list-selection design A; forgotten on force-quit) | In force, built and seen on the iPhone Duo and iPad simulators; real restore after a system kill not seen (#2283) |
| [D-024](024-editor-autosave-off-by-default.md) | 2026-12-22 | Editor auto-save off by default; admin setting (10-120 s, default 15); Save/Discard/Stay prompt; local drafts | In force, not yet built (#2286) |
| [D-025](025-editor-safety-and-save-feedback.md) | 2026-12-22 | All ten editor-safety and save-feedback improvements approved with D-024 | In force, not yet built (#2287, #2288, #2289) |
| [D-026](026-timestamps-in-local-time-zone.md) | 2026-12-22 | Every timestamp shown in the person's own time zone (UTC fallback), admin and public | In force, not yet built (#2290) |
| [D-027](027-whole-product-ux-improvements.md) | 2026-12-22 | Fifteen whole-product UX improvements approved (web, Apple, Android, admin); Android-in-a-web-shell declined | In force, not yet built (#2291, #2292, #2293, #2294) |
| [D-028](028-android-last-in-build-order.md) | 2026-12-22 | Build order: web/PWA, then Apple, Android last (Google Play not set up) | In force (#2299) |
| [D-029](029-export-fixes-and-proof.md) | 2026-12-22 | Export: real-file proof, PP7 first, all arrangements, Experimental labels, help then preview; history rewrite blocked by machine rules | In force, not yet built (#2296) |
| [D-030](030-front-screens.md) | 2026-12-22 | Front screens: shared core on every platform, per-platform additions | In force, not yet built (#2297) |
| [D-031](031-brand-from-scratch.md) | 2026-12-22 | New brand from scratch; shared tokens; brand + system fonts; Bootstrap Icons; new icon (replaces D-014 in part) | In force, not yet built (#2298) |
| [D-032](032-data-cleanup-workflow.md) | 2026-12-22 | Data cleanup page with approved fixes and 30-day quarantine | In force, not yet built (#2295) |
| [D-033](033-extra-polish-suggestions.md) | 2026-12-22 | Six extra polish suggestions approved | In force, not yet built (#2298, #2297, #2299) |
| [D-034](034-import-and-ocr.md) | 2026-12-22 | Import/OCR: shared inbox, IA first, three OCR routes, evidence-plus-tick eligibility, Audiveris as a separate local tool | In force in part (see D-186), not yet built (#1766) |
| [D-035](035-accounts-ux-batch-1.md) | 2026-12-22 | Accounts UX: sign-up, emailed reset, 30-day deletion grace, one-page settings, avatars with upload, public profile, paused banner; passkeys/2FA vs SIGNula.id still open | In force in part, not yet built (#2300) |
| [D-036](036-accounts-ux-batch-2.md) | 2026-12-22 | Accounts UX: sync status, newest-wins with earlier versions, undo and Recently deleted, request notifications, Apple parity, VoiceOver check; passkeys wait for SIGNula.id | In force, not yet built (#2300) |
| [D-037](037-setlist-service-mode.md) | 2026-12-22 | Set lists in a service: Service mode, two-level controls, Present carry-on, live changes, followers, cue cards, Apple paging and outside-app controls, native-feel standard, extras | In force, not yet built (#2305) |
| [D-038](038-setlist-service-details.md) | 2026-12-22 | Set lists in a service: live edits within 30 s, no title for limited followers, unplaced songs last, screenful pedals, step name on projector, Apple swipe on | In force, not yet built (#2305) |
| [D-039](039-pull-down-gesture-and-codex-review-deferred.md) | 2026-12-23 | Pull-down gesture left as it is (#2310 parked); second-tool review deferred | In force |
| [D-040](040-tests-never-touch-the-keychain.md) | 2026-12-23 | Isolate all tests, protect legacy identities and verify credential removal. Extended 24 December (#2318, #2319). Recovery defaults to read-only | In force (#2317) |
| [D-041](041-handoff-plist-entry.md) | 2026-12-24 | Add the Handoff type to the iPhone app settings file (#2305 A6) | In force |
| [D-042](042-accounts-admin-reset-and-signula-timing.md) | 2026-12-24 | Church-admin reset only after the member said yes; SIGNula.id date not known | In force, not yet built (#2300) |
| [D-043](043-tvos-design-direction.md) | 2026-12-24 | Apple TV design direction: shelf Home, live Top Shelf, centred lyrics, backdrops, softer remote, number pad, full service mode, idle screen, accessibility, optional sound, five screenshots | In force, not yet built |
| [D-044](044-tv-account-phone-remote-and-voice-search.md) | 2026-12-24 | TV supports iHymns accounts with easy sign-in from a nearby Apple device; phone is the remote; voice search through Siri (Android later) | In force, not yet built |
| [D-045](045-tv-history-permissions-sing-search.md) | 2026-12-24 | TV Continue shows this TV only by default, with a "This is my own TV" switch; TV permissions and Top Shelf extension approved; sung-word search is experimental and gated on a 7-in-10 test | In force, not yet built |
| [D-046](046-avatar-reupload-export-and-rule.md) | 2026-12-24 | Profile pictures: a person may re-upload after an admin removal; the data download includes the photo; a project rule is added | In force; export change not yet built (#2300) |
| [D-047](047-tv-animated-backdrops.md) | 2026-12-24 | Apple TV animated colour backdrops: optional, off by default, very slow and configurable (tempo-linked where known), random or chosen colours, built after the brand redesign | In force, not yet built (#2357) |
| [D-048](048-profile-report-private-route.md) | 2026-12-24 | Reports about a public profile page go to a private form seen only by admins, which names the page automatically | In force, being built (#2300) |
| [D-049](049-delete-now-waits-after-reset.md) | 2026-12-24 | "Delete now" is not offered for 7 days after a password reset or email change; only the 30-day deletion is | In force, not yet built (#2300) |
| [D-050](050-animated-logo-and-sound-in-brand-kit.md) | 2026-12-24 | Animated logo with see-through reveal, animated SVG and animated PNG versions, and an original startup sound are part of the brand kit | In force, concepts being drafted (#2298) |
| [D-051](051-startup-opening-rules.md) | 2026-12-25 | Startup opening plays every cold start with an off switch; its sound is off by default; the cover is the brand colour; more concepts are drafted before one is chosen | In force, concept not chosen (#2298) |
| [D-052](052-logo-direction-answers.md) | 2026-12-25 | Logo: gentle faith hint, free trade-mark check before the final drawing, soft-bells startup sound, more concepts (including a music note in the i or H) before a design is chosen | In force, design not chosen (#2298) |
| [D-053](053-logo-doorway-h-chosen.md) | 2026-12-25 | Logo: Doorway H (concept 5) chosen; name drawn with a note-shaped i and a matching H, warm book letters, opening refined from the same design | In force, trade-mark check and final drawing still to do (#2298) |
| [D-054](054-logo-hymn-board-replaces-doorway-h.md) | 2026-12-25 | Logo and startup screen: Hymn Board (concept 8) replaces Doorway H; warm book letters kept; note-shaped i and the name's H to be re-asked | In force, likeness check to repeat (#2298) |
| [D-055](055-name-stays-while-alternatives-explored.md) | 2026-12-25 | Keep the name iHymns on ihymns.app for now while alternatives are explored; picture search of the logo approved; name letters match the board's cards | In force (#2298) |
| [D-056](056-store-name-ihymns-digital-christian-songbook.md) | 2026-12-25 | Store name stays iHymns with subtitle "Digital Christian Songbook"; Hymn Board logo goes ahead after free likeness checks | In force (#2298) |
| [D-057](057-hymn-board-kit-approved-brand-cover.md) | 2026-12-25 | Hymn Board kit approved as the base for icons and opening; opening cover stays the exact brand burgundy (board gets a light rim) | In force (#2298, #2275) |
| [D-058](058-burgundy-launch-screen-and-voiceover-skip.md) | 2026-12-25 | Burgundy launch screen on iPhone, iPad and Vision; the opening is skipped when VoiceOver is running (my reading of the owner's accessibility principles) | In force (#2298, #2275) |
| [D-059](059-second-tool-review-go-ahead.md) | 2026-12-26 | Second-tool (Codex) review may go ahead when ready; I choose the moment, Apple accounts first | In force (#2300) |
| [D-060](060-simplify-apple-account-sync.md) | 2026-12-26 | Replace the Apple account merge/sync logic with a simpler design (Opus plan first, then rebuild, then Codex review) | In force (#2300) |
| [D-061](061-unsent-changes-held-30-days-and-signout-always-asks.md) | 2026-12-26 | Earlier person's unsent changes held 30 days, owner only; sign-out always asks when something is unsent | In force (#2300) |
| [D-062](062-apple-development-team-in-shared-settings.md) | 2026-12-27 | Apple development team and automatic signing set in the shared build settings so Xcode can build to the owner's devices | In force (#2300) |
| [D-063](063-one-more-second-tool-review-round-account-sync.md) | 2026-12-27 | One more (fourth) second-tool review round for the Apple account sync, limited to two named problems | In force (#2300) |
| [D-064](064-fifth-second-tool-review-round-signout.md) | 2026-12-27 | Fifth second-tool review round, limited to the two remaining sign-out gaps | In force (#2300) |
| [D-065](065-simplify-signout-edge-cases.md) | 2026-12-27 | Simplify the two remaining Apple sign-out edge cases instead of a sixth patch round | In force (#2300) |
| [D-066](066-sign-in-with-email-or-username.md) | 2026-12-27 | Sign in with a confirmed email address or a username; shared addresses refused | In force, not yet built (#2367) |
| [D-067](067-one-email-address-per-account.md) | 2026-12-27 | One email address belongs to at most one account, enforced by the database; no automatic changes to existing data | In force, not yet built (#2370) |
| [D-068](068-case-insensitive-usernames-and-emails.md) | 2026-12-27 | Usernames and email addresses ignore capitals; usernames may be mixed case and are shown as typed | In force, not yet built (#2367) |
| [D-069](069-apple-sign-in-confirms-a-known-email.md) | 2026-12-27 | Sign in with Apple confirms a known unconfirmed address (only if Apple says it is confirmed); old sign-ins and password of that account are ended | In force, not yet built (#2371) |
| [D-070](070-large-screen-home-fills-the-screen.md) | 2026-12-27 | Home fills the whole screen on iPad, Mac, Vision and open foldable iPhone | In force, not yet built (#2376) |
| [D-071](071-tv-next-set-list-with-own-tv-switch.md) | 2026-12-27 | Apple TV Home shows the next set list only when "This is my own TV" is on | In force, not yet built (#2376) |
| [D-072](072-songbook-description-shown-to-everyone.md) | 2026-12-27 | Songbook description shown to everyone; the details sheet names no songs a reader cannot see | In force, not yet built (#2377) |
| [D-073](073-songbook-description-language-follows-the-app.md) | 2026-12-27 | Songbook description follows the app's language, English fallback | In force, not yet built (#2377) |
| [D-074](074-iphone-tabs-configurable-default-five.md) | 2026-12-27 | iPhone tabs: five by default, up to seven and any order, saved with the person's profile | In force, not yet built (#2382) |
| [D-075](075-tv-remote-button-on-home-and-every-song.md) | 2026-12-27 | TV remote button on Home and every song, plus its tab | In force, not yet built (#2381) |
| [D-076](076-favourites-and-set-lists-without-an-account.md) | 2026-12-27 | Favourites and set lists work without an account, offered to the account at sign-in | In force, not yet built (#2382) |
| [D-077](077-lyrics-plain-by-default-with-choice.md) | 2026-12-27 | Song words plain by default; choice of Plain, Book, Dyslexia-friendly | In force, not yet built (#2380) |
| [D-078](078-aa-panel-for-text-size-and-reading-options.md) | 2026-12-27 | One "Aa" panel and pinching for text size and reading options | In force, not yet built (#2380) |
| [D-079](079-song-opens-words-first.md) | 2026-12-27 | A song opens words first; the title shows once; details at the end | In force, not yet built (#2380) |
| [D-080](080-iphone-song-buttons.md) | 2026-12-27 | iPhone song buttons: Aa, Favourite, Add to set list, Show on TV; rest under "..." | In force, not yet built (#2382) |
| [D-081](081-automatic-offline-words-for-favourites-and-set-lists.md) | 2026-12-27 | Favourites and set-list songs saved offline automatically, words only, with a switch | In force, not yet built (#2382) |
| [D-082](082-shake-to-shuffle.md) | 2026-12-27 | Shake to Shuffle: off by default, any song the person may see, respects their language filter | In force, not yet built (#2385) |
| [D-083](083-location-unlocks-songs-inside-a-church-boundary.md) | 2026-12-27 | Location can unlock a church's licensed songs inside its boundary, when the church opts in | In force, not yet built (#2386) |
| [D-084](084-church-opening-times-rules.md) | 2026-12-27 | Open whenever inside by default; optional "only at service times" with recurring times and exceptions; WebMS-Intra link | In force, not yet built (#2386) |
| [D-085](085-shuffle-as-a-selectable-tab-and-button.md) | 2026-12-27 | Shuffle can be chosen as a tab or a button in the native apps (not a default tab) | In force, not yet built (#2385) |
| [D-086](086-first-run-keeps-the-four-page-tour.md) | 2026-12-27 | New people see today's four-page tour, corrected | In force, not yet built (#2382) |
| [D-087](087-widgets-order.md) | 2026-12-27 | Widgets: Song of the Day, then Next set list, then a Next verse control | In force, not yet built (#2382) |
| [D-088](088-website-song-tools-for-the-apple-apps.md) | 2026-12-27 | All six website song tools come to the Apple apps (first three first) | In force, not yet built (#2382) |
| [D-089](089-two-column-words-as-a-choice.md) | 2026-12-27 | Two columns of words as a choice in the Aa panel on wide screens | In force, not yet built (#2382) |
| [D-090](090-whats-new-screens-and-per-app-change-logs.md) | 2026-12-27 | What's New screens for native apps, driven by a change log per app | In force, not yet built (#2388) |
| [D-091](091-apple-vision-full-worship-scene.md) | 2026-12-27 | Apple Vision gets a full surrounding worship scene (built after the other Apple work) | In force, not yet built (#2382) |
| [D-092](092-apple-watch-gains-song-order-and-gestures.md) | 2026-12-27 | Watch gains song order with tap to jump, double-tap Next, watch-face shortcut | In force, not yet built (#2382) |
| [D-093](093-prepare-app-wording-for-other-languages.md) | 2026-12-27 | Prepare app wording for other languages now; release in English first | In force, not yet built (#2382) |
| [D-094](094-buttons-fade-while-reading.md) | 2026-12-27 | Song buttons fade while reading, with a switch, never with VoiceOver on | In force, not yet built (#2382) |
| [D-095](095-church-building-approved-by-staff-with-verification-details.md) | 2026-12-27 | iHymns admin approves each church building; verifiable web address, phone and other fields; easier route via WebMS-Intra Church mode | In force, not yet built (#2386) |
| [D-096](096-location-access-needs-the-pro-plan.md) | 2026-12-27 | Location access needs the Pro plan | In force, not yet built (#2386) |
| [D-097](097-visitors-get-only-what-the-licences-cover.md) | 2026-12-27 | Visitors get only what the church's licences cover, for location and the code | In force, not yet built (#2386) |
| [D-098](098-location-reaches-the-app-store-in-a-later-update.md) | 2026-12-27 | Location access: website first, Apple app update after first App Store approval | In force, not yet built (#2386) |
| [D-099](099-first-start-notice-on-every-app.md) | 2026-12-27 | Every app shows the website's first-start notice (worship aid; CCLI licence and/or physical songbooks), from one shared source | In force, not yet built (#2389) |
| [D-100](100-codex-review-only-at-the-end-of-the-queue.md) | 2026-12-27 | Codex reviews run once at the end of all queued tasks, not after each work item | In force |
| [D-101](101-apple-and-google-sign-in-keep-the-local-password.md) | 2026-12-28 | Apple or Google sign-in keeps the account's own password; Google confirms only Gmail and Google-hosted addresses; ask before creating a new account; Google in apps later | In force, not yet built (#2371) |
| [D-102](102-keep-screen-awake-has-a-settings-switch.md) | 2026-12-28 | Keeping the screen awake on a song has a Settings switch, on by default | In force, built (#2380) |
| [D-103](103-song-header-title-large-details-on-one-line.md) | 2026-12-28 | Song header keeps a large title with number, songbook and writer on one line beneath | In force, built (#2380) |
| [D-104](104-large-screens-show-more-song-buttons.md) | 2026-12-28 | Mac and iPad show more song buttons directly than iPhone | In force, built (#2380) |
| [D-105](105-admin-stays-signed-in-30-days-since-last-use-as-a-setting.md) | 2026-12-28 | Admin area stays signed in 30 days since last use, length as a setting; the 30-minute idle wipe goes | In force, built (web part, steps 1 to 7 of #2395; the length setting really asks for a password since the review fix S1, once the `AdminLastUsedAt` migration card is run); not run on a live site. Scope note (2026-12-28 re-check): the length covers the `/manage` pages only; admin actions through the `/api` follow the ordinary 30-day sign-in, see issue #2402 |
| [D-106](106-signing-out-on-one-site-signs-out-all-sites.md) | 2026-12-28 | Signing out on one iHymns site signs out the admin area on the others | In force (#2395) |
| [D-107](107-screen-connected-behaviour-is-a-setting-default-banner.md) | 2026-12-28 | When a screen connects, the behaviour is a setting (banner by default, start by itself, or icon only) | In force, not yet built (#2393) |
| [D-108](108-one-show-on-tv-button-covers-apple-tv-and-screens.md) | 2026-12-28 | One 'Show on TV' button covers Apple TV and connected screens | In force, not yet built (#2393) |
| [D-109](109-audience-screen-shows-a-copyright-line-on-the-first-section.md) | 2026-12-28 | Audience screen shows a small copyright line on the first section of songs in copyright | In force, not yet built (#2393) |
| [D-110](110-google-cast-is-added-to-the-apple-apps-too.md) | 2026-12-28 | Google Cast is added to the Apple apps as well as Android | In force, not yet built (#2393) |
| [D-111](111-curated-collections-visibility-is-a-setting-default-anyone-with-link.md) | 2026-12-28 | Who can open a 'Curated only' collection is a setting; default anyone with the link | In force, not yet built (#2397) |
| [D-112](112-hidden-song-link-message-is-an-admin-setting-default-not-available.md) | 2026-12-28 | What the app offers for a hidden-song link is an admin setting; default 'Song not available' only | In force, not yet built (#2396) |
| [D-113](113-own-full-analytics-plus-any-number-of-third-party-services.md) | 2026-12-28 | Fully featured own analytics plus any number of optional third-party services; organisation admins see their own organisation and area; CCLI report download | In force, not yet built (#2398) |
| [D-114](114-basic-counts-on-everywhere-with-an-off-toggle-detail-is-opt-in.md) | 2026-12-28 | Basic non-identifying counts on everywhere (web and apps) with an off toggle; more identifying data is opt-in | In force, risks flagged, not yet built (#2398) |
| [D-115](115-country-lookup-sources-are-admin-configurable-in-priority-order.md) | 2026-12-28 | Country lookup sources in priority order (Cloudflare, MaxMind GeoIP, GeoLite2, DB-IP Lite), admin-configurable | In force, not yet built (#2398) |
| [D-116](116-personal-account-data-kept-90-days-other-log-data-kept.md) | 2026-12-28 | Account-linked personal data kept 90 days; other log data (including network addresses) kept | In force, risks flagged, not yet built (#2398, #2401) |
| [D-117](117-full-network-addresses-90-days-then-shortened-with-recorded-reason.md) | 2026-12-28 | Full network addresses kept 90 days, then shortened (last part dropped) in regions that treat them as personal data, with the reason recorded | In force, not yet built (#2398, #2401) |
| [D-118](118-hide-the-tab-bar-while-a-song-is-open-on-iphone.md) | 2026-12-28 | The tab bar is hidden while a song is open on iPhone so the song buttons can be tapped | In force, built (#2403) |
| [D-119](119-a-copied-sign-in-cookie-counts-as-used-when-the-real-person-types-their-password.md) | 2026-12-28 | A copied sign-in cookie also counts as recently used when the real person types their password (accepted trade-off) | In force, built (#2408) |
| [D-120](120-lift-the-now-playing-strip-above-the-song-buttons-on-song-pages.md) | 2026-12-28 | The now-playing strip is lifted above the song buttons on song pages | In force, built (#2403) |
| [D-121](121-add-command-bracket-as-the-mac-go-back-shortcut.md) | 2026-12-28 | Command-[ is the Mac keyboard shortcut for going back (Escape stays for closing sheets) | In force, built (#2404) |
| [D-122](122-apple-apps-hide-songbooks-that-have-no-songs.md) | 2026-12-28 | The Apple apps hide songbooks that have no songs in them (counted against what the reader can see) | In force, built (#2410) |
| [D-123](123-website-treats-songbooks-with-no-visible-songs-as-not-found.md) | 2026-12-28 | The website answers a link to a songbook with no songs the reader can see as "not found", like the apps | In force, built (#2410) |
| [D-124](124-iphone-tab-bar-hidden-only-on-song-and-compare-pages.md) | 2026-12-28 | On iPhone the tab bar is hidden only on song pages and Compare, and comes back on pages opened from a song (builder's reading of the principles, not an owner answer) | In force, built (#2403) |
| [D-125](125-the-strip-sits-just-above-whatever-is-at-the-bottom.md) | 2026-12-28 | The now-playing strip sits just above whatever is at the bottom: the tab bar on ordinary pages, the song buttons and set-list bar on song pages (extends D-120) | In force, built (#2403) |
| [D-126](126-log-clean-up-decides-in-php-no-database-pattern-reads-typed-text.md) | 2026-12-28 | The log clean-up decides what is an email or a set-list secret in PHP; no database pattern reads text a visitor can type | In force, built (#2401) |
| [D-127](127-apps-block-capture-of-copyrighted-lyrics-and-sheet-music.md) | 2026-12-28 | The apps block screenshots and recordings of copyrighted lyrics and sheet music; the website only deters; mirrored screens are not restricted | In force, not built |
| [D-128](128-offline-download-answers-mobile-data-cancel-live-card-push-alert.md) | 2026-12-28 | Offline download in the background: words on any connection and audio/sheet music on Wi-Fi by default (a setting); cancel keeps saved songs; Lock Screen card on by default; server push per-person switch; finish alert off by default; Apple's card first | In force, not built |
| [D-129](129-screenshot-exceptions-are-set-by-global-admins-per-group.md) | 2026-12-28 | Exceptions to the screenshot block are set by global admins by user group; a new internal-testers group is created | In force, not built |
| [D-130](130-wide-and-short-iphone-moves-song-buttons-to-the-top-bar.md) | 2026-12-28 | A large iPhone turned sideways puts the song buttons in the top bar; the strip lifts above the larger of tab bar and buttons, capped | In force, built (#2403) |
| [D-131](131-groups-testers-developers-and-screenshot-permission-rules.md) | 2026-12-28 | Several groups per person; screenshot permission for MWBM Team, Developers and global admins (all sites) and MWBM Insiders testers (alpha and beta); optional end date and ends on leaving the group | In force, not built |
| [D-132](132-one-access-area-presets-membership-level-and-per-site-content-locking.md) | 2026-12-28 | One Access area with five tabs; ready-made access choices with preview and undo; "Membership level" wording; content locking switched per site | In force, not built |
| [D-133](133-invite-only-alpha-beta-settings-hub-and-staff-permissions.md) | 2026-12-28 | Invite-only switch reconnected by group (off by default); admin Settings becomes a hub of short, phone-friendly topic pages; extra staff permissions by group and by person with a clear "why can this person" view | In force, not built |
| [D-134](134-strip-lift-follows-real-room-buttons-move-up-beside-a-bottom-tab-bar-lists-leave-room.md) | 2026-12-28 | The strip's lift follows the real room (no fixed 120); song buttons move to the top bar beside a bottom tab bar; a list beside a song leaves room at its end | In force, built (#2403) |
| [D-135](135-live-services-names-leaders-overrun-set-list-big-screen-and-launch-rule.md) | 2026-12-28 | Live services: Go Live / Church service on a Live page; Service leader role; run on while the leader is active (30 quiet minutes, 3 hour cap); set-list run after launch; big-screen words later; church services need the real-device test to launch | In force, not built |
| [D-136](136-screenshot-protection-methods-church-screens-file-sharing-and-per-person-exceptions.md) | 2026-12-28 | Screenshot protection: official Apple methods only; church screen wins on iPhone/iPad, block stays on Android; stop sharing copyrighted sheet music files in apps; per-person exceptions allowed with a required end date | In force, not built |
| [D-137](137-applying-and-undoing-an-access-choice-is-web-page-only.md) | 2026-12-28 | Applying and undoing a ready-made access choice is web page only; previewing may stay in the API | In force, not built |
| [D-138](138-web-downloads-resume-next-visit-no-browser-background-hand-over.md) | 2026-12-28 | Website downloads resume next visit; the browser background hand-over (Background Fetch) is removed and wording corrected; apps still download in the background | In force, not built |
| [D-139](139-church-admin-picked-address-copies-into-the-venue.md) | 2026-12-29 | A church admin's picked address is copied into the venue itself, not saved to the shared places list | In force, not built |
| [D-140](140-address-search-services-and-building-outlines.md) | 2026-12-29 | Address search: OpenStreetMap, then Azure Maps, then Google (look-only where terms forbid saving); outlines fetched automatically and re-checked, visible to church admins and staff only; WebMS-Intra: OpenStreetMap default, others selectable by Global Admins; Apple Maps being researched | In force, not built |
| [D-141](141-church-screen-words-rule-and-licence-line.md) | 2026-12-29 | Church screen words: the leader's own access also counts; licence line wording kept, licence number sent only when Words is on; owner confirms wording against CCLI before switching on | In force, not built |
| [D-142](142-apple-maps-optional-search-only-last-in-line.md) | 2026-12-29 | Apple Maps: optional search-only service, last in line; results never saved; Apple terms to be read before building | In force, not built |
| [D-143](143-native-apps-also-support-miracast-and-matter-casting.md) | 2026-12-29 | Native apps also support Miracast and Matter Casting wherever the platform allows, in addition to AirPlay and Google Cast | In force, not built |
| [D-144](144-close-song-editor-v2-gaps-then-retire-v1.md) | 2026-12-29 | Song Editor: close the v2 gaps (translation links, old-version restore, import limits, .rtf, exports) first; retire v1 later in its own approved change; keep /manage/editor/ as a redirect | In force, not built |
| [D-145](145-propresenter-live-fix-and-priority.md) | 2026-12-29 | ProPresenter is next in the queue; public site gets an export-only fix by one pull request from a branch made from main; merge approved separately | In force, being built |
| [D-146](146-bulk-exports-only-include-songs-the-person-can-use.md) | 2026-12-29 | Songbook, collection and set list exports, in every format, include only songs the person can use under their organisation licence or their own | In force, not built |
| [D-147](147-export-access-follows-the-account-level.md) | 2026-12-29 | An account level that may view copyrighted songs may also export them | In force, not built |
| [D-148](148-which-songs-count-as-public-domain-for-exports-is-a-setting.md) | 2026-12-29 | Public domain for exports means confirmed by default; a Global Admin setting, delegable to organisation admins | In force, not built |
| [D-149](149-admins-are-exempt-from-the-export-rule.md) | 2026-12-29 | Global admins and admins are exempt from the export rule and can make a full backup; other staff are not | In force, not built |
| [D-150](150-export-rule-covers-single-songs-and-print.md) | 2026-12-29 | The export rule also covers single songs and printing | In force, not built |
| [D-151](151-export-rule-has-a-per-site-switch-on-by-default.md) | 2026-12-29 | The export rule is on from release, with a per-site switch for Global Admins | In force, not built |
| [D-152](152-export-rule-also-covers-attached-files.md) | 2026-12-29 | The export rule also covers attached files (sheet music, MIDI and similar) | In force, not built |
| [D-153](153-admin-full-backup-is-all-songs-and-songbooks.md) | 2026-12-29 | An admin's full backup holds all songs and songbooks only | In force, not built |
| [D-154](154-file-download-limits-global-organisation-and-level.md) | 2026-12-29 | File downloads: site ceiling, organisation ceiling, then the account level; follows the level's settings by default | In force, not built |
| [D-155](155-no-viewing-of-files-without-access-by-default.md) | 2026-12-29 | Without access, a song's files cannot be viewed or played by default (a setting) | In force, not built |
| [D-156](156-save-for-offline-is-not-a-download.md) | 2026-12-29 | Save for offline is not a download under the export rule | In force, not built |
| [D-157](157-shared-song-details-stay-on-each-copy.md) | 2026-12-29 | Shared song details stay on each songbook's copy, applied by a tool | In force, not built |
| [D-158](158-editor-mentions-other-copies-after-save.md) | 2026-12-29 | After a save, the editor mentions the song's other copies in one line | In force, not built |
| [D-159](159-fix-the-restore-year-fault-on-the-live-site.md) | 2026-12-29 | The restore-year fault is fixed on the live site now | In force |
| [D-160](160-free-viewing-of-files-follows-the-account-level.md) | 2026-12-29 | Viewing and playing a song's files follows the account level | In force, not built |
| [D-161](161-restore-fixes-go-to-alpha-and-beta-now.md) | 2026-12-29 | The restore-year fix goes to alpha and beta now | In force |
| [D-162](162-fix-the-old-editor-ccli-wipe-everywhere.md) | 2026-12-29 | The old editor's CCLI wipe on restore is fixed on all three sites | In force |
| [D-163](163-skip-existing-songs-needs-the-same-title.md) | 2026-12-29 | Skip songs already there needs the same title | Superseded by D-189 |
| [D-164](164-a-personal-licence-lets-its-holder-view-the-words.md) | 2026-12-29 | A valid personal licence lets its holder view the words | In force |
| [D-165](165-no-pull-request-before-the-local-check.md) | 2026-12-29 | No pull request until the independent check has finished locally | In force |
| [D-166](166-import-work-website-first-then-mac-helper.md) | 2026-12-29 | Import work: website first, then the Mac helper | In force, not built |
| [D-167](167-quick-fixes-and-next-improvements-approved.md) | 2026-12-29 | Quick fixes and next website and admin improvements approved | In force, being built |
| [D-168](168-fix-old-editor-propresenter-names-on-all-sites.md) | 2026-12-29 | Old editor ProPresenter names fixed on all sites now | In force |
| [D-169](169-propresenter-translators-in-author-others-in-notes.md) | 2026-12-29 | ProPresenter: translators in Author, other extra details in Notes | In force, being built |
| [D-170](170-propresenter-album-box-is-a-choice-off-by-default.md) | 2026-12-29 | ProPresenter Album box is a choice, blank by default | In force, being built |
| [D-171](171-fix-old-editor-delete-message-if-on-live-sites.md) | 2026-12-29 | Old editor delete message: fix where live (not on live sites) | In force |
| [D-172](172-book-import-is-for-system-admins-only.md) | 2026-12-29 | Book import is for system admins only | In force |
| [D-173](173-old-editor-removed-from-alpha-in-this-set-of-work.md) | 2026-12-29 | Old Song Editor removed from alpha in this set of work | In force, not built |
| [D-174](174-all-editor-gaps-closed-before-old-editor-goes.md) | 2026-12-29 | Every editor gap closed before the old editor goes | In force, being built |
| [D-175](175-fix-and-check-the-last-lock-fault-after-the-third-round.md) | 2026-12-29 | The last serious lock fault is fixed and checked | In force |
| [D-176](176-hide-the-words-when-the-lock-check-fails.md) | 2026-12-29 | A failed lock check hides the words while locking is on | In force |
| [D-177](177-failed-read-never-clears-saved-songs.md) | 2026-12-29 | A failed licence check never clears saved songs | In force |
| [D-178](178-sweep-every-swallowed-error-on-the-lock-path.md) | 2026-12-29 | Every swallowed error on the lock path dealt with at once | In force |
| [D-179](179-unreadable-lock-switch-counts-as-on.md) | 2026-12-29 | Unreadable lock switch: hide words, keep saved copies | In force, being built |
| [D-180](180-whats-new-logs-kept-current-for-web-and-each-app.md) | 2026-12-29 | What's New logs for web and each app, always current | In force, being built |
| [D-181](181-release-holding-current-work-is-1-9-0.md) | 2026-12-29 | The release holding the current work is 1.9.0 | In force |
| [D-182](182-older-whats-new-entries-checked-and-every-release-shown.md) | 2026-12-29 | Older What's New entries checked, every release shown | In force |
| [D-183](183-linked-song-screens-first-match-scores-tested-later.md) | 2026-12-29 | Linked-song screens first, match scores tested later | In force |
| [D-184](184-correction-needs-a-second-admin.md) | 2026-12-30 | A song correction needs a second administrator to approve it | Superseded by D-185 |
| [D-185](185-correction-approval-is-a-setting.md) | 2026-12-30 | Who may approve an imported correction is a setting; default one administrator | In force, not yet built (#1766) |
| [D-186](186-book-import-accepts-any-book.md) | 2026-12-30 | Book import accepts any book with the "I have checked" tick | In force, being built (#1766) |
| [D-187](187-find-duplicates-ticks-nothing.md) | 2026-12-30 | Find Duplicates ticks no song; the curator picks | In force |
| [D-188](188-same-title-is-not-same-song.md) | 2026-12-30 | The same title does not mean the same song; compare the words and people too | In force, not yet built (#2441) |
| [D-189](189-skip-existing-songs-compares-words-too.md) | 2026-12-30 | Skip songs already there compares the words as well | In force (#2441) |
| [D-190](190-sent-lyrics-never-attach-on-title-when-words-differ.md) | 2026-12-30 | Sent-in lyrics never attach on a title match when the words differ | In force (#2461) |
| [D-191](191-separate-sent-in-song-is-public-marked-unverified.md) | 2026-12-30 | A separate song from sent-in lyrics is public, marked unverified | In force (#2461) |
| [D-192](192-sent-lyrics-may-not-use-the-sites-own-source-label.md) | 2026-12-30 | Sent-in lyrics may not use the site's own source label | In force (#2461) |
| [D-193](193-counterpart-links-never-join-two-songs-of-one-songbook.md) | 2026-12-30 | Two songs of one songbook are never linked as counterparts | In force (#2441) |
| [D-194](194-copying-details-warns-on-confirmed-public-domain-songs.md) | 2026-12-30 | Copying details onto a confirmed public-domain song warns and keeps it confirmed | In force, not built (#2441) |
| [D-195](195-joining-imported-songs-always-lists-the-title.md) | 2026-12-30 | Joining imported songs never guesses: the title is always listed | In force (#1766) |
| [D-196](196-same-named-presentations-are-never-guessed.md) | 2026-12-30 | Same-named presentations in one upload are never guessed | In force (#2441) |
| [D-197](197-propresenter-album-text-is-built-from-tags.md) | 2026-12-30 | ProPresenter's Album text is built from tags, with a church default, a personal choice and a one-off | In force, not built (#2486) |
| [D-198](198-approving-a-correction-keeps-a-public-domain-confirmation.md) | 2026-12-30 | Approving a correction on a confirmed public-domain song warns and keeps it confirmed | In force (#1766) |
| [D-199](199-order-of-work-backend-web-apple-launch-android.md) | 2026-12-30 | Order of work: backend and web, then Apple, testing and launch, then Android | In force |
| [D-200](200-the-restore-repair-goes-to-the-live-sites-on-its-own.md) | 2026-12-30 | The restore repair goes to the live sites on its own, once built and checked | In force, not built (#2375) |
| [D-201](201-after-a-restore-everybody-is-signed-out-once.md) | 2026-12-30 | After a database restore, everybody is signed out once | In force, built (#2375) |
| [D-202](202-after-launch-one-long-lived-branch-per-platform.md) | 2026-12-30 | After launch, each platform gets one long-lived work branch | In force, not set up (after launch) |
| [D-203](203-every-action-and-api-call-is-logged.md) | 2026-12-30 | Every action and API call is recorded in the activity log, success or failure | In force, not built |
| [D-204](204-live-service-checks-are-logged-as-a-summary.md) | 2026-12-30 | Frequent live-service checks are logged as a summary line | In force, not built |
| [D-205](205-plain-file-fetches-are-not-logged.md) | 2026-12-30 | Fetching plain files is not recorded in the activity log | In force |
| [D-206](206-two-small-hardening-fixes-go-live-now.md) | 2026-12-30 | Two small hardening fixes go to all live sites now | In force, being built |
| [D-207](207-the-stages-become-github-milestones-and-one-project-board.md) | 2026-12-30 | The stages become GitHub milestones and a GitHub project, kept up to date | In force, being set up |
| [D-208](208-the-owner-moves-the-new-version-to-the-public-site.md) | 2026-12-30 | The owner moves the full new version to the public site by pull request | In force |
| [D-209](209-the-owner-reviews-the-after-launch-ideas.md) | 2026-12-30 | The owner reviews the ideas placed after launch | In force, review owed |
| [D-210](210-three-large-features-stay-before-launch.md) | 2026-12-30 | Three large features stay before launch | Superseded in part by D-211 (timed lyrics only) |
| [D-211](211-timed-lyrics-moves-to-after-launch.md) | 2026-12-30 | Lyrics that follow the music in time move to after launch | In force |
| [D-212](212-debug-output-for-signed-in-administrators-only.md) | 2026-12-30 | Debug output on the test sites is shown to signed-in administrators only | In force |
| [D-213](213-only-the-setup-page-creates-the-first-account.md) | 2026-12-30 | Public sign-up never creates the first account; only the setup page does | In force |
| [D-214](214-encrypt-database-backups.md) | 2026-12-31 | Database backups are to be encrypted | In force |
| [D-215](215-activity-log-keep-time-is-a-setting.md) | 2026-12-31 | How long activity-log lines are kept is a setting for global administrators | In force |
| [D-216](216-usage-records-survive-permanent-deletion.md) | 2026-12-31 | Licence-usage records are kept when a song is permanently deleted | In force |
| [D-217](217-backup-recovery-key-in-password-manager.md) | 2026-12-31 | The backup recovery key is kept in a password manager with a second copy | In force |
| [D-218](218-encrypt-old-backups-then-delete.md) | 2026-12-31 | Old unencrypted backups are encrypted, checked, then deleted | In force |
| [D-219](219-keep-only-copy-log-lines-without-personal-data.md) | 2026-12-31 | Log lines that are the only copy of song information are kept without personal data | In force |
| [D-220](220-app-icon-soft-glass-board.md) | 2026-12-31 | The Apple app icon uses a soft glass burgundy board | In force |
| [D-221](221-optional-high-contrast-app-icon.md) | 2026-12-31 | People can choose a black-and-white high-contrast app icon | In force |
| [D-222](222-restore-confirmation-word.md) | 2026-12-31 | A restore is confirmed by typing the word RESTORE | In force |
| [D-223](223-release-the-backport-workflow.md) | 2026-12-31 | The security backport workflow goes to main now | In force |
| [D-224](224-clean-up-empty-duplicate-sections-by-card.md) | 2026-12-31 | Empty duplicate song sections are removed by a card on Database setup | In force |
| [D-225](225-pause-admin-pages-during-restore.md) | 2026-12-31 | Admin pages and the editor pause while a backup is restored | In force |
| [D-226](226-song-titles-shown-in-title-case.md) | 2026-12-31 | Song titles are always shown in Title Case | In force |
| [D-227](227-new-song-titles-converted-to-title-case.md) | 2026-12-31 | Titles of new songs, typed or imported, are converted to Title Case automatically | In force |
| [D-228](228-title-case-in-each-language.md) | 2026-12-31 | Title Case applies to every language, using that language's own small words | In force |
| [D-229](229-one-android-app-for-google-fire-and-aosp.md) | 2026-12-31 | One Android app fully supports Google Android, Fire OS / Fire TV and AOSP | In force |
| [D-230](230-android-is-one-build.md) | 2026-12-31 | The Android app is one build for every Android device | In force |
| [D-231](231-titles-with-no-language-capitalise-every-word.md) | 2026-12-31 | A title with no language set has every word capitalised | In force |
| [D-232](232-a-title-is-adjusted-when-a-language-is-set.md) | 2026-12-31 | A title is adjusted when a language is set later | In force |
| [D-233](233-title-clean-up-select-all-includes-no-language.md) | 2026-12-31 | "Select all clear changes" includes titles with no language set | In force |
| [D-234](234-one-deploy-queue-on-all-four-branches-and-old-logs-removed.md) | 2026-12-31 | One deploy queue on all four branches, and 21 old deploy logs removed | In force |
| [D-235](235-release-the-upload-folder-check-and-leave-the-upload-sign-in.md) | 2026-12-31 | Upload folder check to four branches; upload sign-in left as it is | In force |
| [D-236](236-merge-asks-about-files-arriving-on-a-song-with-confirmed-music.md) | 2027-01-01 | Merge asks about files arriving on a song with confirmed music | In force |
| [D-237](237-a-merge-moves-chords-only-when-certain.md) | 2027-01-01 | Merge moves chords only when certain, otherwise asks | Superseded in part by D-238 (asking before deleting chords) |
| [D-238](238-a-merge-copies-details-across-and-keeps-the-other-copy-hidden.md) | 2027-01-01 | Merge copies details when confident, asks when unsure, keeps the other copy hidden | In force |
| [D-239](239-copy-all-answers-details-only.md) | 2027-01-01 | Copy all in a run of merges answers details only | In force |
| [D-240](240-exports-can-split-slides-every-few-lines.md) | 2027-01-01 | Slide exports can split every few lines, set by church, person or download | In force |
| [D-241](241-how-a-leftover-line-is-handled-is-a-setting.md) | 2027-01-01 | What happens to a leftover line is a setting; strict count by default | In force |
| [D-242](242-collections-get-a-slide-export-straight-after.md) | 2027-01-01 | Collections get a presentation export straight after | In force |
| [D-243](243-a-merge-warning-is-kept-with-the-kept-song.md) | 2027-01-01 | What a merge must remember is recorded with the kept song | In force |
| [D-244](244-the-old-editor-lines-number-is-not-carried-over.md) | 2027-01-01 | The old editor lines-per-slide number is not carried over | In force |
| [D-245](245-older-branches-get-tool-updates-with-releases.md) | 2027-01-01 | Older branches get newer build tools with the next releases | In force |
| [D-246](246-iphone-bar-has-number-instead-of-live-and-tv.md) | 2027-01-01 | The iPhone's five bottom buttons include Number instead of Live & TV | In force |
| [D-247](247-the-library-tab-is-called-my-library.md) | 2027-01-01 | The Library tab in the Apple apps is called "My Library" | In force |
| [D-248](248-a-release-is-each-approved-move-to-a-site.md) | 2027-01-01 | A release is each approved move of work up to a site | In force |
| [D-249](249-delete-buttons-are-outlined-beside-burgundy.md) | 2027-01-01 | Delete buttons are outlined beside burgundy main buttons | In force |
| [D-250](250-the-musician-link-check-goes-live-with-the-data-fix.md) | 2027-01-01 | The public musician page link check goes live with the musician data fix | In force |
| [D-251](251-song-and-songbook-link-checks-go-with-the-data-fix.md) | 2027-01-01 | The song and songbook link checks go live with the musician data fix | In force |
| [D-252](252-apple-app-remembers-the-public-domain-rule-through-sign-out.md) | 2027-01-01 | The Apple app remembers the public-domain-only rule through sign-out | In force |
| [D-253](253-a-sung-part-takes-a-role-a-musician-or-both.md) | 2027-01-01 | A sung part takes a role, a musician, or both | In force |
| [D-254](254-the-page-not-found-fix-goes-to-all-four-sites-now.md) | 2027-01-01 | The page-not-found fix goes to all four sites now | In force |
| [D-255](255-a-new-singer-name-is-always-added-to-musicians.md) | 2027-01-01 | A new singer's name is always added to Musicians | In force |
| [D-256](256-the-songbook-spelling-fix-goes-in-the-same-four-requests.md) | 2027-01-01 | The songbook spelling fix goes in the same four requests | In force |
| [D-257](257-the-apple-saved-songs-fault-is-fixed-now-with-one-rule.md) | 2027-01-01 | The Apple saved-songs fault is fixed now, with one rule | In force |
| [D-258](258-a-works-number-follows-a-corrected-typo.md) | 2027-01-01 | A Work's number follows a corrected typo | In force |
| [D-259](259-old-work-pairs-are-tidied-from-a-list.md) | 2027-01-01 | Old Work pairs are tidied from a list | In force |
| [D-260](260-a-database-card-tidies-songbook-code-capitals.md) | 2027-01-02 | A database card tidies songbook code capitals | In force |
| [D-261](261-the-apple-song-requests-fault-is-fixed-now-with-one-design.md) | 2027-01-02 | The Apple song-requests fault is fixed now, with one design | In force |
| [D-262](262-differing-ccli-warns-only.md) | 2027-01-02 | A differing CCLI number warns only | In force |
| [D-263](263-remember-which-work-numbers-came-from-a-song.md) | 2027-01-02 | Record which Work numbers came from a song | In force |
| [D-264](264-nothing-is-saved-while-an-unlicensed-person-follows-a-service.md) | 2027-01-02 | Nothing is saved while an unlicensed person follows a service | In force |
| [D-265](265-page-picture-download-is-built-now.md) | 2027-01-02 | The page-picture download is built now | Superseded by D-267 |
| [D-266](266-the-website-follows-the-same-no-saving-rule.md) | 2027-01-02 | The website follows the same no-saving rule | In force |
| [D-267](267-page-picture-download-waits-for-uploads.md) | 2027-01-02 | The page-picture download waits for uploads | In force |
| [D-268](268-imports-may-reuse-a-removed-songs-number.md) | 2027-01-02 | Imports may reuse a removed song number | In force |
