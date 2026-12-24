# Apple TV programme: build plan (#2331, decisions D-043 and D-044)

Written 2026-12-24 by an Opus planning agent from the real code and Apple's published documentation. Tier: Sonnet (medium effort) builds each phase; Opus (high effort) reviews. The second-tool review waits (D-039), so each commit says "not yet reviewed by a second AI tool". Order: web and server parts first, then Apple, then Android (D-028).

**Status:** plan only. Nothing is built, compiled or tested. Child issues of #2331 are still to be filed, one per phase.

# Part 1: the plan in plain words

## What people will notice

- **A proper first screen.** The TV opens on rows of large tiles: Continue, Song of the Day, Songbooks, Recently projected. One click puts a song on the screen.
- **A live banner on the Apple TV home screen** (Apple calls it the "Top Shelf") with today's song and the one you were on.
- **Lyrics made for a room.** Centred words, wider side margins, a small caption that fades, a few backdrops, and your church's logo.
- **A remote that is hard to get wrong.** Play/Pause moves to the next section. Blanking the screen needs a long press. A one-time screen teaches this.
- **Song numbers.** A number pad on the TV, and the same pad on the phone.
- **Your phone is the main remote.** From any song on the phone, tap "Show on TV". See the list of verses and tap the one you want.
- **Easy sign-in.** The TV asks your phone, you tap Approve. Nobody types a password with the TV remote. The TV then shows the songs your account may see.
- **Services, complete.** "Song 3 of 7", what is next, large cue cards such as "Prayer", and an "Order changed" notice.
- **No surprises mid-service.** Apple's screensaver stays away while lyrics are up. An idle TV fades to a quiet branded screen.
- **Voice.** "Find *amazing grace how sweet the sound* in iHymns" to Siri on the phone finds the song by its words.

## Phases

"Size" is S, M or L. Every build step is Sonnet at medium effort; every review is Opus at high effort.

| Phase | What | Model tier + effort | Depends on |
|---|---|---|---|
| T0 | Remote control groundwork: safe way to add new messages, and three bugs | Sonnet, medium (M) | none |
| S1 | TV sign-in with a code and QR picture; account section on the TV | Sonnet, medium (L) | none |
| S2 | One-tap approval from the paired phone | Sonnet, medium (M) | T0, S1 |
| S3 | Apple's own TV sign-in sheet | Sonnet, medium (M) | S1, **Q2** |
| S4 | Trial of Apple's "choose a nearby device" picker | Sonnet, medium (S, trial); Opus judges | S2, Q2, real devices |
| L1 | Lyrics look, contrast and Reduce Motion | Sonnet, medium (M) | none |
| L2 | Backdrops and church logo | Sonnet, medium (M) | L1; final colours need the brand (#2298) |
| L3 | Remote keys and the one-time overlay | Sonnet, medium (M) | L1 |
| N1 | Number pad | Sonnet, medium (M) | L3 |
| F1 | Service mode: full match with the web | Sonnet, medium (L) | L1 |
| I1 | Keep awake, and the idle screen | Sonnet, medium (S) | F1; final artwork needs the brand |
| H1 | Shelf Home | Sonnet, medium (L) | none (Continue uses S1 rules) |
| H2 | Live Top Shelf | Sonnet, medium (M) | H1, Q2 |
| R1 | "Show on TV" from anywhere on the phone | Sonnet, medium (L) | T0 |
| R2 | Verse list, preview, numbers, word search, set lists on the phone remote | Sonnet, medium (L) | R1, N1 |
| V1 | Siri finds songs by their words | Sonnet, medium (M) | none (Show on TV needs R1) |
| V2 | "Sing the song": a measured trial, not a promise | Sonnet, medium (S, trial); Opus judges | V1, Q3 |
| X1 | Accessibility pass on every TV screen, and "Larger text" | Sonnet, medium (M) | all TV screens above |
| M1 | Optional accompaniment, off by default | Sonnet, medium (M) | F1 |
| C1 | Close-out: help, wiki, WHATS-NEW, rules, full guard run | Sonnet, medium (S) | all above |
| P1 | App Store pictures | Sonnet, medium (M) | **last on Apple: only after the brand redesign is finished (#2298)** |
| D1 | Android: Google Assistant / Gemini and TV remote | plan only | Android's turn (D-028) |

## Words used here

- **Paired phone:** an iPhone or iPad that has already been linked to this TV on the same home or church network. The link is encrypted.
- **Channel:** which copy of iHymns is in use (test, beta or public). A TV and phone must be on the same one.
- **Store build:** the App Store version, which shows only songs confirmed to be in the public domain unless a licence says otherwise (D-017 to D-020).
- **Install id:** a random name each installed copy of the app gives itself.
- **Keychain:** Apple's locked storage for passwords and sign-ins.
- **Capability:** a flag one device sends to say "I understand this newer message".
- **Guard:** an automatic check that fails if a rule is broken. Here it reads the source code.

## Design rules for every phase

1. **One screen model.** The Siri Remote, the phone remote and a followed service all drive the one existing `ProjectionViewModel`. Never a second.
2. **The phone sends instructions, never words.** The TV fetches lyrics itself, under its own permissions. No lyric text and no sign-in token ever crosses the phone link.
3. **Hidden songs stay hidden.** "Song not available", never a title (rule #57). This covers tiles, the Top Shelf, captions and VoiceOver.
4. **Changing who is signed in empties the TV:** projected song, prepared songs, frozen picture, Home rows and Top Shelf data.
5. **The TV's sign-in lives only on the TV.** Built only in `AuthStorage.live()`; the synced automatic key is never built on tvOS (rule #56).
6. **No Keychain in tests** (rule #60). Package tests run only with `bash appApple/Scripts/swift-test-isolated.sh`, never a bare `swift test`.
7. **Status number plus a short machine word** says what went wrong, never the wording (rule #35).
8. **Guards find their targets in the tree** and are proved by breaking the thing and seeing red (rule #34). They use `tests/lib/swift-source.js`, because Swift cannot be compiled in the sandbox.
9. **Xcode project file and Info.plist changes** are made by one builder at a time, directly in the tracked project (D-003, D-004), never with XcodeGen.

# Part 2: facts

## Checked in the code

1. **Server sign-in by code already exists and no Apple code uses it.** `includes/device_code.php`, table `tblAuthDeviceCodes`, and the actions `auth_device_code_request`, `_poll`, `_link_lookup`, `_approve`, `_deny`. The web page is `/link` and it already fills in `?user_code=`. A code lasts 300 seconds and is checked every 5. Approval mints through `apiTokenMint()` and accepts the TV's install id.
2. The server also has Sign in with Apple (`auth_apple`, `includes/apple_siwa.php`). `AuthEndpoints.swift` says the app has no entry point for it yet.
3. The TV has no account section and no sign-out. "Sign in on this TV to show this song." is a dead end.
4. The TV tabs are Project, Songbooks, Search, Live, Settings. Songbooks and Search open a song page; they do not project.
5. `ProjectionCanvasView` is also used by `PhonePresentAccessory` and `TVServiceFollowView`, so a look change also reaches the phone's external screen. It uses fixed black, top-left text, 60-point margins and animation that ignores Reduce Motion.
6. Play/Pause blanks the screen at once in `ProjectionSceneView`.
7. The phone link (IHRP version 1) can already choose a song at a given section and line, prepare a song, move by section or line, and change what is displayed.
8. **Three remote bugs:** the text-size buttons send fixed sizes (0.9 and 1.1), so pressing again does nothing; the TV stores the theme but never uses it; the remote's header shows a song id, not a title.
9. **An older app cannot read a message type it does not know.** Decoding throws `unknownMessageType`. New messages must be capability-gated.
10. `RemoteControlView` stops the link when you leave that screen. This is why "Show on TV" elsewhere is impossible today.
11. The server already sends followers a `run` block (position, total, current, next) and `songUnavailable`. The Swift `LiveBroadcastSnapshot` carries neither.
12. `ServiceKeepAwake` supports tvOS, but only `SongPagerView` uses it.
13. The `search` action already searches lyrics. Siri's `SongEntityQuery` searches title, number and book only, and its folder is not compiled for tvOS.
14. The TV shares the bundle id `app.ihymns` with the phone. It has no entitlements file (Apple's list of special permissions). No target uses an App Group (storage shared between an app and its extension). The site's Apple association file already lists `app.ihymns` for saved passwords, but the phone's entitlements do not ask for that service.
15. #1561: the TV builds a second service engine sharing saved state with the app's main one. Safe today; it must be fixed before F1.

## Checked with Apple's documentation

| Question | Answer | Status |
|---|---|---|
| Can the TV silently use the phone's sign-in through iCloud Keychain? | **No.** Apple says tvOS does not synchronise an app's keychain items through iCloud. | VERIFIED (doc found: `kSecAttrSynchronizable`) |
| Can we use the "sign in once" feature streaming apps use? | **No.** It is TV Provider sign-in, for cable and satellite subscriptions. | VERIFIED (doc found: Video Subscriber Account) |
| Is there an Apple sign-in sheet for ordinary apps? | **Yes.** tvOS 15 can offer Sign in with Apple or a saved password through a nearby iPhone or iPad. | VERIFIED (doc found: WWDC21 10279 and its sample) |
| Does that need the same Apple Account? | Apple's sample says to use the same Apple ID on both, or alternatively set the phone up with the Apple TV by the linked support steps. | VERIFIED for the sample; exact behaviour in a church NOT VERIFIED |
| Can the TV list nearby devices to pick from? | **Yes.** DeviceDiscoveryUI, tvOS 16. Only devices signed in to the iCloud account, or iCloud family, of the TV's default user. Needs real devices. | VERIFIED (doc found) |
| Passkeys on tvOS? | tvOS 16 has them. iHymns waits for SIGNula.id (D-036, D-042). | VERIFIED; not planned |
| Can one TV keep separate people apart? | tvOS 16 can keep app data per TV user, with an entitlement. | VERIFIED (doc found); not planned |
| Does tvOS ask permission to use the local network? | No. | VERIFIED (doc found: TN3179) |
| Safe margins? | 60 points top and bottom, **80 points at the sides**. | VERIFIED (Human Interface Guidelines, tvOS layout) |
| Top Shelf extension? | tvOS 13 and later. Runs when the app is not open, with little memory. | VERIFIED (doc found: `TVTopShelfContentProvider`) |
| Can we stop the screensaver? | `isIdleTimerDisabled` is listed for tvOS. | VERIFIED listed; effect on a real TV NOT VERIFIED |
| Long press of Play/Pause? | SwiftUI's long-press is not listed for tvOS. UIKit has a Play/Pause press type and a long-press recogniser. | Parts VERIFIED; the combination NOT VERIFIED on a device |
| Siri phrases on Apple TV itself? | The code framework is listed for tvOS 16. Whether Siri on the TV runs other companies' phrases is unclear. | Availability VERIFIED; behaviour NOT VERIFIED, so do not promise it |
| Can Siri pass search words to our app? | Yes, `ShowInAppSearchResultsIntent`: iOS 17.2, macOS 14.2, tvOS 17.2. | VERIFIED (doc found) |
| Does Apple's newer Siri have a "hymn" category? | No. The closest is "system and in-app search". Custom actions are a developer preview: OS 27.3 or later and internal testers only, not public builds, and tvOS is not listed. | VERIFIED (doc found) |
| Turning speech into words? | `SpeechTranscriber` (OS 26, includes tvOS) is described for normal conversation. `DictationTranscriber` (iOS, macOS, visionOS 26) accepts hint words. | VERIFIED (doc found); accuracy on **singing** NOT VERIFIED |
| Can ShazamKit recognise someone singing? | **No.** It matches a particular recording. A catalogue of our own recordings would recognise those recordings being played, not a person singing or humming the tune. | VERIFIED that it matches recordings (doc found); "not suited to live performance" comes from an Apple developer forum answer, not a formal page |

The Xcode documentation tool was not approved for this agent, so Apple's public web pages were used.

## Settled from recorded decisions and principles (not asked again)

- Side margins are 80 points: D-043 asked for this to be confirmed, and it is.
- Sign-out on the TV records "signed out here" before deleting anything (rule #56).
- The new sign-in sheet offers Sign in with Apple and saved passwords only; no passkeys (D-036).
- Blackout stays available from the strip, the long press and the phone, so nobody loses the "panic" button.
- During a followed service the leader wins. The number pad and shelves say "You're following a service. Leave to choose a song."
- Backdrop, corner logo, text size and accompaniment are settings kept on that TV, with the plain choice as the default.

# Part 3: the phases in detail

## T0. Remote control groundwork

- **People see:** text size buttons that keep working, a theme choice that does something once L2 lands, and the song's name on the phone remote.
- **Build:**
  - Add optional capability flags. The TV already announces capabilities; the builder checks what the phone announces, and adds an optional list to its `hello` if there is none. A missing list means "older app: send only today's messages".
  - Text size: keep the message, but the phone sends an absolute value worked out from the TV's reported size. Add an optional `textScale` to the TV's `state`. If absent, the phone remembers what it last sent.
  - Add optional `backdrop` and `sectionCount` to `state`. Never a title or words.
  - The phone finds the title from its own catalogue. If it may not see the song: "Song not available".
- **Files:** `IHLive/LANRemote/IHRP*.swift`, `TVListenerActor+Messages.swift`, `TVProjectionBridge.swift`, `RemoteControlSurfaceView.swift`, `RemoteControlCoordinator*.swift`.
- **Server/API:** none.
- **Tests:** Swift tests for old phone with new TV, and new phone with old TV. New `tests/test-apple-remote-protocol.js`: lists every message case from the tree and fails if one added after today's baseline has no capability check at its sending place; fails if any payload has a field for lyric text, a title or a token. Break each to prove it.
- **Risk:** breaking mixed app versions. Only optional fields are added; the protocol version stays 1.
- **NOT RUN:** two real devices on different app versions.

## S1. Sign in with a code or QR picture

- **People see:** Settings has "Account". "Sign in" shows a large QR picture, a short code and "Scan with your phone, or go to ihymns.app/link". After approval: "Signed in as Ruth". Sign out is there too. "Sign in to show this song" now has a button.
- **Build:**
  - Endpoints and models for `auth_device_code_request` and `_poll`. A small `DeviceCodeSignInModel` follows the server's timing: wait on `authorization_pending`, slow down on `slow_down`, stop on `access_denied`, get a new code on `expired_token`, and show "not available here" on 503.
  - Show the web address the server returns, never a typed one, so the channel is always right.
  - Send the TV's install id as `deviceInstallId`, so signing in again replaces the earlier sign-in of this TV only.
  - Hand the token to the existing `SessionController` sign-in. The builder checks that this path applies the manual sign-in rules (clears "signed out here", saves to the not-synced store). The long device code stays in memory, never in logs or on screen.
  - After sign-in or sign-out, `AppRootViewModel+ContentScope` also clears the projected song, prepared songs, frozen picture, Home and Top Shelf data. If a song was blocked, try it again after sign-in.
  - The same screen says: "Anyone using this TV can open the songs your account allows."
- **Files:** `IHAPI/AuthEndpoints.swift` and decoding, `IHAuth/` (new model), new `IHFeatures/TVAccountView.swift` and `TVSignInView.swift`, `TVSettingsRemoteView.swift` (one row), `AppRootViewModel+ContentScope.swift`, `ProjectionViewModel.swift` (a `reset` for scope changes).
- **Server/API:** small and additive: record the TV's platform and version when it asks for a code, so the devices list says "Apple TV", not "Paired TV". Builder checks whether `tblAuthDeviceCodes` can hold this. If not, a proper migration (schema mirror, registry entry, real probe), gated so an un-migrated site still works. Update `api-docs.yaml`. `test-single-token-mint.php` must stay green.
- **Tests:** Swift tests for every reply above, with an in-memory store. Extend `tests/php/test-device-code.php`. New `tests/test-apple-tv-signin.js`: the TV never builds the synced key; the token goes only through `SessionController`; the reply is judged by status and reason; every clearing step is reached on scope change. Extend the custody and session guards.
- **Risk:** someone tricks a person into approving a stranger's TV. The approval page shows what is asking, and codes last five minutes with limited tries.
- **NOT RUN:** real Apple TV, real phone camera, live server.

## S2. Approve from the paired phone

- **People see:** on the TV, "Ask Ruth's iPhone". On the phone: "Sign in *Church Hall TV* as Ruth? Check the TV shows **WXYZ-1234**." Approve or Not now. The TV signs in a few seconds later.
- **Build:**
  - The TV starts S1, then sends only the **short code** to a trusted phone, using a new capability-gated `signInRequest` message. It never sends the long device code.
  - The phone looks the code up with `auth_device_code_link_lookup`, then calls `_approve` or `_deny` with its own sign-in. The account token never leaves the phone; the TV receives its own token from the server.
  - Only a paired and trusted phone may receive it. Never approve automatically. Phone signed out: offer sign-in first. Locked or app closed: the TV keeps showing the QR picture, because a closed phone app cannot hear the TV.
  - If the code is not found, say "This phone and TV may be using different versions of iHymns" (different channels).
- **Files:** `IHRP*.swift`, `TVRemoteControlCoordinator.swift`, `RemoteControlCoordinator*.swift`, new `IHFeatures/ApproveTVSheet.swift`, `IHAPI/AuthEndpoints.swift`.
- **Server/API:** none new.
- **Tests:** Swift: only trusted phones are asked; deny, expiry and channel mismatch. Extend `test-apple-remote-protocol.js`: the message has a short code and nothing else; approval is called only from a button's action.
- **Risk:** approving the wrong TV. The matching code and TV name are both shown.
- **NOT RUN:** real Apple TV with real iPhone.

## S3. Apple's own TV sign-in sheet

- **People see:** "Other ways to sign in" opens Apple's sheet. A nearby iPhone offers a saved iHymns password with Face ID, or Sign in with Apple. This is the closest thing to "streaming app" sign-in that Apple allows us.
- **Build:** `ASAuthorizationController` with password and Apple ID requests, sent to the existing password sign-in and to `auth_apple`. The builder reads `auth_apple` first: it needs a nonce, and it decides what happens when an Apple ID has no linked iHymns account. That case must ask the person, never quietly make a second account. If the captcha or a policy blocks password sign-in on tvOS, fall back to S1.
- **Files:** new `IHFeatures/TVSystemSignIn.swift`, `IHAPI/AuthEndpoints.swift`, a new TV entitlements file, `project.pbxproj`. The phone also needs `webcredentials:` if saved passwords are to work there.
- **Server/API:** none expected. The Apple team id must be set on the live site, or the association file is a placeholder.
- **Tests:** new guard: every domain in the TV entitlements is also in `DeepLinkRouter.allowedHosts`; only the two allowed request types appear. Extend `test-apple-project-membership.js`.
- **Risk:** signing changes can stop the TV build. Do this phase alone, and owner-side Apple account steps first (Q2).
- **NOT RUN:** everything about the sheet; it needs real devices and the owner's Apple account.

## S4. Trial: Apple's nearby-device picker

- **People see:** nothing yet. If it works well, first-time pairing becomes "choose your iPhone" with no code, for devices on the same iCloud account or family.
- **Build:** a small trial behind a debug switch, using DeviceDiscoveryUI on the TV and an application-service listener on the phone. Opus then writes one paragraph: adopt or drop. It would replace only the pairing step, never the approval step.
- **Files:** a new, separate trial file per app, and both Info.plists.
- **Tests:** a guard that the trial is not reachable in a store build.
- **Risk:** little use on a church TV signed in to a church Apple Account. This is why S2 comes first and S4 is optional.
- **NOT RUN:** all of it; the Simulator shows no devices.

## L1. Lyrics look

- **People see:** centred words, 80-point side margins, a small "Verse 2" or "Chorus" label, and a corner caption with the number and title that fades after a few seconds. It returns when the song changes or the strip opens.
- **Build:**
  - Add a `ProjectionStyle` value (alignment, margins, colours, caption rule), so TV and phone external screens share one look and the phone can use its own margins.
  - Colours come from `IHColorTokens`, with high-contrast and colour-blind-safe sets. No highlight relies on colour alone.
  - With Reduce Motion on: no glow movement and no slide; changes are instant or a plain short fade.
  - Long verses: shrink to a readable minimum, then split into pages that "next" walks through. Never cut words off. Right-to-left languages still centre, with their own direction.
  - Show the label by its custom name if there is one (rule #45).
  - The caption shows the public number and book label, not the raw song id.
- **Files:** `ProjectionCanvasView.swift`, new `ProjectionStyle.swift`, `ProjectionResolver.swift` (paging), `IHColorTokens`, `PhonePresentAccessory.swift` (passes its style).
- **Server/API:** none.
- **Tests:** Swift: paging never loses or repeats a line; one-line, 12-line and very long lines; contrast maths for each colour set (at least 7:1 for lyrics). New `tests/test-apple-tv-projection.js`: every animation in projection files is Reduce Motion-aware; no fixed colours outside the token file; side margin is 80. Update the allow-list in `test-native-feel-apple.js` downwards.
- **Risk:** pages change what "next" means for a phone or service. Pages stay inside the TV's section; the section number sent to others does not change.
- **NOT RUN:** readability from the back of a room.

## L2. Backdrops and church logo

- **People see:** Black (default) plus two or three brand backdrops, one light. When following a licensed church's service, its logo fills the Logo screen, and a faint corner mark can be switched on.
- **Build:**
  - A `ProjectionBackdrop` list: name, background, text colour set. Working colours first, swapped for brand tokens when #2298 lands. The phone's existing theme menu chooses from it.
  - Church logo: the server sends an address, and the TV loads the picture from `/org-logo.php`. Apple's image loading must not be assumed to draw SVG. The server therefore offers the address only for a PNG logo; otherwise the TV shows the church's name if sent, or "iHymns".
  - The logo is shown only while following, and removed on leaving.
- **Files:** `ProjectionCanvasView.swift`, `ProjectionStyle.swift`, new `ProjectionBackdrop.swift`, `TVSettingsRemoteView.swift`, `TVServiceFollowCoordinator.swift`, `IHAPI/LiveSyncDecoding.swift`.
- **Server/API:** add an optional `orgLogo` (address and type) to `service_join` for the projector role only, using the session's own organisation and `ihymnsOrgLogoResolveThemedAsset(…, 'projector', 'dark')`. A light backdrop needs the light choice, so send both when they exist. Licence checked on the server; `Channel` filter kept; never accept an organisation from the TV. `api-docs.yaml` updated.
- **Tests:** PHP: no logo for an unlicensed church, another channel, a non-projector or an SVG-only church. Extend `tests/php/test-org-logo-surfaces.php`. Swift: contrast for every backdrop, listed from the enum. Guard: a new backdrop without a contrast test fails.
- **Risk:** a poor-contrast logo on a light backdrop; the corner mark sits outside the lyric area.
- **NOT RUN:** real logos on a real TV; final brand colours.

## L3. Remote keys and the one-time overlay

- **People see:** Play/Pause goes to the next section. Holding it blanks the screen; pressing it again brings the words back. The first time you project, a clear picture of the remote explains this. "Show remote help" is in Settings.
- **Build:**
  - Replace `.onPlayPauseCommand` with one small UIKit view that owns both the short press and the long press, so one press never does both.
  - While blanked, a short press restores the words and does not move on.
  - If a real TV shows the long press cannot be made reliable, keep "next section" on the short press and leave blackout on the strip and phone. Report it; do not go back to instant blackout.
  - The overlay closes with any button, and can be read by VoiceOver. "Seen" is saved on that TV.
- **Files:** `ProjectionSceneView.swift`, new `TVPlayPausePressView.swift`, new `TVRemoteHelpOverlay.swift`, `ProjectionViewModel+Intents.swift`.
- **Server/API:** none.
- **Tests:** Swift: short, long, short-while-blank. Extend `test-apple-tv-projection.js`: no `.onPlayPauseCommand` and no blackout on a short press.
- **Risk:** the focus system may take the press. Check on a real TV before N1 builds on it.
- **NOT RUN:** the press itself on a real Siri Remote.

## N1. Number pad

- **People see:** "Number" on the Project screen: big keys 0 to 9, delete, a songbook choice, and the matching title before you press Show. The last songbook is remembered.
- **Build:** one shared `NumberEntryModel` (digits, book, match) built on the existing `CatalogueNumberQuery`, with a TV view now and a phone view in R2. Find songs only through the already-filtered catalogue. Unknown and hidden numbers both say "No song with that number here". Some books repeat or lack numbers: show all matches.
- **Files:** new `NumberEntryModel.swift`, new `TVNumberPadView.swift`, `ProjectionSceneView.swift` (strip button).
- **Server/API:** none (`search_num` exists if the catalogue is not loaded).
- **Tests:** Swift: leading zeros, repeated numbers, no book, hidden song. Guard: the model never reads an unfiltered song list.
- **Risk:** slow focus travel; keys sit in a phone-style grid with Show directly below.
- **NOT RUN:** speed of entry on a real remote.

## F1. Service mode: full match with the web

- **People see:** "Song 3 of 7 · Next: *Abide with Me*"; large cue cards ("Prayer", "Sermon"); "Song not available" for a song this TV may not show; a short "Order changed" notice.
- **Build:**
  - First fix #1561: the TV's engine gets its own saved-state name and its own presence token.
  - Read `run` and `songUnavailable` in the shared Swift models. Missing or odd values mean "no strip", never a failed update. Followers on iPhone can use the same fields later.
  - Next song hidden: "Next: song 4 of 7" (D-038). If the leader has turned the order off (`showOrder` false), no strip.
  - `songUnavailable` clears the old lyrics straight away; the previous song must not stay up under a new one.
  - "Order changed" follows the web's rule. The builder copies that rule and its test cases from the web follower module, rather than inventing one.
  - Cue cards use the L1 style and obey blackout and logo.
- **Files:** `IHModels/LiveSync.swift`, `IHAPI/LiveSyncDecoding.swift`, `IHLive` service engine, `TVServiceFollow{Bridge,Coordinator,View}.swift`, new `TVServiceStrip.swift`, `ProjectionCanvasView.swift` (cue card).
- **Server/API:** none; data is already sent.
- **Tests:** Swift decoding with saved replies made from `serviceMode_followerRunShape()`; stale updates ignored; hidden song clears the screen. Guard: every field that PHP function emits is read by Swift, with both lists taken from the tree; no code path puts a song id or title in the "not available" view.
- **Risk:** the TV shows the wrong song mid-service. Keep the existing "never go backwards" revision rule.
- **NOT RUN:** a leader, a TV and a phone on one channel (also #1339).

## I1. Keep awake and the idle screen

- **People see:** no screensaver while lyrics, a cue card, a blackout, a logo or a followed service is on. After about five minutes with nothing chosen, the "No song selected" screen fades to a quiet branded one. Any button wakes it.
- **Build:** `ServiceKeepAwake` is held while projecting or following and always released on leaving, on going to the background and on sign-out. A clock passed in from outside drives the idle timer, so tests do not wait. On the idle screen Apple's own screensaver is allowed again. Reduce Motion: a still picture. Slowly shift the artwork otherwise, which also protects older TVs from burn-in. It shows no song names.
- **Files:** `ProjectionSceneView.swift`, `TVServiceFollowView.swift`, `ServiceKeepAwake.swift`, new `TVIdleView.swift`.
- **Server/API:** none.
- **Tests:** Swift: hold and release in every state; idle never starts in a service. Guard: every place that holds has a release.
- **Risk:** a TV left on all week with a song up. After four hours with no input and no service, release and allow the screensaver.
- **NOT RUN:** the real screensaver; final artwork.

## H1. Shelf Home

- **People see:** Home is the first tab. Rows: Continue, Song of the Day, Songbooks, Recently projected. Click a song tile and it is on the screen. Empty rows are not shown. A paired-phone and sign-in hint appears when useful.
- **Build:**
  - Reuse `HomeViewModel` for the data; new TV-only views. One click calls the same projection intent as the picker. Songbook tiles open a song list, where a click also projects.
  - "Recently projected" is a new list kept on this TV: song ids and dates only, at most 20. Titles are looked up at display time through the filtered catalogue, so a song that becomes hidden disappears. Cleared on sign-in, sign-out and scope change.
  - What "Continue" shows on a shared TV depends on **Q1**; until answered, build the recommended choice.
  - Offline: show what is stored, with a Retry button. While following a service, tiles ask before leaving it.
- **Files:** `TVRootView.swift`, new `TVHomeView.swift`, `TVShelfRow.swift`, `RecentlyProjectedStore.swift`, `HomeViewModel.swift` (small), `AppRootViewModel+ContentScope.swift`.
- **Server/API:** none (`song_of_the_day` exists).
- **Tests:** Swift: hidden songs never listed; list cleared on scope change; duplicates move to the front. New `tests/test-apple-tv-home.js`: Home is tab 0; stored records have no title field; every shelf uses the filtered catalogue.
- **Risk:** tab numbers are fixed in code, so the builder names them and checks each use.
- **NOT RUN:** focus movement on a real TV.

## H2. Live Top Shelf

- **People see:** with iHymns in the top row of the Apple TV home screen, large tiles show Song of the Day and Continue. Choosing one opens and projects it. Before first use, or if anything is wrong, today's fixed picture is shown.
- **Build:**
  - A new Top Shelf extension target. The app writes a tiny file in a shared App Group: ids, titles and picture names that **the app has already checked**. The extension only reads it. It has no sign-in, no Keychain and no network.
  - Store builds write only confirmed public-domain songs, even when signed in: the banner is seen by anyone in the room. The file records its scope and date. The extension ignores it if the scope is wrong or Song of the Day is not today's.
  - Clear the file **before** a sign-out or scope change completes.
  - Tiles open the app with a link that `DeepLink` already understands. The builder confirms which link type a TV app receives and adds one if needed; the app checks permission again before projecting.
  - Artwork is drawn from brand tokens, with no photographs.
- **Files:** new `appApple/Apps/iHymnsTopShelf/`, `project.pbxproj`, TV entitlements, new shared `TopShelfSnapshot.swift`, `IHymnsTVApp.swift`.
- **Server/API:** none.
- **Tests:** Swift: snapshot round trip, wrong scope, old date, damaged file. Guard: the extension imports neither the sign-in nor the network module; every scope change reaches the clearing call. Extend `test-apple-project-membership.js`.
- **Risk:** new target and signing. The extension's bundle id must be registered (Q2). Build number and version must match the app.
- **NOT RUN:** a real Apple TV home screen.

## R1. "Show on TV" from anywhere on the phone

- **People see:** a "Show on TV" button on song pages, in search results and in set lists when a TV is paired. A small bar at the bottom says what is on the TV, with next and previous, on every screen. This is the "fling" the owner described.
- **Build:**
  - Move ownership of the remote link from `RemoteControlView` to the app root, with one coordinator. Leaving a screen no longer ends it. "Disconnect" does.
  - Apple pauses apps in the background. On return, reconnect quietly to the last trusted TV and read its state before sending anything.
  - No TV connected: the button connects to the last trusted TV, then shows the song. More than one: ask. Nothing sent twice: if the reply is lost, read the TV's state rather than sending again.
  - TV may not show the song: the phone says so and offers S2's sign-in.
  - Ask before replacing lyrics when another phone is in control or the TV is following a service.
- **Files:** `RemoteControlCoordinator*.swift`, `RemoteControlView.swift`, `RootContainerView.swift`, new `TVNowShowingBar.swift`, `SongDetailToolbar.swift`, search row and set-list views, `RemoteControlRelayHub` (Watch).
- **Server/API:** none.
- **Tests:** Swift: leaving a screen keeps the link; reconnect reads before sending; no double show. Guard: only one place creates the coordinator; no view's `onDisappear` stops it. Keep the launch-crash guard (`test-apple-launch-crash-shapes.js`) green: nothing starts networking before the first screen.
- **Risk:** battery and network use. Search for TVs only after someone has paired or asked.
- **NOT RUN:** real network drop, phone lock, two phones.

## R2. The full phone remote

- **People see:** the song's sections as a list. Tap "Chorus" and the TV goes there. A preview shows the words on the phone, with the current section marked. There is a number pad, search by words, and "Play this set list on the TV" with next song and previous song.
- **Build:**
  - Section taps use today's `selectSong` with a section number; no new message.
  - The preview uses the phone's own copy of the song, under the phone's permissions. If the TV's `sectionCount` differs, hide the list and keep next and previous.
  - Word search uses the `search` action with lyrics on, after a short typing pause; title search still works offline.
  - Number pad: N1's model with a phone view.
  - Set list: the phone keeps its place and sends one song at a time, using `prepare` for the next. A song the TV may not show is skipped only after asking.
  - iPad: two columns. Large touch targets; VoiceOver labels say "Show chorus on TV".
- **Files:** `RemoteControlSurfaceView.swift`, `RemoteSongPickerView.swift`, new `RemoteSectionList.swift`, `PhoneNumberPadView.swift`, `RemoteSetlistDriver.swift`.
- **Server/API:** none.
- **Tests:** Swift: section numbers match what the TV resolves, including repeated choruses and custom orders; set-list steps. Guard: no lyric text in any outgoing message (T0's guard).
- **Risk:** phone and TV disagree about song order. Both must use the one `ProjectionResolver`.
- **NOT RUN:** real devices; Watch.

## V1. Siri finds songs by their words

- **People see:** on iPhone, iPad and Mac: "Search iHymns for *how sweet the sound*". One clear match opens; several give a short list. With a paired TV: "Show this on the TV in iHymns". The Shortcuts app gets the same actions.
- **Build:**
  - `SongEntityQuery`: keep title, number and book first; then ask the `search` action with lyrics on. Use the server's order, a small limit and a short time-out, then fall back to local results.
  - Add `ShowInAppSearchResultsIntent`, which hands Siri's words to our search screen. This is the most dependable route, because our own search shows the choices.
  - Add a "Show on TV" action. Apple allows a limited number of ready-made phrases per app; eight are used. The builder confirms the limit (10 from memory, NOT VERIFIED) and drops none without asking.
  - Free text inside a ready-made Siri phrase may not be allowed; Siri may first ask "What words?". The builder confirms this in Apple's documentation.
  - Do not build on Apple's custom-action preview: public builds cannot use it. Revisit when Apple releases it.
  - Siri on the TV itself: compile the search action for tvOS only if a real-device check shows it works. Otherwise the TV has none, and the help says to use the phone. The TV's own search field already accepts dictation through Apple's keyboard (NOT VERIFIED on a device).
- **Files:** `IHFeatures/AppIntents/SongEntity*.swift`, new `SearchSongsIntent.swift` and `ShowOnTVIntent.swift`, `IHymnsAppShortcuts.swift`.
- **Server/API:** none. The search log keeps the words but not the person. Say so in the privacy page if it does not already.
- **Tests:** Swift: title beats lyric match; offline; hidden songs never offered. Guard: every phrase includes the app's name; results come only through the filtered search.
- **Risk:** Siri mishears old hymn words ("thee", "Ebenezer"). The search already falls back to matching any word.
- **NOT RUN:** Siri on every device.

## V2. "Sing the song": an honest trial

- **What can work:** the phone listens, turns the **words** you sing into text, and searches lyrics. A recognisable phrase, sung clearly by one person in a quiet room, could plausibly work.
- **What cannot be promised:** recognising a **tune**. Humming, "la la la", or an instrument will not work. Apple offers no humming search. ShazamKit cannot do it, even with our own catalogue. It would need a separate tune-matching system and melody data that iHymns does not hold.
- **Build:** a debug-only test page. Use `DictationTranscriber` with hint words, on the device where possible, and send only the resulting text to search. Never keep or upload the sound. Ask for the microphone only on tapping "Listen".
- **Measure:** at least 40 public-domain hymns, 5 or more singers with their consent, a quiet and a noisy room. Count how often the right song is in the first three results. Opus reports the figures, and Q3's rule decides.
- **Files:** new `IHFeatures/VoiceSearch/` (trial), microphone wording in the iPhone Info.plist only if it ships.
- **Tests:** Swift: poor text still finds the song, using saved example texts. Guard: no audio is written to disk or sent; not reachable in a store build until approved.
- **Risk:** disappointment. If shipped, call it "Say or sing some words (experimental)", never "Name that tune".
- **NOT RUN:** the whole trial; it needs people and devices.

## X1. Accessibility pass and "Larger text"

- **People see:** every TV screen works with VoiceOver and in a sensible order. "Larger text" on the strip steps up the lyric size and back round to normal.
- **Build:** list every TV screen from the tree; for each, labels, focus order, first focus and an announcement when lyrics change. VoiceOver must not read a whole verse over the singing: announce the section, and read the words when asked. The strip appears by itself when VoiceOver is on. High-contrast follows the system's Increase Contrast setting and can also be set by hand. "Larger text" uses the one text-size value from T0.
- **Files:** all `TV*.swift`, `ProjectionSceneView.swift`.
- **Server/API:** none.
- **Tests:** extend `test-native-feel-apple.js`: every TV view found in the tree has labels on icon-only buttons, and every animation respects Reduce Motion. Break one of each.
- **Risk:** source checks cannot hear VoiceOver. The device pass is the real test (#2330).
- **NOT RUN:** VoiceOver, Switch Control, Increase Contrast on a real TV.

## M1. Optional accompaniment

- **People see:** a setting, off by default: "Play accompaniment on this TV". When on, a Play button is in the strip for songs that have an allowed recording. Nothing ever starts on its own.
- **Build:** reuse `SongAudioPlaybackEngine`, which already has a tvOS branch. Offer a recording only if the server says it may be played and the music is confirmed public domain. The builder checks that the song reply tells the app this; if not, add a yes/no field through `includes/pd_scope.php`. Stop on song change, blackout or joining a service. In a followed service, only a person at the TV can press Play. Play/Pause on the remote still means "next section"; sound is controlled from the strip.
- **Files:** `ProjectionSceneView.swift`, new `TVAccompanimentModel.swift`, TV settings.
- **Server/API:** perhaps one additive field, with `api-docs.yaml`.
- **Tests:** Swift: off by default; stops in each case. PHP: an unconfirmed recording is never offered. Extend `test-apple-background-audio.js`.
- **Risk:** the system may send Play/Pause to the player while sound is on. Check on a real TV.
- **NOT RUN:** sound on a real TV.

## C1. Close-out

In-app help, `help/`, wiki (Apple TV, remote, sign-in), `WHATS-NEW.md`, `CHANGELOG.md`, privacy page (signing in on a TV, voice), App Review notes with a demo sign-in, `docs/HANDOFF.md`, issue comments and #2331. Run every guard and `swift-test-isolated.sh` on the owner's Mac. Add a rule to `.claude/CLAUDE.md` for the TV invariants above.

## P1. App Store pictures: last

**Not before the brand redesign (#2298) is finished** (D-043; it covers every Apple platform, #2275). Five pictures, each with a short caption and only public-domain songs: a centred verse, shelf Home, Live follow, iPhone as remote, number pad. Taken from the real app in the final brand. The builder checks Apple's current sizes and rules on the day, and shows no unbuilt feature. The Top Shelf fallback picture and icon are updated at the same time. NOT RUN: Apple's review.

## D1. Android: plan only, last

- Same phone remote and "Show on TV" ideas, and the same server sign-in by code for Android TV and Fire TV.
- Voice: Google is moving from Assistant to Gemini, and "AppFunctions" on Android 16 looks like the new route. These come from secondary reports: **NOT VERIFIED**. Check Google's own documentation when Android's turn comes.
- Word search uses the same server search. The same honesty on singing applies, and V2's figures will guide it.

# Build order

Three lanes, at most three builders. A builder owns the lane's files; nobody else edits them.

| Step | Lane A: the big screen | Lane B: phone link and sign-in | Lane C: home and voice |
|---|---|---|---|
| 1 | L1 | T0 | V1 (all but Show on TV) |
| 2 | L3 | S1 | wait for S1's shared-file changes, then H1 |
| 3 | N1 | S2 | H1 |
| 4 | F1 | R1 | H2 (sole owner of the project file) |
| 5 | L2 | R2 | V1's Show on TV (after R1), then V2 |
| 6 | I1, then M1 | S3 (project file, after H2) | rest |
| 7 | X1 | S4 (optional) | rest |
| 8 | C1, one builder, everything else stopped | | |
| Last | P1 after the brand, then D1 with Android | | |

**Files only one lane may touch at a time:**

| File | Owner |
|---|---|
| `ProjectionCanvasView`, `ProjectionSceneView`, `ProjectionViewModel` | Lane A. S1's small `reset` is handed to Lane A and lands before S1 |
| `IHRP*`, `RemoteControl*`, `TVSettingsRemoteView`, `AuthEndpoints` | Lane B. L2's setting row waits for a gap in Lane B |
| `TVRootView`, `HomeViewModel`, `AppIntents/` | Lane C |
| `AppRootViewModel+ContentScope` | S1 first, then H1 |
| `project.pbxproj`, entitlements, Info.plists | one phase at a time: H2, then S3, then S4 |
| `api.php`, `api-docs.yaml` | S1, L2 and M1, one at a time, **and never while an accounts phase (#2300) is editing them** |

If only a few phases can be done soon, do **S1, S2, L1, L3 and R1** first. They remove the dead-end sign-in, the accidental blackout and the hard-to-use remote.

# What needs the owner's real devices

NOT RUN here. Needed: an Apple TV 4K with Siri Remote, an iPhone, and ideally a second iPhone on another Apple Account.

1. S1 and S2: sign in by QR picture and by paired phone; sign out; check that songs disappear.
2. L3: short and long press of Play/Pause. **Do this early**, because N1 builds on it.
3. L1 and L2: read lyrics from the back of a room on every backdrop.
4. I1: thirty minutes on one verse without the screensaver, then five idle minutes.
5. F1: leader, TV and phone in one service (#1339).
6. R1: lock the phone, leave Wi-Fi and come back.
7. S3 and S4: Apple's sheet and picker, same account and different accounts.
8. H2: the Apple TV home screen. V1: Siri on phone and TV. X1: VoiceOver on every screen.

# Owner questions still open

None stops steps 1 to 3. Until answered, the recommended choice is built where it can be changed easily.

## Q1. On a shared TV, whose history does "Continue" show?

- **The decision:** when someone signs in on a TV, should the TV show songs they opened on their phone, or only songs shown on that TV?
- **Why it needs you:** D-043 asks for a Continue row and D-044 says the TV pulls in the account's **songs**. Neither says whether personal history comes too. A church hall TV is seen by everybody.

| Option | What people would see |
|---|---|
| A. This TV only (recommended) | Continue and Recently projected list only what was shown on this TV. Your account unlocks songs; your private reading stays on your phone. |
| B. Your account's history | Handy at home. In a hall, everyone sees what you looked at this week, and it could reach the home-screen banner. |
| C. A, plus a switch "This is my own TV" | Private by default; a home user can turn on B. A little more to build. |

- **Recommendation:** A now, with C later if people ask. It is the safe default and needs no warning text.
- **Need back:** A, B or C. **Blocks:** nothing; H1 starts with A.

## Q2. May we change the TV app's Apple permissions and add an extension?

- **The decision:** may a builder change the Xcode project to add the Top Shelf extension, shared storage, saved-password and Sign in with Apple permissions? You would register them in your Apple Developer account, or let Xcode do it on your Mac.
- **Why it needs you:** it changes how the app is signed, and only you can use that account. Earlier project-setting changes waited for you too (D-041).

| Option | What it would mean |
|---|---|
| A. Yes to all (recommended) | Live banner, and Apple's own sign-in sheet. The TV needs a new signed build. |
| B. Banner only | Sign-in stays with the phone and QR picture, which work without this. |
| C. No | The banner stays one fixed picture, which would not meet D-043. |

- **Recommendation:** A, done once, in H2 and then S3, with a build check after each.
- **Need back:** A, B or C. **Blocks:** H2, S3 and S4 only.

## Q3. How good must "sing the song" be before people get it?

- **The decision:** the pass mark for the trial in V2. It would match sung **words** only, never a tune.
- **Why it needs you:** a feature that often fails can annoy people more than no feature. That is a judgement about the product.

| Option | What people would get |
|---|---|
| A. Offer it, marked "experimental", if the right song is in the first three at least 7 times in 10 in a quiet room (recommended) | A useful extra, honestly labelled. Below that, only speaking the words is offered. |
| B. Offer it whatever the result | Available sooner; many wrong answers likely. |
| C. Do not try | Speaking or typing the words still works. No trial needed. |

- **Recommendation:** A.
- **Need back:** A, B or C, or another pass mark. **Blocks:** only V2.
