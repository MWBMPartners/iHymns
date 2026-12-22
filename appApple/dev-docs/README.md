> **22 October 2026:** Open the tracked `appApple/iHymns.xcodeproj`.
> Run `Scripts/bootstrap.sh` only to check that the project files are present.
> There is no generation step; see
> [Native-Xcode-Migration.md](Native-Xcode-Migration.md).

# `appApple/dev-docs/` — developer documentation (NEVER shipped)

Everything in this folder is **developer/admin documentation only**. It is
deliberately kept **out of the app bundle** — none of it is packaged into any
iHymns Apple app (iOS / iPadOS / macOS / tvOS / watchOS / visionOS / widgets)
or submitted to TestFlight / the App Store.

## Why it can't ship

The tracked Xcode project (`appApple/iHymns.xcodeproj`) lists each target's
source and resource files one by one. This `dev-docs/` folder is a sibling of
`Apps/`, and nothing in it is added to any target, let alone a "Copy Bundle
Resources" phase. A file only ships if somebody adds it to a target, so never
add a Markdown or other developer file to one. (Before 22 October 2026 a
`**/*.md` exclude rule also guarded this; the project has no such rule now.)

## The convention

- **Developer docs → `appApple/dev-docs/`** (this folder). Never shipped.
- **If you ever need docs that SHOULD ship** (in-app help content, licences,
  etc.), do NOT put them here — add them under a target's `Sources/` (or a
  `Resources/` folder) and declare them explicitly (add them to the target in
  Xcode, or use a SwiftPM `.copy(...)`/`.process(...)` in
  `Packages/iHymnsKit/Package.swift`). Shipping is opt-in and explicit; dev docs
  are never shipped by default.

## Contents

- `Provisioning-Runbook.md` — owner/developer runbook for Apple App ID,
  capabilities, App Store Connect, Sign in with Apple key + `.p8`, secret
  provisioning (#1466), CarPlay, and the verification walkthrough.

## Set lists: unknown keys and keep-awake (#2305 phase A1)

- `Setlist` and `SetlistSongEntry` (IHModels) keep every JSON key they do not know in `extras` (`JSONValue`) and write it back on sync, so the web's future leader notes (per song) and service plan/slots are never wiped by the app. The offline cache stores the set list's own extras in the new `extrasJson` column (migration `v8AddSetlistExtras`); song extras ride inside `songsJson`.
- `ServiceKeepAwake` (IHAppSupport) keeps the screen on during a service: `UIKitKeepAwake` (`isIdleTimerDisabled`, iOS/tvOS) or `ProcessInfoKeepAwake` (`beginActivity(.idleDisplaySleepDisabled)`, macOS); released on `end()` and `appDidEnterBackground()`. Not wired to a screen yet (phase A2 does that).
- Guard: `node tests/test-apple-setlist-roundtrip.js`.
