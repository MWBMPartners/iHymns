# Building and testing the Apple app on your own Mac

Owner decision (2026-11-24): GitHub builds the Apple app only while the repository is public (that is already how
`apple.yml` is set up). The real work, testing and uploading happens on your own Mac, with one command:
`appApple/Scripts/check.sh`. Plan: `.claude/apple-local-builds-plan.md`.

First run on a Mac: 2026-11-29, Xcode 27.2. `doctor`, `lint`, `test` and `build` have been run; `device` and `release` have not.

## Set up once

1. Install Xcode 27.1 or newer and open it once so it finishes installing (iPhone Duo support needs 27.1 or later).
2. `brew install swiftlint fastlane` (fastlane is only for uploads) and Node 22 or newer (for the Apple guards). The
   Xcode project is kept in the repository, so no project generator is needed (see `Native-Xcode-Migration.md`).
3. Download the simulator runtimes the build needs: `xcodebuild -downloadPlatform tvOS` and `-downloadPlatform watchOS`.
4. Xcode > Settings > Accounts: sign in with the Apple ID on the iHymns team.
5. Run `appApple/Scripts/check.sh doctor`. It lists what is missing and installs nothing.

## The commands

| Command | What it does |
|---|---|
| `check.sh doctor` | Checks the tools. |
| `check.sh lint` | Size budget, secrets search, privacy-manifest check, SwiftLint, the Apple Node guards. |
| `check.sh test [--no-parallel]` | The iHymnsKit package tests. CI uses `--no-parallel`. |
| `check.sh build` | Unsigned builds: macOS, iOS Simulator (with the Watch app, which CI cannot afford), tvOS Simulator, package builds. |
| `check.sh all` | doctor, lint, test, build, then ONE line to paste into the pull request: `Apple local check passed on <commit>, Xcode <version>`. |
| `check.sh device "<name>"` | Debug build signed with your team, installed on a connected iPhone, iPad or Apple TV. Debug talks to `dev.ihymns.app` (alpha). |
| `check.sh release alpha\|beta\|rc\|appstore` | Build, sign and upload from this Mac for iPhone/iPad (with Watch), Apple TV, Apple Vision and Mac. `alpha` goes to the TestFlight internal group AND the private external group (D-016); `beta` and `rc` to a public external group; `appstore` to the App Store. Each build is stamped with its channel so it talks to the right server: alpha `dev.ihymns.app`, beta `beta.ihymns.app`, rc `rc.ihymns.app`, appstore `ihymns.app` (D-015). |

Logs for each step are in `appApple/build/check-<time>/`. A failed step does not stop the others.

## Where the secrets live (never in the repository)

- `~/.config/ihymns/apple-release.env`, permissions 600, three lines: `APPLE_TEAM_ID=...`, `ASC_KEY_ID=...`, `ASC_ISSUER_ID=...`, plus the TestFlight group names (not secret): `TESTFLIGHT_ALPHA_INTERNAL_GROUP`, `TESTFLIGHT_ALPHA_EXTERNAL_GROUP`, `TESTFLIGHT_BETA_GROUP`, `TESTFLIGHT_RC_GROUP`. Set the ones for the lanes you use; a lane stops before building if its group name is missing.
  The script refuses to read it if anyone else could read it.
- `~/.appstoreconnect/private_keys/AuthKey_<ASC_KEY_ID>.p8`, permissions 600 (the App Store Connect API key).
- The Apple Distribution certificate stays in your login keychain (Xcode > Settings > Accounts > Manage Certificates).
- Not needed on your Mac: `APPLE_CERTIFICATE`, `APPLE_CERTIFICATE_PASSWORD`, `APPLE_PASSWORD`. They exist only so a GitHub machine can rebuild a keychain.

`.gitignore` ignores `*.p8` and `apple-release*.env`, so one cannot be committed by accident.

## What `release` refuses to do, and what it leaves behind

- It refuses unless `HEAD` is already on `origin/<alpha|beta|release-candidate|main>` and the working tree is clean.
- It uses the Fastfile's local mode (`IHYMNS_LOCAL_SIGNING=1`): no throw-away keychain, your own certificate and key file.
- It puts the stamped `Versioning.xcconfig` back afterwards, so a release never leaves a changed file.
- It adds one line to `appApple/dev-docs/release-log.md` (date, version, build number, lane, commit, Xcode, who). Commit that
  line in a small pull request with a build-only title, for example `chore(apple): record TestFlight build 1.0.0 (202611241530)`.
  No git tag and no GitHub Release (rule #46).

## Real-device tests for one sign-in per device (PR 3b)

Set up: two iPhones or iPads on one Apple ID with iCloud Keychain on, plus an Apple TV, each with Developer Mode on and
paired in Xcode. On `dev.ihymns.app/manage/configuration` tick **alpha** for account sync (`profile_sync_channels`) and
device sign-in (`device_signin_channels`), and check the migration cards show applied. "Old build" = alpha commit
`807c5b40` (built from a second checkout with `git worktree add`); "new build" = current alpha. Keep the web
Settings > Devices list open on a computer.

| # | Do | Expect |
|---|---|---|
| 1 | Old build on both devices, sign in on one; then new build on device A only | B stays signed in; the list shows A by name plus an "Older app version" row |
| 2 | Sign out on A | B stays signed in; reopening A does not sign it back in |
| 3 | New build on a third device (or delete and reinstall on A) with automatic sign-in on; again with it off | On: signs in by itself, own row. Off: asks to sign in |
| 4 | Restore a device from backup (spare device; optional) | It gets its own new row; the old device's sign-in is not copied |
| 5 | Web "Sign out everywhere" | Every device is signed out on next open; none signs back in by itself |
| 6 | Reset the password on the web, then install fresh on a device | The automatic key no longer works; it asks to sign in |
| 7 | Apple TV: new build | Own sign-in, no automatic key; note whether tvOS syncs keychain items at all |
| 8 | Airplane mode on A, first launch after updating to the new build | Still signed in on the old shared sign-in; swaps to its own on the next online launch |
| 9 | Live Activity running on the iPad, then sign out on the iPhone | The iPad's Live Activity keeps updating |

Also check: theme and text size changed on the web reach the app; signing out with unsent changes (airplane mode, edit a
set list) asks first. Record each result, device, build commit and Xcode version as a comment on epic #2180.

## What is blocked

- `release` cannot succeed until signing is set up in App Store Connect (#2101). The app icons are in place (#2274); that App Store Connect accepts them is not yet proved (#2100).
- `device` needs only your development team, so it can be tried first.

## Running the package tests

Use `bash appApple/Scripts/swift-test-isolated.sh` (or `bash appApple/Scripts/check.sh test`). Never run package tests directly or via Xcode. The script checks service and folder denial, keeps SwiftPM’s manifest sandbox for compilation, then runs each declared Swift Testing bundle in the Keychain-denying sandbox. It requires a nonempty report. A missing helper, absent refusal or unrecognised bundle layout stops the run. Xcode UI launches also need the deny marker in each app process. Only run UI tests in a disposable environment.

- Run `node tests/test-apple-keychain-isolation.js` and `node tests/test-apple-keychain-custody.js` before tests.
- Repeat with `--filter LANRemoteIdentityStoreTests` to check resource counts and concurrent loads.
- Use `bash appApple/Scripts/swift-test-isolated.sh --recovery-core` for invented inventories only. Never point the executable at a personal Keychain. Standard builds refuse deletion. See #2319 for the disposable VM gate.
- On an isolated Mac with loopback permission use `IHYMNS_LAN_LOOPBACK_TESTS=1 bash appApple/Scripts/swift-test-isolated.sh --no-parallel --filter LoopbackTests`. Check the rejection cases individually. Default runs skip live connections. Do not weaken the sandbox to obtain access.
- Keep older branches quarantined until they have the central client, memory doubles, app launch markers, guarded runner and checks together. A disposable machine cannot reveal a leak that spans runs unless tests also count resources.

### TV identity and removal (#2317, #2318, D-040)

Load the single private key and public certificate record under the process lock. Match legacy keys by their public half. Ambiguous reads stop repair. Certificate items are read only. A renewed or irrecoverable identity changes its pin and requires pairing again. A failed removal must remain visible. Retry until removal is confirmed. An independent local denial flag backs up the Keychain marker if both the update and delete fail. The flag is not a credential and cannot grant access. The app synchronises and checks the flag. If neither storage system can save a denial, retry before restart. For sign-out the signed-out mark must precede deletion and prevent restoration of a leftover token.

Before release, upgrade an already paired physical Apple TV with disposable credentials. Confirm the pin survives restart and upgrade, the remote still connects, replacement prompts for pairing, and a removed remote stays denied after restart. Check failed removals and retry on isolated fixtures. Never publish pins or personal diagnostics.
