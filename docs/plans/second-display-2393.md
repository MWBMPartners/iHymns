# Show the words on a second screen, on every native app (#2393)

**Status:** plan only, 28 December 2026. Written from the code, the installed Apple developer kit (Xcode 27.3) and Apple's public documentation. **Nothing was built or run.** Anything marked NOT VERIFIED must be measured before it is relied on.
**Decisions followed, not reopened:** D-017 to D-020 (who may see which songs), D-021 and D-022 answer OD-4 (build this for iPhone and iPad), D-027 (screen awake), D-028 (Android last), D-037 and D-038 (services), D-040 (safe tests), D-043 (big-screen look), D-075 and D-080 (Show on TV button), D-091 (Vision), D-102 (awake switch), D-104.
**Joins up:** #1417 (the older issue for the same Apple work: fold it into #2393), #1104 and #332 (casting, Android), #2283 step 13 (what was built), #2321 (Reduce Motion). Sheet music on a second screen (#1275) is not part of this.

## Words used here

- **Audience screen:** the projector, monitor or TV the congregation looks at. **Controller:** the phone, iPad or Mac in the leader's hands.
- **Mirroring:** the audience screen shows a copy of everything on the controller, messages included. **Presenting:** it shows only the words, and the controller shows the buttons.
- **AirPlay:** Apple's wireless way to send a picture to a TV. **Google Cast (Chromecast):** Google's separate way. An Apple TV or AirPlay TV does not need it.
- **Section:** a verse, chorus or bridge. **Page:** part of a section too long for one screen. **Backdrop:** what is behind the words.
- **Projection engine:** the existing shared code that knows the song and section (`ProjectionViewModel`) and draws it (`ProjectionCanvasView`). The Apple TV app and the phone's second screen both use it. **There must never be a second one.**

## 1. What exists and what is missing

| Device | Today | Missing |
|---|---|---|
| iPhone, iPad on system 27 or later | Built: `PhonePresenter`, `PhonePresentAccessory`, `PhonePresentControlsView`, opened by "Show on Screen" in a song's "..." menu. Section, line, blank, logo, freeze, stop. Never tried on a real screen | Any sign that a screen was found or lost unless that sheet is open; next song; text size; backdrop; pages; staying awake |
| iPhone, iPad on system 26 | Nothing: the button is hidden. The app supports 26, so these people are left out | An older Apple route exists (section 2) |
| Mac | Nothing | All of it. Apple's iPhone feature is not available on the Mac |
| Apple Vision | Nothing. Apple gives Vision apps no usable second-screen feature (the iPhone one is marked unavailable) | A separate words window (section 2) |
| Apple Watch | Not a presenter. It already drives the Apple TV through the phone | Later: the same Watch buttons could drive the phone's audience screen |
| Apple TV | **Is** the screen: its own app, driven by "Show on TV" | Nothing here. It stays the best route when there is an Apple TV, because the phone may then lock |
| Android, Fire | Nothing; the app is a simple reader | Section 9, last (D-028) |
| Website, for comparison | "Present" goes full screen on **one** screen, with blank, countdown and a "Next: ..." slide. Service Projection is a page opened on the projector's own computer | The apps should match: blank, next song with a title card, a prayer or sermon card (D-038 answer 5) |

**Faults found in what is built, to fix first:**

1. **The controller can fall asleep mid-song.** Only the open song page holds the screen awake. Move to Search while presenting and it may lock. Set list paging also uses its own separate awake switch (`SongPagerView`), so closing it can turn off somebody else's hold.
2. **The audience can read "No song selected".** The screen shows that when it is switched on with no song, for example after a refused song or a sign-in change.
3. **Saved songs do not present offline.** The song page falls back to the saved copy when there is no internet; the presenter does not. A hall with a cable and no Wi-Fi gets an error.
4. **The small preview is not a true copy.** It lays the words out again at phone size, so line breaks differ from the audience screen.
5. **"Stop Showing" probably reveals the controller's own screen**, because Apple's normal behaviour is mirroring. Nothing warns the leader.
6. **With two windows open, both report whether a screen is available** to the same place, so one may overwrite the other (NOT VERIFIED).
7. The hint "choose an AirPlay screen" does not say where to do it.

## 2. How each device notices a screen, live

One small shared "screen watcher" gives the app a live list of screens. Each platform fills it in its own way, and tests use a pretend one.

| Device | How it is noticed | Limits |
|---|---|---|
| iPhone, iPad 27+ | Apple's `ExternalNonInteractiveAccessory` (already used) says "available" or "not available" by cable or AirPlay, and removes our picture when the screen goes | It is only yes or no. **We are not told the screen's name or how many there are, and cannot pick one.** The screen's size can be read once our picture is on it |
| iPhone, iPad 26 | The older "external display" scene, which the system creates by itself. We attach the words only while presenting. From 27 the system creates it only for apps using the new way, so the two do not overlap | Needs a small app-delegate class in `IHymnsApp.swift` (there is none today). Whether mirroring returns when we let go is NOT VERIFIED |
| iPad with a monitor as extra desktop space | The person can already move an iHymns window there | Whether the clean words screen is also offered is NOT VERIFIED. The words window below is the fallback |
| Mac | The system's list of screens (`NSScreen`), with a notice on every change. Gives real names. AirPlay counts when used as a separate display | If the Mac is mirroring, there is only one screen: say so and explain how to change it |
| Vision | No detection. "Open words window" gives a clean window to enlarge and place. People nearby see it only if the wearer mirrors their view, which shows everything they see | Built with the D-091 scene, last of the Apple work |

**AirPlay cannot be started from inside iHymns.** Apple's AirPlay button is for audio and video, and no public way was found to open screen mirroring. The help must say: "Open Control Centre, tap Screen Mirroring, choose your TV, then come back." The builder checks the exact Mac wording.

## 3. What the person sees

One status, the same words everywhere, with an icon and text (never colour alone), and spoken once by VoiceOver:

| Moment | Controller shows | Audience screen |
|---|---|---|
| No screen | "No screen connected", with "How to connect" (cable and AirPlay steps) | nothing |
| Screen appears | Question 1 decides. Recommended: a small banner, "Screen connected. Show the words?" with **Show** and **Not now**, once per connection | unchanged until Show |
| Presenting | A slim bar on every page: "On screen: Amazing Grace, Verse 2", with Next and Blank. Tap to open the full controls | the words |
| Screen lost | "Screen disconnected. Your place is kept." No pop-up to dismiss | nothing |
| Screen returns | Carries on in the same place, because cables wobble. After 10 minutes without a screen, presenting ends | the words again |
| Stop | "Stop showing? The screen may show a copy of this device." Offers **Blank instead** and **Stop** | mirroring, or the desktop on a Mac |

- **Choosing a screen (Mac):** a list by name, such as "Epson projector" and "LG TV". One is chosen by default; more may be ticked and all show the same picture. The screen holding the controls is marked "This screen" and is never chosen automatically. With one screen, offer "Show in a window", useful for a video call.
- **Several screens (iPhone, iPad):** the system decides. The controls say so and do not pretend to offer a choice.
- **One bar at a time:** the Apple TV remote has its own bar. If both are in use, show one bar with two lines.

## 4. How the audience screen looks

- The same drawing code and the four existing backdrops (Black, Warm, Cool, Light), centred, 80-point side margins, 7 to 1 contrast. Animated backdrops (D-047) arrive through the same list later.
- **Its own size and backdrop, separate from the reader's "Aa" choices.** Fix the drawing at a standard text size so the phone's accessibility text size cannot change it. Text size 50% to 300%, the range the Apple TV already uses.
- Switch on pages (the TV already has them), so long verses split instead of becoming tiny. When several Mac screens differ in shape, the first chosen decides the pages and the others shrink to fit.
- The preview draws at the audience screen's real size and is then scaled down, so it is a true copy.
- With no song: plain backdrop, never a message, spinner or error. Problems appear only on the controller.
- Blank is black on every backdrop. Logo shows the church's logo when following a licensed church, otherwise "iHymns" (D-043).

**Which songs may appear (D-017 to D-020).** Unchanged: the presenter asks the server for each song exactly as the song page does, so it can only show what this reader may see. A refused song leaves the audience screen on its plain backdrop, and the controller says "Song not available", with no title (D-019). Signing in or out, or a change in what the reader may see, empties it at once, frozen or not. The new offline copy (fault 3) comes from the same store the song page uses, which is already emptied when those rights change. Store pictures use confirmed public-domain songs only.

## 5. The controls

- **Move:** next and previous section, page and line; tap any section in a list to jump to it.
- **Songs:** next and previous song in the set list, using the existing service order (`ServicePaging`, which copes with the same song twice). Between songs, a short "Next: ..." card, or the step name for a prayer or sermon, as on the website. The next song is fetched early. If it may not be shown, the controller says "Next: song 4 of 7".
- **Screen:** Words, Blank, Logo, Freeze (the audience sees a still picture while the leader looks ahead), size, backdrop.
- **Browsing never changes the audience screen.** Opening another song on the controller shows a "Show this song" button. A switch, "Screen follows the song I open", is off by default. Next in a service moves both.
- **Keys (Mac, and iPad with a keyboard or clicker), while the controls are in front:** right arrow, Space or Page Down for next; left arrow or Page Up for previous; B for blank. These match the website.
- Build the buttons once and share them with the Apple TV remote (`RemoteControlSurfaceView`), not as a second copy.

## 6. Sleep, lock and leaving the app

- While presenting to a connected screen, hold the controller awake through the one shared switch (`KeepAwakeLedger`) under its own name, on every page. This applies even if the D-102 reading switch is off, because a room is watching; the bar says "Keeping this device awake". Move set list paging onto the same switch.
- **Pressing the lock button, or moving to another app on iPhone or iPad, may end or freeze the picture.** Apple does not document it: NOT VERIFIED. The controls say "Keep iHymns open while presenting". On return, carry on from the same place.
- **Mac:** the words stay up when another app is in front, and the displays are kept awake. Closing a laptop lid is outside our control.
- For a long service where the phone must be free to lock, the help recommends the Apple TV app.

## 7. Privacy and accessibility

- **Nothing about screens is stored or sent:** no names, numbers or history, on the device, in logs or to the server. Only the chosen size, backdrop and follow switch are remembered, on this device. No new permission and no new outside service.
- Controls: 44-point targets, VoiceOver names and values, large text without cut-off labels, full keyboard use. Found, lost and refused are spoken once. The audience screen obeys Reduce Motion and Increase Contrast, and right-to-left languages work as on the TV.

## 8. Testing

**Without hardware**
- Swift tests with a pretend screen list: appears, goes, returns, returns after 10 minutes, two at once, unplugged during loading, rights change while frozen, refused song, offline with and without a saved copy, two windows, awake held and released. Run only through `appApple/Scripts/swift-test-isolated.sh` (D-040).
- Pictures of the drawing at 1024x768, 1280x720, 1920x1080, 3840x2160 and upright 1080x1920, with 1-line and 12-line verses, on every backdrop.
- Extend `tests/test-apple-tv-projection.js` (it finds its files itself) and add a check that every audience drawing gets its song from the presenter, and that presenting holds the shared awake switch. Break each rule once to prove the check fails.
- Mac: build, then try with any second monitor or an AirPlay TV.
- **Simulated iPhone screens: NOT VERIFIED.** Xcode 27.3 uses Device Hub; no external-screen option was found in its text, though Apple's command-line simulator tool does recognise a screen called "external". Step 1 settles it.

**Needs real equipment (all NOT RUN):** iPhone and iPad by USB-C cable to HDMI; AirPlay to an Apple TV and to an AirPlay TV; one device on system 26; an iPad with a monitor as extra desktop; iPhone Duo open and closed; Mac with one and two extra screens, mirrored and separate; lock, app switch, incoming call and cable pulled mid-song on each; a real projector read from the back of a hall.

## 9. Android and Fire, last (D-028)

Android has matching parts: a live screen list (`DisplayManager`) and a second-screen window (`Presentation`) that closes by itself when the screen goes. Its developer settings can simulate extra screens. Google Cast needs Google's own kit, an app registration and a small web page on the TV that would have to obey the same song rules. Android must have the public-domain rule (D-017) before any of this. Track in #332 and plan it when Android starts. Whether Fire tablets need a different wireless route is not checked.

## 10. Build order

Opus plans and reviews; Sonnet builds; Haiku does the small text jobs. S, M and L are small, medium and large. Commit after each step and update #2393 and the handoff.

| # | Step | Model | Size | Needs |
|---|---|---|---|---|
| 1 | Measure: can the simulator show an external screen; what mirroring, lock, app switch and two windows do. Write the results on #2393. Hardware parts wait for the owner's equipment and do not block steps 2 to 4 | Sonnet | S | - |
| 2 | Fix faults 1, 2, 3, 6 and 7 from section 1, tests first | Sonnet | M | - |
| 3 | Shared screen watcher and status wording; rename `PhonePresenter` to `AudiencePresenter`; connected, lost, returned and stop behaviour; the slim bar | Sonnet | M | 2, Q1 |
| 4 | Look: own size and backdrop, pages, true preview, fixed text size, copyright line if chosen | Sonnet | M | 3, Q3 |
| 5 | Controls: section list, next song, cards, follow switch, keys; share the buttons with the TV remote; one entry button | Sonnet | L | 3, Q2 |
| 6 | iPhone and iPad on system 26 | Sonnet | M | 3 |
| 7 | Mac: screen list, full-screen words on the chosen screens, "Show in a window", menu items | Sonnet | L | 4, 5 |
| 8 | Review of steps 2 to 7 against this plan, D-017 to D-020 and accessibility; fix serious faults only | Opus | M | 7 |
| 9 | Hardware checks from section 8 with the owner; fix what they find | Sonnet | M | 8 |
| 10 | Help pages, What's New, privacy wording check. Store text only after step 9 passes | Haiku | S | 9 |
| 11 | Vision words window, inside the D-091 work; Watch buttons for the audience screen | Sonnet | M | 5, D-091 |
| 12 | Android and Fire: plan (Opus), then build (Sonnet) | Opus, Sonnet | L | D-028, D-017 on Android |

The second-tool (Codex) review happens once at the end of the queue (D-100).

**Settled from the owner's principles, not asked:** nothing appears on a screen without a tap unless question 1 says otherwise; browsing does not change the audience screen, with a switch for people who want it; a lost screen keeps the place; look choices stay on the device; one Mac screen by default, more if ticked; system 26 is included because the owner asked for every app.

## 11. Questions for the owner (one set of four)

**Q1. When a projector or TV is connected, what should iHymns do by itself?** *Blocks step 3.* Connecting a screen normally shows the audience a copy of your whole device. iHymns can replace that with just the words.
- **A. Ask with a small banner (recommended):** "Screen connected. Show the words?" One tap starts. It asks once per connection and only while iHymns is open.
- **B. Start by itself:** if a song is open, its words go up at once. Quickest, but a private look at a song could appear in front of a room.
- **C. Stay quiet:** only a small icon changes, and you open the controls yourself. Never interrupts, but easy to miss, as today.
- *Why A:* it makes the feature easy to find and never shows anything by surprise.

**Q2. Should one button cover both an Apple TV and a connected screen?** *Blocks the entry button in step 5.* Today "Show on TV" (always visible, D-075 and D-080) works only with the iHymns app on an Apple TV. A projector or AirPlay screen uses a different item, "Show on Screen", hidden under "...".
- **A. One button (recommended):** "Show on TV" stays where it is. With only one place to show, it goes straight there. With more, it asks which: "Living room Apple TV" or "Connected screen". The hidden item goes away.
- **B. Two visible buttons:** each does one thing, but an iPhone would have five buttons, which changes D-080.
- **C. Leave as it is:** no change, but people with a projector must find the "..." menu.
- *Why A:* people think "put it on the big screen", not about which kind of connection it is.

**Q3. For songs still in copyright, should the audience screen show a small copyright line?** *Blocks one part of step 4.* Signed-in people with a suitable licence can present these songs. The screen shows the number and title for a few seconds, but no writer or copyright owner. Church song licences commonly ask for this; the exact licence wording has not been checked. Public-domain songs would not show the line. The Apple TV uses the same drawing, so it would change too.
- **A. On the first section of each song (recommended):** one small line at the bottom with the writers and copyright owner while the first section is up.
- **B. On every section:** always there, the most cautious, but takes a little room from the words all the time.
- **C. Not shown:** the cleanest look, but the church must credit the song some other way.
- *Why A:* it credits the song where people expect it and leaves the rest clean. It does not include the church's licence number, which the app does not hold for this purpose; that can follow once the licence wording is checked.

**Q4. Should the iPhone, iPad and Mac apps also support Google Cast (Chromecast)?** *Blocks nothing.* You asked for "AirPlay or cast". Apple devices send their screen by cable or AirPlay, which many newer TVs accept. A TV with only Google Cast needs Google's own software inside our app.
- **A. Not on Apple; add it with the Android app (recommended):** Apple devices use cable, AirPlay or the Apple TV app. No Google software in the Apple apps.
- **B. Add it to the Apple apps too:** works with Chromecast-only TVs, but adds Google's software to the app, a registration with Google, a page we must host for the TV, and changes to the privacy answers.
- **C. Never, on any platform:** the least work, but Android people would have only cable and their device's own screen sharing.
- *Why A:* it covers most halls now and puts Google Cast where people expect it.
