# Live services review: Go Live and church services

**Date:** 2026-12-28 · **Issue:** #2423 (part of #2419) · **Related:** #1339, #1323, #1335, #1770, #1792, #2305, #2386, #2112

**Status:** plan only; nothing is built. Everything here comes from reading the code at `cc03d49f`, except where it says "proved by running". No website, database, phone or projector was used (section 8).

**In short:** the foundations are sound, but three things hold it back. A church service can end too early and drop everybody. One failed request can close the leader's controls, or end a Go Live session for everyone. And the feature is spread over many pages, with several names for the same things. No complete two-device run is recorded, and no automatic test does one.

---

## 1. How it works today

### 1.1 Two features (and a third that shares a name)

| | **Live Follow** (button: "Go Live") | **Service Mode** (menu: "Projector Screen", "Lead a Service") |
|---|---|---|
| For | A small group, a band, a home meeting | A church's own service |
| Who can start | Anyone signed in | An iHymns admin, or an admin of that church |
| Set-up | None | A church, a building ("venue") and usually a service time |
| Code | One six-character code for the whole session | A code that changes every 30 seconds, shown on the big screen |
| Ends | When the leader ends it, or after a quiet period (15 minutes unless changed) | At the service's planned end, or when ended |
| Followers need an account | No | No |

**The third:** the set-list screen is also called "Service mode" (D-037). It runs a set list on one device. It is a different feature, so "service mode" now has two meanings.

### 1.2 Step by step

**Live Follow.** The leader opens a song, taps **Go Live**, picks how long (30 minutes, 1 hour, 2 hours, until ended) and reads out the code. A red bar offers Show code, Console, Extend and End. As the leader changes song, followers' screens change too.

**Service Mode, first time.**
1. Site staff apply several database updates (once for the whole site).
2. Site staff create the church and make someone its admin.
3. On **Venues**, a guided set-up asks five things: kind of session, where, when, a key for other software, and a review. Only iHymns admins can open this page.

**Service Mode, each week.**
1. Open **Projector Screen** on the computer joined to the big screen. Choose venue, service, date and logo. Press **Start & project**.
2. The screen shows the code, a scannable square (QR code), and a panel to choose songs.
3. Or, on another device, open **Lead a Service** and press **Connect & drive**.
4. The operator searches for each song and taps each section (verse, chorus).
5. A person in church scans the square, or taps **Join a live service** on the home page and types the code. Their phone then follows.

**Count:** about 13 screens or choices before a church's first service, then about 6 actions each week, plus one search per song. Counted from the code, not timed with people.

### 1.3 The working parts, in plain words

| Part | What it does |
|---|---|
| **Site wall** ("channel") | Alpha, beta and live share one database, but a session on one can never be joined from another. A clear message says so (#1792). |
| **Joining pass** ("presence token") | Joining a church service gives the phone a long random pass, kept until the service's end time. It is not an account and holds no name. |
| **Changing code** | Lasts 75 seconds, so the current code and the one before both work. |
| **Checking for changes** | Each phone asks the server every 2.5 seconds. Limits count per phone, so a church sharing one internet address is not blocked. |
| **Quiet close** | Live Follow only. Minutes come from the site setting, then the church's, then the person's (#1770). |
| **Licence unlock** | If content locking is on, people in a licensed church's service can open what its licence covers (D-019, D-097). Does nothing while locking is off. |
| **Other church software** | A program can change the song using a key. The connection exists; no ready-made ProPresenter connector does (#1797). |

### 1.4 Every place involved

| Place | What is there | Who can open it |
|---|---|---|
| Venues (`/manage/venues`) | Buildings, service times, guided set-up | iHymns admins only |
| Projector Screen (`/manage/service-projection`) | Start and end a service, code, song panel, software keys | iHymns admins, church admins |
| Lead a Service (`/manage/service-lead`) | Control a running service | The same |
| My Organisations | Quiet-close minutes for the church; "Members' live sessions" (Live Follow only) | Church admins |
| Organisations | The same quiet-close minutes; licences | iHymns admins |
| Settings (`/manage/configuration`) | Quiet-close minutes for the whole site | iHymns admins |
| A person's own Settings page | Their own quiet-close minutes | Everyone |
| Database setup | The updates Service Mode needs | Global admins |
| Song page; home page | Go Live, Join Live; Join a live service | Everyone |
| Two stored values with no screen | How often phones and projectors should check (`service_poll_interval_congregant_ms`, `_projector_ms`) | Nobody |

So one feature lives in ten places, and no page says "here is what is live now".

---

## 2. What makes it hard to use

Severity: **S** serious, **M** medium, **L** low.

| # | What the person meets | Where | Sev. |
|---|---|---|---|
| U1 | A church admin opens Projector Screen, is told to add a venue under Venues, and is refused there. The server already allows it (`org_admin_venue_save`); no page offers it. #2386 also plans to fix this. | `venues.php` | **S** |
| U2 | "Projector Screen" shows only the joining code, never the words. Nothing says so. | `service-projection.php` | **S** |
| U3 | The big screen says tap "**Join service**". The button says "**Join a live service**". The song page says "**Join Live**". | `service-projection.php`, `home.php`, `live-follow.js` | **S** |
| U4 | Many names: Live Follow, Go Live, Service Mode, Live Service, Lead a Service, Quick, and the set-list "Service mode". | Everywhere | **S** |
| U5 | After typing a code that has just changed, the person sees "Session not found or ended." The helpful message ("Check the screen for the new code") exists but is replaced. "Too many tries" is hidden the same way. | `service-follow.js` | **S** |
| U6 | Nobody can see how many people are following, so a leader cannot tell whether it works. | All leader screens | **M** |
| U7 | The console cannot load a set list. Every song is searched for during the service, and followers of a church service do not get the "Song 3 of 7" line that Live Follow followers get (#2305). | `service-broadcast.js` | **M** |
| U8 | A single tap on "End service" ends it for everybody. If that request fails, the screen still looks ended. | `service-projection.php` | **M** |
| U9 | Before the first song, phones say nothing useful. If a follower looks at another song, no button takes them back. | `service-follow.js` | **M** |
| U10 | If the new song is not available to that person, a message flashes but the last song's words stay. | `service-follow.js` | **M** |
| U11 | Technical wording: "Mint a durable key", "driver key", "shim", "not migrated yet on this environment", "ad-hoc", "Country (ISO-2)", "Radius (metres)", "Session #". | Venues, Projector Screen, Lead | **M** |
| U12 | "Database Setup needed" messages are shown to church admins, who cannot open that page. | The three live pages | **M** |
| U13 | The list on Lead a Service is made when the page opens. A service started a minute later does not appear until reload. | `service-lead.php` | **M** |
| U14 | The software-key card takes space on the main page, though there is no ready-made connector to use it with. | `service-projection.php` | **L** |
| U15 | The square may be missing: the QR service has no key yet, and the live site returns a web page in place of the picture (#2112, not re-checked). The typed code still works. | `/qr` | **M** |
| U16 | The website ignores the server's "how often to check" value, and no page sets it. | `service-follow.js` | **L** |
| U17 | The wiki is out of date on the early-ending fault, on what ends a session, and on a "4 hour limit" for Live Follow that in fact moves forward while the leader is active. | `wiki/Live-Follow-&-Service-Mode.md` | **L** |
| U18 | The page checks a permission; starting a service checks typed role names. They can disagree, so a button may show and then be refused. | `service_session_start` | **M** |

**Already good, and kept:** the site wall and its message, limits per phone, the typed code beside the square, spoken announcements, the projector staying awake, smooth moves to the right section, clock-change handling, and one shared piece of code for every way of changing the song.

---

## 3. Does it work reliably?

### 3.1 The path of one song change

The leader taps a song → the server checks the person and the song → saves it and raises a counter → each phone asks "anything newer than my counter?" → the phone opens the song and moves to the section. A normal change should appear in about 3 seconds (worked out from the timings, not measured).

### 3.2 Faults found

**Proved** means the real end-time function was run with a set clock. **Read** means seen in the code only.

| # | What goes wrong | Evidence | Sev. |
|---|---|---|---|
| R1 | **A service with no set time can end almost at once.** It pretends to have begun at 10:00 for 90 minutes. Started at 11:15 it lasts 15 minutes; at 11:29, **1 minute**; at 11:31, 90 minutes. #1576 fixed only starts after that end. | Proved | **S** |
| R2 | **A service that runs over drops every phone at its planned end.** The leader's screen still looks live. It vanishes from Lead a Service, and there is no Extend. Someone rejoining sees "You're following", then "The service has ended." | Proved (end time); read (the rest) | **S** |
| R3 | **Setting up early shortens the service.** The end is never more than 4 hours after starting. Start at 07:30 for 10:30 to 12:00 and it ends at **11:30**. Start at 14:00 for 18:30 to 20:00 and it ends at **18:00**, before it begins. | Proved | **S** |
| R4 | **A past date starts a service that is already over,** with no warning. | Proved | **M** |
| R5 | **Go Live: one server error in the console ends the session for everyone.** Any error reply (too many requests, a brief fault, an unknown song) is treated as "session ended", and the app then tells the server to end it, with no message. | Read: `live-host-console.js`, `endHost()` | **S** |
| R6 | **Church service: the same mistake closes the controls.** On the projector the screen closes silently, though the service is still running. | Read: `ServiceBroadcaster.broadcast` | **S** |
| R7 | **A change lost to a bad connection looks sent.** The new section is highlighted, nothing is retried, and tapping it again does nothing. | Read: same file | **S** |
| R8 | **If the projector computer sleeps or loses its connection for 3 minutes, every phone is told the service has ended** and must type a new code (unless another leader device is connected). This was fixed for Live Follow in #1792, not here. | Read: `service_poll` | **S** |
| R9 | **Reloading the projector page loses the service.** There is no "carry on"; pressing Start makes a new service and drops everyone from the old one. | Read: `service-projection.php`, `service_session_start` | **S** |
| R10 | **Two leaders do not see each other.** The last tap wins, and each screen shows only its own choice. With several leader devices, the code on the wall can stop working for up to about 30 seconds. | Read | **M** |
| R11 | **It may be heavy for a big church.** Every check saves a row, kept 30 days. 200 phones for 75 minutes is about 80 checks a second and 360,000 rows. The code already notes this should change. No load test was found. | Read, calculated | **S** if true; unmeasured |
| R12 | **Many people joining a Live Follow at once could be refused.** It allows 120 joins a minute from one internet address, counting successful ones. Church services count only failed ones, so are not affected. | Read: `live_follow_join` | **M** |
| R13 | **A follower's phone locks.** Following does not itself keep the screen awake. Checks pause while locked, then should catch up. | Read; needs a device | **M** |
| R14 | With content locking on, a Go Live leader who is away 3 minutes could lose the licence unlock for followers while following continues. | Read: `serviceMode_presenceCcliNumber` | **L** today |

### 3.3 What tests cover

13 PHP and 5 JavaScript checks for these features were run on this machine and **passed**. Five of the PHP checks skipped their database half, because there is no database here.

| Behaviour | Tested? |
|---|---|
| End times, including clock changes | Yes, but R1 and R3 are not cases |
| Site wall | Yes, by reading the code; the database half was skipped here |
| Quiet close, Extend, licence unlock | Partly; the database half was skipped here |
| Section names, song state, one shared way to change song | Yes |
| Follower screen wording and spoken announcements | Yes, on a pretend page |
| **Start → join → change song → phone sees it → end, over real requests** | **No test found** |
| **Leader's console when the server refuses or the connection drops** | **No** |
| **Changing codes at the moment of joining; two leaders; projector asleep; page reload** | **No** |
| **Many phones at once** | **No** |

**Only real devices can show:** scanning from the back of a room; a phone locking and waking; moving from wifi to mobile data; the installed app compared with a browser tab; a real projector; a real church's wifi; a screen reader in use.

---

## 4. The test to run once with real devices (#1339)

**When:** after phases 1 and 2. Running it now would mostly show faults already listed.

**Who and what:** two people, about 60 minutes.

| Device | Role | Signed in? |
|---|---|---|
| Computer, with projector or TV if possible | Projector screen | Church admin |
| Tablet or second computer | Leader | A different church admin |
| Phone A (iPhone, Safari) | Follower on church wifi | No |
| Phone B (Android, Chrome) | Follower on mobile data | No |
| Phone C, if possible | Apple app | Either |

**Before you start**
1. Use the **same website address on every device**. Start with alpha. Different addresses can never join each other.
2. Make a test church, "Test Church", with one building and a service time starting in 10 minutes and lasting 30.
3. Choose three public-domain songs, one with at least four sections.
4. Leave content locking as it is. Its test is separate (last row).
5. Write down the version and build number from the page footer.

| # | Do this | It passes if | Pass / Fail / Note |
|---|---|---|---|
| 1 | Start the service on the computer | Code shows at once; the square shows, or a clear line says to type the code | |
| 2 | Phone A scans from the back of the room | Asks to join, then says it is following | |
| 3 | Phone B types the code | Joins within 5 seconds | |
| 4 | Type a wrong code | Says the code is wrong, and what to do | |
| 5 | Type a code that left the screen 2 minutes ago | Says to use the new code | |
| 6 | Join before any song is chosen | Phone says it is waiting for the first song | |
| 7 | Choose song 1 | Both phones show it within 5 seconds | |
| 8 | Tap verse 2, chorus, verse 3 | Phones move to the right section each time | |
| 9 | Tap through six sections quickly | Phones settle on the last one | |
| 10 | Connect the tablet as leader and change song | Phones and computer all show the new song | |
| 11 | Leader taps on computer and tablet together | Both end up showing the same thing | |
| 12 | Lock phone A for 2 minutes, then unlock | Catches up within 5 seconds, no new code | |
| 13 | Phone B in flight mode for 1 minute, then back | Catches up, no new code | |
| 14 | Move phone A from wifi to mobile data | Keeps following | |
| 15 | On phone B open a different song | A clear way back to the service song | |
| 16 | Take the tablet offline and tap a new section | It says "Not sent"; sends on reconnecting | |
| 17 | Disconnect the tablet. Put the computer to sleep for 4 minutes | Phones stay in the service | |
| 18 | Reload the page on the computer | Offers to carry on the same service; phones unaffected | |
| 19 | Let the planned end pass, still changing songs | Behaves as chosen in question 3; never ends without warning | |
| 20 | End the service | Asks first; phones say it has ended | |
| 21 | Start one with no set time | Lasts the length chosen | |
| 22 | Go Live from a song on phone C; phone A joins | Follows within 5 seconds | |
| 23 | Join an alpha service from the live site | Says it belongs to a different iHymns site | |
| 24 | Follow with VoiceOver (iPhone) or TalkBack (Android) | Song and section changes are spoken | |
| 25 | Alpha only, once content locking can be set per site (D-132): a licensed church's service with a copyrighted song | Words open for joined phones and lock again after the service | |

**Result:** passes when 1 to 23 all pass. Record it on #1339 with the build number. Repeat rows 1, 2, 3, 7, 12 and 20 on the live site before launch.

**What a builder can automate,** using the database the automatic checks already run (MariaDB):
- **Pretend phones test (every change):** a small program starts a service over real requests, joins with two separate passes, changes songs, and checks what each receives. Covers rows 3 to 5, 7 to 11, 19 to 21 and 23, plus the 3-minute gap, by moving stored times instead of waiting.
- **Two-browser test:** one browser leads, one follows. Covers rows 6, 13, 15, 16, 18 and 20.
- **Many phones test (by hand, never against a live site):** 50, 200 and 500 pretend phones, measuring reply times. It shows relative cost, not what the real hosting can carry.

---

## 5. A simpler model

### 5.1 One page: "Live"

The three menu entries become one page, **Live**, laid out for a phone first. It follows D-132 and D-133: one place, short parts, old addresses still work.

| Part | What it shows |
|---|---|
| **Now** | "Nothing is live." with one large **Start a service** button. Or: "**Live now: 12 following** · Test Church · Amazing Grace, verse 2 · ends about 12:00", with **Control**, **Show code**, **Add time**, **End**. |
| **Buildings and times** | The Venues page, open to church admins for their own church only |
| **Check my setup** | The test in 5.3 |
| **Options** | Quiet-close minutes, default length, logo on screen, and "Connect other church software" (collapsed) |

### 5.2 Start a service

1. **Where?** Skipped if there is only one building.
2. **Which service?** Today's next service is already picked. Or "No set time", with a length (2 hours unless changed).
3. **What will this device do?** "Show the code on a big screen" or "Control the songs from here".

Most weeks that is one tap and Start. A past date is refused, with the reason. An early start keeps the planned end.

### 5.3 Check my setup

One button on the leader's device, with a tick or a plain fix for each: the site is ready; the building and time are complete; you may start a service; the square works; a pretend phone can join, receive a song change and leave; how long a change took. It uses a private practice session that never appears in lists, counts or licence reports, and is removed at the end. It ends: "Now try it with your own phone", showing a practice code.

### 5.4 Clear status

| Who | Sees |
|---|---|
| Leader | **Live**, **Sending…**, **Not sent, trying again**, or **Reconnecting**; the number following; which device last changed the song |
| Follower | "Following Test Church", "Waiting for the first song", "Reconnecting…", "Back to the service song", "The service has ended" |

The number is a count only: phones heard from in the last 30 seconds. No names, and nothing new is stored about anyone. Live Follow followers may not have a pass today, so their count appears only once they do; until then nothing is shown rather than a wrong number.

### 5.5 Settled from existing rules, not asked

Easy to change if any looks wrong.

1. One **Live** page; old addresses redirect (pattern of D-132 and D-133).
2. Church admins manage their own buildings and times, never another church's (already in the #2386 plan).
3. A service with no set time lasts 2 hours from Start, and the length can be changed.
4. Starting early never shortens a service. A past date is refused.
5. A sleeping or offline projector does not end the service (as #1792 did for Live Follow). Phones reconnect by themselves.
6. Reloading offers "Carry on with this service".
7. "End" asks first (as D-037).
8. Failed changes are retried and shown as "Not sent". Only the server saying "this session has ended" closes the controls.
9. Followers' screens stay awake, following the switch in D-102.
10. The software key moves to Options. Nothing is removed, and existing keys keep working.
11. A song a person may not see shows "Song not available" in place of the old words, with no title (D-019).
12. One help page, linked from every live screen, replacing the separate explanations.

### 5.6 Storage and safety rules kept

- New storage is added, never changed or removed. It is in `schema.sql` and the update list together (rule 19), and finds shared files the safe way (rule 41).
- Until an update is applied, everything behaves as today.
- Every query keeps the site wall (rule 26). Every change of song goes through `serviceMode_applyBroadcast()`.
- Licence unlock stays off unless content locking is on, and any doubt means locked.
- Each new action has an API version and a published description (rule 48), so the Apple apps can use it. Current replies keep their shape, so installed apps keep working.

---

## 6. Build plan

Opus plans and reviews. Sonnet builds; Haiku does wording. Every new check finds its targets from the code and is proved by breaking the thing on purpose. Codex reviews once, at the end of the queue (D-100).

| Phase | What ships | Built by | Live data | Proof | Waits for |
|---|---|---|---|---|---|
| **0. The missing test** | Pretend phones test, with R1 to R4, R8 and R9 written as failing cases first | Sonnet | None | Fails today for the reasons in 3.2 | Nothing |
| **1. Stop dropping people** | R1, R3, R4 (end times); R5, R6, R7 (errors, retry, "Not sent"); R8 (sleeping projector); R12 | Sonnet | None changed | Phase 0 cases pass; console tests for 400, 403, 404, 429, 503 and offline | Nothing |
| **2. Carry on and overrun** | Carry on after reload (R9); Add time; behaviour at the planned end (R2). One added column for the planned end. Adding time moves the end of the session **and** every active pass together | Sonnet | One empty column | End, extend and expire cases; an ended service never unlocks words | Q3 |
| **Review** | Opus, on 0 to 2 | Opus | – | – | 2 |
| **3. Honest words** | One set of names; matching join wording; the hidden error messages; no jargon; correct help and wiki | Haiku, Sonnet | None | Big screen, buttons and help take the join wording from one place | Q1 |
| **4. Lighter checking** | A counter per pass instead of a row per check; website obeys the server's timing | Sonnet | None changed | Limits still per phone, never per church; many-phones test before and after | Nothing |
| **5. The Live page** | Now, Buildings and times, Start a service, status, count, leader screens that agree (R10), phone layout | Sonnet | None changed | Old addresses work; menu, page and server ask the same permission; an admin of church A cannot see church B | Q2 |
| **6. Check my setup** | 5.3 | Sonnet | Practice session removed after use | Never in lists, counts or licence reports | 5 |
| **7. Set list in a service** | Pick a set list; followers get "Song 3 of 7" | Sonnet | None changed | Hidden titles stay hidden (D-038) | Q4 |
| **8. Words on the big screen** | If chosen | Sonnet | None | Copyright line as D-109 | Q5 |
| **Review** | Opus, security focus, on 3 to 8 | Opus | – | – | 8 |
| **9. Real-device test** | Section 4 | Owner or tester | Test church only | The table, on #1339 | 1, 2, 3 |

**Order:** 0, 1 and 4 can start now. The real-device test needs only 1, 2 and 3, so it need not wait for the new page; rows 6, 11, 15 and 18 may need a repeat after phase 5.

**With #2386:** both need Venues open to church admins. Whoever builds first does it once, for both.

**Apple apps:** they use the same server, so phases 1, 2 and 4 help them without an app update. Wording and the count need a later app change.

---

## 7. Owner decisions

Six questions. None repeats a recorded decision.

### Round 1

**Q1. What should the two ways of being live be called?**
*Why:* today they have six or more names. One is a quick session anyone can start from a song. The other is a church's own service, with a code on the big screen. "Service mode" is also the name of your set-list screen (D-037).
- **A. "Go Live" and "Church service", on a page called "Live" (recommended).** Followers see one button everywhere: "Join live". "Service mode" is left for the set-list screen only.
- **B. "Live Follow" and "Service Mode", used the same way everywhere.** Least change, but "service mode" keeps two meanings.
- **C. One name, "Live", for both.** Simplest to say, but people cannot tell which one needs a church set up.

*Recommendation:* A, because each name says what you do, and followers have one button to look for.
*Blocks:* the wording in phase 3. Fixes to the faults do not wait.

**Q2. Who in a church may start and control its live service?**
*Why:* today only the church's admins (people who can also change its members and settings) and iHymns admins. The person running the songs is often a volunteer.
- **A. Church admins, plus people they mark as "Service leader" (recommended).** A leader can start, control and end that church's services, and nothing else.
- **B. Church admins only, as now.** Nothing to build, but volunteers must be made full admins or share a sign-in.
- **C. Any member of the church.** No set-up, but any member could take over the screen during worship.

*Recommendation:* A, because it gives volunteers just enough.
*Blocks:* only the "Service leader" part of phase 5.

**Q3. What should happen when a church service runs past its planned end?**
*Why:* today every phone is dropped at that minute, even in the middle of a song. While a service is live, joined phones may also open songs under the church's licence, so it should not stay open for ever.
- **A. Keep going while the leader is still changing songs, and end after 30 quiet minutes (recommended).** It always stops 3 hours after the planned end. The leader can also add time or end it.
- **B. Warn the leader 10 minutes before, with an "Add time" button; end on time if nobody taps.** Tighter, but a busy leader may miss it and everyone is dropped.
- **C. Keep going until someone ends it.** Never interrupts, but a forgotten service stays open.

*Recommendation:* A, because nobody is dropped mid-song and a forgotten service still closes.
*Blocks:* phase 2, which should land before launch.

**Q4. Should a church service be able to run from a set list, and is that needed for launch?**
*Why:* today the operator searches for each song during the service. Your set lists already hold the order.
- **A. Yes, straight after launch (recommended).** The reliability fixes go first. Searching still works meanwhile.
- **B. Yes, before launch.** Better on day one, but launch waits for it.
- **C. No, keep searching.** Nothing to build, but it is slow and easy to get wrong.

*Recommendation:* A, because a reliable service matters more on day one than a quicker one.
*Blocks:* phase 7 only.

### Round 2

**Q5. Should the church's big screen be able to show the words of the song, not only the joining code?**
*Why:* the page is called "Projector Screen", but it shows only the code. A church may expect the words.
- **A. Yes, as a choice, after launch (recommended).** The leader picks "Code only" or "Words, with a small code in the corner". Until then the page clearly says it shows the code only.
- **B. No, code only.** Churches keep their own software for the words, and the page is renamed to say what it does.
- **C. Yes, before launch.** The most complete, but launch waits, and it needs its own test on a real projector.

*Recommendation:* A, because small churches without other software gain most, and it need not hold up launch.
*Blocks:* phase 8 only.

**Q6. Must church services pass the real-device test before they are offered at launch?**
*Why:* it is the test in section 4: two people, a computer and at least two phones, about an hour. No complete run is recorded.
- **A. Yes. If it has not passed, launch without church services and keep "Go Live" (recommended).** Churches see "Coming soon" instead of something that may fail in a service. "Go Live" needs only its own short part of the test.
- **B. Yes, and the whole launch waits for it.** Everything arrives together, but one feature can hold back the rest.
- **C. No. Offer it at launch, marked "Beta".** Soonest, but a fault would be found by a congregation.

*Recommendation:* A, because a failure during worship is hard to win back.
*Blocks:* nothing now; it sets the rule for launch day.

---

## 8. Not checked (NOT RUN)

- The alpha, beta and live sites, in any browser. Which database updates are applied there, and which churches, buildings or sessions exist.
- Any real phone, tablet, projector, church wifi or Apple app build.
- A real database: no session was started, joined or ended. Five tests skipped their database half.
- Most faults in 3.2 are from reading the code. Only R1, R3, R4 and the end time in R2 were proved by running it.
- Load: the numbers in R11 are arithmetic, not measurements.
- The QR service (#2112), ProPresenter or other church software.
- A screen reader, keyboard-only use, or contrast.
- Real people doing the steps in 1.2.
- The full test suite; only the 18 checks named in 3.3.
