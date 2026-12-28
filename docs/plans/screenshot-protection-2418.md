# Plan: protect copyrighted words and sheet music from screenshots and recordings

**Issue:** [#2418](https://github.com/MWBMPartners/iHymns/issues/2418) · **Written:** 28 December 2026 · **Status:** plan only, nothing built. Waiting on the owner answers in section 12.
**Decisions carried out:** D-127, D-129, D-131. **Depends on:** #2419 phases 2a and 2b (user groups). **Build order:** server, website, Apple, Android last (D-028).

## 1. The short version

- **Apple gives ordinary iPhone, iPad and Mac apps no official switch that blocks screenshots.** Only Apple Vision has one. Android has one.
- The well-known iPhone trick (hiding words inside a password box) works by accident. Apple's own engineers say that is not what the password box is for and that it may stop working at any time. This plan does not recommend it.
- There is one **documented** Apple feature that might do the job: a picture layer that can be marked "protect from capture". It has to be measured on a real iPhone before anyone relies on it.
- **There is a clash to settle.** The features that hide words from screenshots may also hide them on a mirrored church screen, which D-127 says must keep working. Android's documentation says its feature does. Apple does not say, so it must be measured.
- Nobody can stop a photograph taken with a second phone. This is a deterrent, not a lock, and no text may promise otherwise.

### Words used here

| Word | Meaning |
|---|---|
| **Capture** | A screenshot (a still picture) or a screen recording (a video). |
| **Mirroring** | The TV or projector shows a copy of the whole device. |
| **Presenting** | iHymns puts only the words on the second screen, in its own window (#2393). |
| **Protected** | Copyrighted: words or music that nobody has confirmed as public domain. |
| **Confirmed** | A person has checked and stamped the song as public domain (rule #57). Words and music are stamped separately. |
| **Exception** | Permission for a person to take captures of protected songs (D-129, D-131). |
| **Site** | Alpha, beta or live. An app belongs to the site it talks to. |
| **Core** | The one PHP file that decides something, used by every page and every reply. |
| **Guard** | An automatic check that fails the build. "From the tree" means it finds what to check by searching the code, not from a typed list. "Proved by breaking" means we break the code on purpose and see the check fail. |

## 2. What each platform can really do

Sources: Apple and Android documentation, Apple engineers' forum replies, and the header files of the installed Xcode 27.3 kits, read on 28 December 2026. **Nothing was run on a device.**

| Platform | Screenshot | Recording | What we can do |
|---|---|---|---|
| **iPhone, iPad** | No official block. The app is told **after** the picture is saved (`userDidTakeScreenshotNotification`) | The app is told while it happens (`sceneCaptureState`, or `isSceneCaptured` in SwiftUI), and can cover the words. The first moment may still be recorded | See the three methods below |
| **Mac** | No block. Apple calls the old window setting (`sharingType = .none`) "a legacy constant that macOS no longer uses" | Same | Notice only, unless the picture layer below also works on Mac |
| **Apple Vision** | `contentCaptureProtected(_:)`, official from visionOS 26, on visionOS only. Apple's page does not say exactly what it hides | Same | Use it, after measuring |
| **Apple TV** | It is the church screen (D-127) | Same | Nothing. Not restricted |
| **Apple Watch** | No block and no notice exist | Not applicable | The watch code searched shows no song words. If that changes, the guard in section 9 catches it |
| **Android, Fire** | `FLAG_SECURE` blanks the whole window. Official | Same flag | Use it, switched on only while protected words are showing. **The same flag stops the window showing on a TV or projector that is not a secure display** |
| **Website** | Impossible | Impossible | A notice only |

`UIScreen.isCaptured`, named in the issue, is marked for retirement in the current kit. Use `sceneCaptureState`.

### The three iPhone and iPad methods

| | Method | Stops a screenshot? | Stops a recording? | Official? | Main risk |
|---|---|---|---|---|---|
| **1** | **Notices and covering.** Cover the words while recording; show a short reminder after a screenshot | No | Mostly | Yes, intended use | Apple gives the same signal for recording, AirPlay mirroring and remote control, so covering during a recording could also cover a mirrored church screen |
| **2** | **Protected picture layer.** Draw protected words and pages into an `AVSampleBufferDisplayLayer` with `preventsCapture` on | **Not known; measure** | **Not known; measure** | Documented: "indicates whether the layer protects against screen capture" | More work. Words become a picture, so VoiceOver, text size, tapping a line, zoom and smooth scrolling all need rebuilding and testing |
| **3** | **Password-box trick.** Put the page inside the hidden part of a secure text field (`isSecureTextEntry`) | Reported to, today | Reported to | **No.** It relies on Apple's private inner views | See below |

**Why not method 3.** In May 2026 an Apple engineer wrote that using the password box this way "is not its intended purpose", that the effect "is a side effect", and that there is "no guarantee that this behavior will continue to work" ([forum thread 824922](https://developer.apple.com/forums/thread/824922)). App Review rule 2.5.1 says features must be used "for their intended purposes", so a reviewer could refuse the whole app, not just this feature. Developers have already reported it breaking on one iOS version. If it breaks badly, a song page could go blank in the middle of a service.

### Telling mirroring from recording

Apple says the signal is the same for both. Two clues to measure:
1. While mirroring, a second screen may be listed whose `mirroredScreen` is the device's own. The list of screens (`UIScreen.screens`) is marked as retired since iOS 16, so it must be tested on 26 and 27.
2. While presenting, iHymns has its own window on the second screen, which we know about for certain.

**Rule: when a mirrored or presenting screen is found, do not cover the words** (D-127). Someone could mirror and record at once and get past it. Accepted, because a blank church screen is worse.

## 3. What counts as protected

One rule, worked out on the server, for each song:

- **Words** are protected unless the words are confirmed.
- **Music** (sheet music, chords, tune) is protected unless the music is confirmed.
- So a page with confirmed words is free to capture, until chords are switched on for a song whose music is not confirmed.
- **Translations and notes** on a line have no confirmation of their own, so showing them makes the page protected.
- A song ticked "public domain" but not confirmed counts as protected. This matches rule #57.

**Never protected:** menus, lists, search, set lists, Home, settings, titles, and the single opening line on Home's Song of the Day card.

**Reply fields.** `songDetailBuildForReader()` in `includes/song_detail_build.php` builds both the single-song reply and the offline batch. It adds:

```json
"captureProtection": { "words": true, "music": true }
```

- The facts come from `pdScopeSongFacts()`, through a small new core, `includes/capture_protection.php`. No second copy of the public-domain rule.
- It is a fact about the song, never about the person, so it is safe in shared copies of a reply. It is sent whether or not the public-domain rule is switched on.
- On an error, or a missing field, the song counts as protected.
- The apps must not use the existing `lyricsPublicDomain` field for this, because that is the unconfirmed tick.

The batch reply must look the facts up for all its songs in one query, not one query per song.

## 4. Who has an exception

### 4.1 How the app learns

`app_status` (the reply the app already reads at start and after sign-in) gains one field, for signed-in people only:

```json
"captureAllowedUntil": "2026-12-31T09:00:00Z"
```

- **Present and in the future:** captures are allowed until then. **Missing, unreadable or past:** not allowed.
- The server sets it to **three days ahead, or the exception's own end date if sooner**. Every contact renews it, so the app needs no other rule for being offline.
- The app never receives group names or reasons.
- The reply already differs from person to person (`contentScope`), so it must stay out of shared copies. A check confirms that.

### 4.2 The core

`captureExceptionFor($db, $userId, $site)` in `includes/capture_protection.php` returns allowed or not, until when, and why (for admins only). It says yes when the account is active **and** either:

1. the person is a global admin (D-131: all three sites, no end date); or
2. the person is in a group that has the ability `CanCaptureProtected` for this site, and neither the group's end date nor the person's own has passed.

Several groups: any yes is enough, and the latest end date counts. Any error means no. Alongside `app_status`, the "Check a person" page uses the same core, replacing its present "not set up yet" sentence.

### 4.3 Groups, once #2419 phase 2 exists

| Piece | Where |
|---|---|
| Several groups per person | The new membership table from phase 2a, with who added them, when, and an optional end date for that person |
| The ability `CanCaptureProtected`, the sites it covers, an optional end date for the group | `GROUP_CAPS` list and its JSON column |
| The three groups | "MWBM Team" and "Developers" on all three sites; "MWBM Insiders" on alpha and beta. Each has a fixed key, so it can be renamed |
| Staff permission `manage_capture_exceptions` | `includes/entitlements.php`, global admins only |

**D-131 does not name the sites for "MWBM Team".** All three is this plan's reading, because D-131 lists it beside Developers and separately from testers. It is one tick to change.

`manage_capture_exceptions` is needed to change the ability **and to add anyone to, or remove anyone from, a group that has it**, on the page and in the API. Today `admin_group_member_add` only asks for `manage_user_groups`, which ordinary admins hold, so without this an ordinary admin could grant the exception by adding a member. It also covers renaming or deleting such a group, and any other place that writes membership.

**Danger found:** a "Developers" group already exists on every install (it is in the starting data) and ordinary admins can fill it. Phase 2b must **not** give it the ability silently. The setup step lists its current members and a global admin confirms them first.

The page lists everyone with an exception, through which group, since when and until when. Removing someone ends it at the app's next contact, and after three days at most if the device stays offline. Every change is logged.

### 4.4 Until the groups exist

The core ships first with rule 1 only: **global admins are allowed, everyone else is not.** It does not read the present one-group field (`tblUsers.GroupId`), because ordinary admins can change that today.

The Apple protection must not reach alpha testers before phase 2b is live, or MWBM Insiders could not send screenshots. Step order in section 10 enforces this.

## 5. The emergency "off"

A system update could make the protection misbehave and hide words from readers. So `/manage/configuration` gets **"Pause screenshot protection on: alpha / beta / live"**, for global admins only, off by default, logged.

- Setting: `capture_protection_paused_channels`, default `none`, read through the existing `includes/channel_switch.php` style of core.
- `app_status` sends `"captureProtectionPaused": true` only while paused. Missing means not paused.
- This is for faults. It is not a way to give people exceptions.

## 6. What people see

| Moment | What happens |
|---|---|
| Reading normally | Nothing changes. No banner, no delay |
| Screenshot of a protected page, method 2 working | The words area is blank in the picture. The title and buttons still show |
| After any screenshot of a protected page (iPhone, iPad) | A short message, once per song per visit: "These words are under copyright. Please don't share this picture." It must not say the picture was blocked, because we cannot know |
| Recording starts on a protected page | The words are covered: "Words are hidden while the screen is being recorded. They come back when recording stops." Audio, page turning and buttons still work |
| Mirroring or presenting | Words show as normal, on both screens |
| Someone with an exception | Nothing is hidden and no message appears. Settings, Account shows "You can take screenshots of copyrighted songs until (date)" |
| App switcher (the row of app pictures) | Protected words are covered in the picture the system keeps, once the app is really in the background, not when Control Centre is merely pulled down |
| Public-domain songs and menus | Never affected |

**Accessibility.** The cover message is announced by VoiceOver, once. Words must stay readable by VoiceOver, follow the text size and keep their contrast. If the picture layer cannot meet that, it is not used.

**Reading always wins.** If the protection cannot be set up, show the words normally and fall back to method 1. Never show an empty page.

**Website.** A line under the words and beside sheet music on protected songs: "These words are under copyright. Please don't copy or share them without permission." It is part of the page, works without JavaScript, and is not a pop-up. No blocking of right-click, copying or keys: that does not work, and it harms people who use assistive tools. The song page is a shared copy, and this line depends only on the song, so that is safe.

## 7. Offline

- The song's `captureProtection` is saved with the song.
- **Songs saved before this ships have no field, so they count as protected** until the app next refreshes them. A public-domain song may briefly be blocked; no copyrighted song is ever let through. The change must make saved songs count as out of date once, so they refresh by themselves.
- An exception lasts until `captureAllowedUntil`, at most three days offline.
- The value is stored with the account number, and is cleared at sign-out, on a rejected sign-in, and when the content scope changes. It never passes to the next person.
- Turning the device clock back could stretch an exception. The app ignores a value more than three days ahead of its own clock. The rest is accepted as low risk.

## 8. Privacy

**Settled from the owner's principles: nothing about screenshots is sent to the server or recorded.** The app notices on the device, shows the message, and forgets.

New wording for the privacy page, in the same commit as the feature:

> **Screenshots in our apps.** Our apps can tell when a screenshot is taken or the screen is being recorded. We use this only on your device, to hide copyrighted words or show a reminder. We are not told, and we keep no record of it. No app can stop every screenshot.
>
> **Testers and team members.** If we allow your account to take screenshots of copyrighted songs, we keep which group gives you this, who added you, when, and any end date. It ends when you leave the group.

If the owner's answers lead to method 1 only, remove "hide copyrighted words" where it would not be true.

- Group membership appears in "Download my data" and goes when the account is erased. Both read links from the live database, so a properly linked table is included automatically. The "who added you" link points at another person, so check that it neither leaks that person's details nor blocks erasing them.
- App Store privacy answers do not change, because nothing new is collected from the device.
- **Tell App Review.** Store builds show signed-out people only confirmed public-domain songs, and the review account has no licence, so a reviewer would never see the protection. The review notes must describe it, so it is not mistaken for a hidden feature.

## 9. Checks

Every guard finds its targets from the tree and is proved by breaking.

| Check | What it proves | Break it by |
|---|---|---|
| `tests/php/test-capture-protection-core.php` (real database) | Every combination of words and music; global admin; several groups; wrong site; ended person date; ended group date; inactive account; missing table; database error means no; never more than three days ahead | Making an error return yes |
| `tests/php/test-capture-song-flag.php` | Every reply that carries song words also carries the flag. Finds the replies by searching `api.php` for what builds or returns words | Removing the flag from one reply |
| `tests/php/test-capture-exception-gates.php` | Every place that writes group membership or group abilities asks for `manage_capture_exceptions` when the group has the ability. Finds the writes by searching for the tables | Removing the check from the API only |
| `tests/php/test-capture-no-reporting.php` and its Swift half | No app or web code sends a "screenshot taken" event | Adding one |
| `tests/test-apple-capture-protection.js` | Every Swift view that draws song words or sheet music passes a protection value, or carries `@capture-exempt: <reason>`. Bans the password-box trick outside a password field, and Apple's private view names | Adding a new view with bare words |
| Same file | The second-screen and TV views are never protected | Adding protection to one |
| `test-privacy-page-promises.php` (extended) | The three days on the page match the real number | Changing one of them |
| Swift tests through `swift-test-isolated.sh` | The pure decision (song, person, recording, mirroring, paused) as a full table; clearing at sign-out; old saved songs count as protected | Each row |

**The best guard is the compiler.** `SongComponentView`, `SheetMusicView` and `LyricLineEnrichmentSheet` take a **required** protection value with no default, so a new screen that forgets it does not build. Today `SongComponentView` is used by the song page, the two-page spread, compare, the companion view and Live Follow. `PhonePresentAccessory` shows a small copy of the projected words on the phone itself and counts as a phone screen, not the church screen.

**Real devices are essential.** The simulator cannot prove capture behaviour. Section 11 lists what the owner's equipment must check.

## 10. Steps

Opus plans and reviews at high effort; Sonnet and Haiku build at medium effort. Codex reviews once, at the end of the queue (D-100).

| # | Step | Built by | Size | Waits for |
|---|---|---|---|---|
| **1** | **Measure.** A tiny throwaway app, not iHymns: methods 1 and 2 (and 3 only to understand it), Apple Vision's modifier, and the mirroring clues. Results go on #2418 | Sonnet; owner's devices | S | Nothing |
| **2** | Opus reads the results and fixes the Apple method. One page added to this plan | Opus | S | 1, Q1, Q2 |
| **3** | Server core: song flag in every reply, `captureAllowedUntil` (global admins only for now), pause setting, API description, checks | Sonnet | M | Nothing |
| **4** | #2419 phases 2a and 2b: groups, the ability, the global-admin rule, the "Developers" confirmation, the list of people, "Check a person" | Sonnet | L | #2419, Q4 |
| **5** | Opus security review of 3 and 4 | Opus | S | 4 |
| **6** | Website notice; Help topic | Haiku | S | 3 |
| **7** | Apple, shared part: read and store the fields, the pure decision, the required value on every words view, clearing at sign-out, guard | Sonnet | M | 3 |
| **8** | Apple, method 1: cover while recording, reminder, app-switcher cover, mirroring rule | Sonnet | M | 2, 7 |
| **9** | Apple Vision's own modifier | Haiku | S | 1, 7 |
| **10** | Apple, method 2, **only if step 1 proves it**: sheet music first, because it is already a picture; then words | Sonnet | L | 2, 8 |
| **11** | File sharing and printing, as answered in Q3 | Sonnet | S to M | Q3 |
| **12** | Opus review of 7 to 11, with VoiceOver and largest text size | Opus | M | 11 |
| **13** | Privacy page, Help, What's New, review notes, wiki, decisions, issues | Haiku | S | With the step that makes each true |
| **14** | Release to alpha, after 4 is live and testers are in the group; then beta | Owner | – | 4, 12 |
| **15** | Android and Fire: `FLAG_SECURE` on only while a protected page shows and no exception applies; the mirroring answer from Q2 | Sonnet, Opus review | M | D-028 |

**Nothing switches on by itself on the server.** Steps 3 and 4 only add fields that older apps ignore.

## 11. Risks and what was not checked

| Risk | What we do |
|---|---|
| Words go blank on a mirrored church screen | Mirroring always wins; tested on real AirPlay and cable before release; the pause setting |
| A system update breaks the protection and hides words | Fall back to showing words; the pause setting; test on each iOS beta |
| App Review objects | Official features only; explained in the review notes |
| Method 2 harms accessibility or scrolling | It is dropped, and method 1 stays |
| People think it is unbreakable | Plain wording everywhere. A second camera always works |
| Files get round it: sheet music can be downloaded and shared from the app, and the website prints and exports | Q3 |
| A public-domain song that nobody confirmed is blocked | Correct by rule #57. The cure is confirming the song |
| Testers blocked by mistake | Groups go live before the app does; "Check a person" says why |

**NOT RUN:** every capture test on every platform; whether `preventsCapture` hides still pictures or works during mirroring; whether the password-box trick blanks a mirrored screen; whether `UIScreen.screens` still shows a mirrored screen on 26 and 27; whether iPhone Mirroring on a Mac raises the capture signal; what Apple Vision's modifier hides; Android on any device; who is in the live "Developers" group now.

**Needs the owner's equipment (step 1):** an iPhone and an iPad on 27, one device on 26, an Apple TV for AirPlay, a cable to a TV, a Mac for iPhone Mirroring, and an Apple Vision Pro if available.

## 12. Questions for the owner

**Q1. How far should the iPhone and iPad apps go to stop screenshots?**
*Why:* Apple has no official block for these devices. D-127 says "where the system allows it", and this decides what that means.
- **A. Official methods only, and test the documented picture layer first (recommended).** If the test works, screenshots of copyrighted words come out blank. If not, recordings are covered and a reminder appears after a screenshot, but the screenshot itself is not stopped.
- **B. Use the password-box trick as well.** Screenshots probably come out blank now. Apple says this is not the feature's purpose: an update could stop it working or blank song pages, and App Review could refuse the app.
- **C. Reminder only.** Least work. Neither screenshots nor recordings are stopped.

*Recommendation:* A. It gives the most protection without putting the whole app's place in the App Store at risk.
*Blocks:* the Apple steps 8 and 10. Measuring and the server work can start now.

**Q2. If a device cannot tell a church screen from a recording, which should win?**
*Why:* on Android the block also blanks a mirrored TV, and iPhone may do the same. D-127 wants both the block and working church screens, and on some devices both may not be possible.
- **A. The church screen wins on iPhone and iPad; on Android the block stays on and leaders use "Show on TV" (recommended).** On iPhone and iPad, someone who mirrors while recording could capture words. On Android, plain mirroring of a copyrighted song shows a blank screen, and the app says to use iHymns' own "Show on TV" button (planned, #2393 and D-110), which sends only the words and is not blocked.
- **B. The church screen always wins.** Mirroring always works. Where Android cannot tell the difference, screenshots are not blocked there at all.
- **C. The block always wins.** Strongest protection, but churches that mirror a phone see blank words. This would change D-127.

*Recommendation:* A. Churches mostly affected on iPhone keep working, and Android gets its official block with another way to show words. It does narrow D-127 for plain mirroring on Android, which is why it needs your yes.
*Blocks:* step 8 for iPhone and iPad; step 15 for Android.

**Q3. Should people still be able to share or print copyrighted songs as files?**
*Why:* the Apple apps let a reader download sheet music and send the file to anyone, and the website can print and export. That gives a better copy than any screenshot.
- **A. In the apps, stop sharing copyrighted sheet music files, except for people with the screenshot exception; leave website printing and export as they are (recommended).** Sheet music still opens and still saves for offline reading inside the app. A musician could no longer send the PDF to a printer or another app.
- **B. Leave everything as it is.** Nobody loses anything, but the screenshot block is easy to get round.
- **C. Stop it everywhere, printing included.** Most consistent, but churches with a licence that lets them print would lose a feature they rely on.

*Recommendation:* A. It closes the plain gap in the apps without taking printing away from licensed churches.
*Blocks:* step 11 only.

**Q4. Should an exception ever be given to one person without a group?**
*Why:* D-129 and D-131 give it through groups, and it ends when the person leaves the group. Giving it straight to a person was mentioned for this plan, but no recorded decision covers it for screenshots (D-133 covers staff permissions only).
- **A. Through groups only, with an optional end date for each person (recommended).** For a one-off, add the person to a group with an end date. One list shows everyone.
- **B. Also directly to a person, with a required end date.** Quicker for one person, but there are two places to look, and leaving a group would not end it.

*Recommendation:* A. It already gives each person their own end date, and keeps D-131's rule that leaving the group ends the exception.
*Blocks:* part of step 4.

### Settled from existing decisions, not asked

1. Nothing about screenshots is reported or recorded (collect only what is needed, rule #44).
2. An offline exception lasts three days at most (#2419 left the number to this plan).
3. Unconfirmed songs count as protected (rule #57).
4. The opening line on Home's Song of the Day card is a menu, so it is not blocked (D-127).
5. Anything unknown about the song or the person means blocked; anything that stops the words being readable means show them.
6. The website gets a notice, with no blocking of copying or right-click (D-127).
7. "MWBM Team" works on all three sites, like "Developers" (this plan's reading of D-131).

## Sources

- Apple: [protecting content when screen sharing](https://developer.apple.com/documentation/swiftui/protecting-sensitive-content-when-screen-sharing), [screenshot notification](https://developer.apple.com/documentation/uikit/uiapplication/userdidtakescreenshotnotification), [`sceneCaptureState`](https://developer.apple.com/documentation/uikit/uitraitcollection/scenecapturestate), [`preventsCapture`](https://developer.apple.com/documentation/avfoundation/avsamplebufferdisplaylayer/preventscapture), [`contentCaptureProtected`](https://developer.apple.com/documentation/swiftui/view/contentcaptureprotected(_:)), [Mac window setting](https://developer.apple.com/documentation/appkit/nswindow/sharingtype-swift.enum/none), [Apple engineer on the password-box trick](https://developer.apple.com/forums/thread/824922), [App Review Guidelines](https://developer.apple.com/app-store/review/guidelines/)
- Android: [`FLAG_SECURE`](https://developer.android.com/security/fraud-prevention/activities), [screenshot detection](https://developer.android.com/about/versions/14/features/screenshot-detection)
