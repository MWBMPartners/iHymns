# Handoff — current state (overwritten each time; the 24 December 2026 version, with all its detail, is `.claude/sessions/2026-12-24-HANDOFF.md`)

**Updated:** 2026-12-25 · **Main AI tool:** Claude Code · **Working branch:** `chore/llm-rules-v3.8.0` (HEAD is the commit that carries this file; before it a6a79163) · **Standards that apply:** B1–B4, B6, B7, B8, B9, B11–B14 (web, PHP, MySQL, Swift; Android/Kotlin later)

## Done
- **Accounts programme (#2300), web phases W0 to W14** are built, with their help pages, privacy page, terms, changelog, What's New lines and `api-docs.yaml` (plan `docs/plans/accounts-ux-2300.md`; decisions D-035 to D-049; rules 54 to 56, 61, 62 in `.claude/CLAUDE.md`). W15 close-out is done in the repo; the wiki is not (see below).
- **Brand (D-054 to D-057, #2298, #2275):** the Hymn Board mark replaces Doorway H and is approved as the base. It is now the app icon on every Apple platform (iPhone/iPad/Vision light, dark, tinted; Mac; Watch; Apple TV layers and Top Shelf), drawn by `appApple/Scripts/make-icons.sh` from `appApple/Brand/HymnBoard/`. Builds passed for macOS, iOS, visionOS, tvOS and watchOS simulators; not reviewed by a second AI tool; real devices NOT RUN. The animated opening is built (shared `IHOpeningView` in `IHDesign`, Settings switches **Show opening** / **Opening sound** on every platform, Bitter acknowledgement added, guard `tests/test-apple-opening.js`); builds passed for macOS, iOS, visionOS, tvOS and watchOS simulators; Simulator playback, sound, VoiceOver and real devices NOT RUN. Launch screen: burgundy `UILaunchScreen` (colour `LaunchBackground`, picture `LaunchLogo`, `Scripts/make-launch-screen.sh`) in `Apps/iHymns/Generated/Info.plist` for iPhone/iPad/Vision; the opening is skipped when VoiceOver is running (my reading of the owner's accessibility principles, not a recorded decision); not reviewed by a second AI tool; white-flash check, Simulator playback and real devices NOT RUN; on an iPad or other wide screen the launch mark is smaller than the opening's board (the opening scales with the screen, a launch picture cannot), and the opening's board starts at zero opacity for its first 4% so the mark briefly disappears at hand-over. Still to do: store pictures (after the brand work, D-043).
- Apple TV work for the programme (#2331): shelf Home, sign-in by code or phone, phone remote, keep-awake, VoiceOver and Larger Text, backdrops, Siri search. Logo direction D-053 (Doorway H) is recorded.
- P0 Keychain safety work (#2317, #2318): details in the 24 December handoff and D-040. Use only `bash appApple/Scripts/swift-test-isolated.sh` for Swift tests.

- **Apple accounts phase A1 (#2300):** API calls, model types, `AccountReason`, VoiceOver labels and the icon-button guard are built (no screens). Next: A2 to A7. Found: set-list duplicate has no server action (client-side, phase A5); the old `AccountDeleteReauth` has no Apple proof (use `AccountProof.apple`); data download is held in memory (up to 32 MiB); reading order is #2329 (untouched). NOT RUN: real-device VoiceOver, simulator runs, live server. IHFeaturesTests has unrelated TV projection failures (#2365).

## In flight / not reviewed
- Almost all of the above has **not been reviewed by a second AI tool** (Codex review owed, A6).
- Public-domain gating (#2280), iPhone Duo (#2283), editor safety (#2286), Apple blockers and screenshots (#2275, #2278, #2282), local checks (#2272), Apple release flow (#2273), tags and releases (#2270): state and commits are in the 24 December handoff and the tracker.
- **NOT RUN:** anything that needs a real MySQL (the daily deletion run, its claims and locks, the real-database tests); the Apple app's account screens (plan phases A1 to A7); real Apple TV, Watch, Siri and VoiceOver runs; a live daily call.

## Next
1. Run the real-database tests once against a real MySQL (they must pass before the deletion switch is turned on).
2. Codex review of the accounts and Apple TV work, then one pull request to `alpha` when the owner asks (C10).
3. Apple account screens A1 to A7, then Android (D1).
4. Wiki pages (the local `iHymns.wiki/` folder does not exist on this machine): Accounts and sign-in, Settings, Set lists (Undo, Recently deleted, Earlier versions), Deleting an account, Public profile, Apple TV, API (`account_delete` `when`), and the permissions page (#1715).

## Waiting on the owner
- **Before the deletion switch:** the real-database tests must have passed once (see Next 1).
- **Daily deletion call (after the code is live on alpha, beta AND production, since they share one database):** (1) press the accounts database card on `/manage/setup-database`; (2) on `/manage/configuration` under Account deletion press Generate key and copy it; (3) in the hosting panel add ONE daily job (about 03:15), production address only: `curl -fsS -X POST -H "X-Account-Deletion-Key: <key>" "https://<production address>/account-deletion-run"`; (4) run it once by hand, the card should say "Last run: just now"; (5) tick the sites that offer the 30-day option. After restoring a database backup: pause the job, press "Move all waiting deletions back by 30 days", restart it.
- **Apple TV Top Shelf:** the shelf extension reads a small file in an App Group (storage shared by the app and its extension). The App Group has to be created in the Apple developer account and added to the app and extension, and the Top Shelf extension target added in Xcode. Plan: `docs/plans/apple-tv-programme.md`; runbook: `appApple/dev-docs/Provisioning-Runbook.md`. Project-file changes need the owner's approval.
- **#2096:** decide whether to make the repository private or pay for a history rewrite (copyrighted files and an old password hash remain in history).
- Create the `release-candidate` branch on GitHub from `main` (blocked for AI tools). Approval is needed before any push to protected branches, pull request, tag or upload.
- Apple release setup (store key, certificates, TestFlight group names): `appApple/dev-docs/Apple-Credentials-Setup-Guide.md`.
- Keychain recovery tool: disposable VM work is #2319; never run it on this Mac.
