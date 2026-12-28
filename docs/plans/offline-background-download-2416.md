# Plan: offline downloads that keep running (website and Apple apps)

**Issue:** [#2416](https://github.com/MWBMPartners/iHymns/issues/2416) · **Written:** 28 December 2026 · **Status:** plan only, nothing built. Waiting on the owner decisions in section 12.
**Build order:** server, then website, then Apple apps (D-028). Android is recorded as a design note only.

## 1. What is wanted

Someone taps "Save All for Offline" on a songbook of 1,355 songs. They must be able to close the progress screen, read a song, switch tabs or leave the app, and the download carries on. Cancel stays, but is no longer the only way out. The website does the same as far as browsers allow. Progress also shows on the Lock Screen and in the Dynamic Island where they exist, or the nearest equivalent.

**"Done" means:** the download is not tied to any screen; it remembers what it has saved and picks up where it stopped; progress can be seen and controlled from anywhere in the app; and nothing is saved after a sign-out or a change of reading rights has cleared the device.

### Words used here

| Word | Meaning |
|---|---|
| **Download manager** | The one part of the app that owns all downloads. No screen owns it; screens only show it. |
| **Job / item** | A job is one download a person asked for (a songbook). An item is one song or one file in it. |
| **Suspended** | The app is still in memory but the system has frozen it, usually soon after the person leaves it. Its code does not run. |
| **System transfer** | An Apple "background URLSession": the app hands a list of downloads to the system, which fetches them even while the app is suspended. |
| **Continued task** | Apple's `BGContinuedProcessingTask` (iPhone and iPad, version 26 on): work a person started that the system lets carry on after they leave the app. The system shows its own progress card with a stop button. |
| **Live Activity** | A small live card on the Lock Screen. On iPhones that have it, the **Dynamic Island** (the cut-out at the top of the screen) shows a short version. |
| **Service worker** | A script the browser runs beside the website's pages. It can outlive a page for a short time, but the browser may stop it. |
| **Background Fetch** | A browser feature (Chrome, Edge, Opera, Samsung Internet) in which the browser itself downloads a list of files and shows the progress, even after the page is closed. |
| **IndexedDB / Cache Storage** | The browser's small database, and its store of saved pages and files. |
| **Reading scope** | Whether this reader may see only confirmed public-domain songs, or licensed songs too (rule #57). |
| **ETag** | A short fingerprint of a reply. If it has not changed, the server answers "same as before" and sends nothing else. |
| **APNs** | Apple's push service: how a server reaches an app that is not running. |

## 2. How it works today (read from the code, not run)

**Apple apps**
- `SongbookBulkSaveView` creates `SongbookBulkSaveViewModel` itself and cancels it when the sheet goes away. That is why closing means cancelling.
- Songs are fetched one at a time with one `song_detail` request each. Nothing about progress is saved, so a restart begins again from the first song.
- No code uses system transfers, continued tasks, Low Power Mode, mobile-data rules or notifications. The only declared background mode is audio.
- A Live Activity already exists for the song being sung (`IHLiveActivity`, shown by the `iHymnsWidgets` extension), and `NSSupportsLiveActivities` is already set in the iPhone app.

**Website**
- The service worker fetches a whole book in one `bulk_songs` request. No dialog blocks the page, so the person can keep browsing, and moving between pages does not stop it.
- It is not wrapped in `event.waitUntil` (the way a worker tells the browser "I am still busy"), so the browser may stop it part-way. There is no saved queue, resume, pause or cancel.
- Progress is only visible in Settings. Progress messages do not name the songbook, so more than one button can react to the same message.

**Faults found while reading, fixed by this plan**

| # | Fault | Fixed in |
|---|---|---|
| F1 | `bulk_songs` is marked as shareable for an hour unless content gating is on, even when the public-domain rule is on and the reply differs by reader. A stored copy made for one kind of reader could be reused for another. The rule is off on every channel by default. | S1 |
| F2 | Clearing saved songs (sign-out or scope change) does not stop a download already running, on either platform, so songs could be written after the clear. Today's Apple sheet mostly hides this; a background download would expose it. | W2, A2 |
| F3 | The website's long downloads are not wrapped in `event.waitUntil`. | W2 |
| F4 | The Apple `song_detail` request does not send the sign-in, so a signed-in licensed reader is answered as a visitor. The new batch request sends it when there is one. Ordinary song opening needs its own issue. | A2 and a new issue |

## 3. What each platform really allows

### Apple

| Platform | While the app is open | After leaving the app | After the person closes it for good | Progress outside the app |
|---|---|---|---|---|
| **iPhone, iPad** | Full speed | System transfers carry on. A continued task also keeps the app awake to save songs and update progress. | **Swiping the app away in the app switcher stops everything**: Apple cancels both. Songs already saved stay. It resumes at the next opening. | Live Activity; Dynamic Island on iPhones that have it |
| **Mac** | Full speed. Closing the window is fine while the app is running. | Carries on | Quit: transfers already handed over may finish. The app collects them and resumes at the next opening. | In-app indicator. Our own Live Activity needs macOS 27.3 (step A7). |
| **Vision Pro** | Full speed | System transfers carry on. No continued tasks. | As iPhone | In-app indicator only (no ActivityKit) |
| **Apple TV, Watch** | No "Save All" exists | Not in this plan | Not in this plan | Not in this plan |

Limits that shape the design:
- Continued tasks must be started by a person's action while the app is open. The system can end them, starting with those showing little progress.
- System transfers started while the app is in the background may be delayed by the system. The app is woken when the whole set is done, not per file, and frequent wakes are slowed down. **So every request is handed over at the start, in one session.**
- System transfers save to files only, wait for a connection by themselves, follow redirects without asking, and give up after 7 days by default.
- `BGProcessingTask` (overnight upkeep) runs only when the device is idle and does not exist on Mac or Watch. It is not used in the first version.

### Browsers

| Browser | Page open | Moving between pages | Tab or installed app closed |
|---|---|---|---|
| Chrome, Edge, Opera, Samsung Internet | Works | Works | **Carries on with Background Fetch**, with the browser's own progress and cancel. Pauses when offline. |
| Safari (Mac, iPhone, iPad, and Home Screen app) | Works | Works | Stops soon after. Resumes at the next opening. |
| Firefox | Works | Works | Stops. Resumes at the next opening. |

- Background Sync (a "try again when online" nudge) exists in Chrome, Edge and Samsung only and is not meant for large downloads. It is used only to restart the queue.
- Browsers may delete saved data when space runs short. `navigator.storage.persist()` asks them not to. Safari grants it by its own judgement, for example to Home Screen apps; Firefox asks the person.
- **We never promise more than this.** On Safari and Firefox the text says "Keep iHymns open to finish. If you close it, the download carries on next time."

## 4. Server

Today 1,355 songs mean 1,355 `song_detail` requests. At 240 a minute that is at least 5.6 minutes, and signed-out people behind one church connection share that allowance. Two new read-only actions replace it.

**`offline_manifest&songbook=CODE`**: the list of songs this reader may save, each with a version (from `tblSongs`.`UpdatedAt`). The ETag is a fingerprint of the actual list plus the reading scope, so a swap of one song for another is noticed.

**`offline_songs&songbook=CODE&ids=...&as=json|html`**: up to 50 songs in one reply. `json` has the same shape as `song_detail` (Apple); `html` has the same shape as a `bulk_songs` entry (website). Each requested song gets its own result: `ok`, `moved`, `gone` or `unavailable`. One bad song never fails the batch.

1,355 songs become **1 manifest + 28 batches + 1 final manifest check = about 30 requests**. A later update asks only for songs whose version changed.

Rules for both:
- Reuse `songVisibleSql`, `songAudienceSql`, `pdScopeApplyForGating` and the existing content-gating resolver, including the "may save offline" ability. Never a second copy of the rule. Any error means "not available".
- Move the building of the `song_detail` reply into one shared function first, with an unchanged result, then use it for both.
- Never load the whole catalogue (rule #17). Refuse more than 50 ids, or ids from another book.
- Private replies only: `Cache-Control: private, no-cache` on the manifest, `private, no-store` on the batches.
- Own allowance in `enforceReadRateLimit` (`offline`, 240 a minute). A `429` carries `Retry-After`, and both clients wait that long. Clients send one batch at a time.
- An empty songbook answers the same "not found" as its page.
- `bulk_songs` stays for older service workers, with F1 fixed.
- Both actions go in `api-docs.yaml` in the same commit.

**Known gap:** correcting something shared, such as a writer's name, may not change a song's own version. "Refresh All" in the Downloads section downloads everything again for that case.

## 5. The download manager (same rules on both platforms)

**One manager per app.** Apple: built once in `AppRootViewModel.makeLive()`. Website: inside the service worker. Screens send it commands and read its state; no screen creates it, holds its task or stops it on closing.

**Saved state**

| Record | Holds |
|---|---|
| Job | Songbook code and name, who asked (person, or later the automatic saving of D-081), include files yes/no, state, reading scope, account stamp, generation number, counts, last problem |
| Item | Song or file, version wanted, state, attempts, next try time, size if known |

Job states: `waiting`, `downloading`, `paused by you`, `waiting for Wi-Fi / connection / space`, `finished`, `finished with problems`, `cancelled`.
Item states: `waiting`, `downloading`, `saved`, `failed`, `not available`.

**Behaviour**
1. Read the manifest and mark songs already saved at that version as done. Only the rest are fetched.
2. Save each batch and mark its items in one step, so a crash never loses count.
3. Failure: wait and retry, with longer waits, at most 4 attempts per item. Then mark it failed and carry on. The end message says "1,352 saved, 3 could not be downloaded" with **Try Again**.
4. Reopening the app or site resumes unfinished jobs without asking. A job the person paused stays paused.
5. Jobs run one after another. Starting the same book twice shows the running job.
6. **Songs that change while downloading:** the final manifest check fetches differences once more, one extra pass at most. Anything still changing shows as "Update available".
7. A saved copy is removed only when the server names that song as `gone` or `unavailable` for the same reading scope. It is never removed because of an error, an empty list or no connection.

**Sign-out and change of reading rights (rule #57).** Order matters:
1. Stop the job and cancel every transfer.
2. Raise the **generation number** (a counter meaning "everything before this is void").
3. Clear saved content as today.

Every save checks the generation number in the same step as the write, so a late reply is thrown away. Each reply's `X-iHymns-Content-Scope` must also match the job, or the job stops. If the sign-in changes but nothing needs clearing, the job restarts its remaining requests under the new identity. After a clear, the job is gone and the app says "Downloads stopped because you signed out."

**Songbook list saved for offline use (#2411).** The job keeps the book's name, so the Downloads section reads properly offline without waiting for #2411. When #2411 is built, its saved list joins the same clearing step. Neither blocks the other.

**Automatic saving of favourites and set-list songs (D-081, #2382)** will use this manager. It must not become a second downloader.

## 6. What the person sees

**Progress screen.** The main button is **Keep Downloading**, which closes the screen. **Pause** and **Cancel Download** sit apart from it. Swiping the sheet down does the same as Keep Downloading.

**Small progress indicator, everywhere.** One slim row: "Saving *book* · 412 of 1,355", with a thin bar. Tapping it opens Downloads.
- Apple: in the existing bottom strip (`BottomStatusHost`), above whatever is at the bottom (D-125). It never covers song or set-list buttons.
- Website: one fixed bar owned by the app shell. It removes itself first on every page change and is redrawn from saved state (rule #32). It can be tucked away to a small button.
- It disappears a few seconds after success. Problems stay until seen.

**Downloads section.** In "Storage & Offline" on Apple and "Offline and this device" in the website's Settings: each job with progress, Pause, Resume, Cancel, Try Again; saved books with size, Update, Refresh All and Remove; and the settings below.

**Settings and safe defaults**

| Setting | Default |
|---|---|
| Download using mobile data | Decision 1 |
| Include audio and sheet music | Off, as today |
| Show progress on the Lock Screen (Apple) | Decision 3 |
| Tell me when a download finishes | Decision 5 |

- **Low Power Mode, Low Data Mode, browser Data Saver:** follow the device. A download that is waiting says why and offers **Download Anyway** for that job. Low Power Mode delays audio and sheet music only.
- Safari and Firefox cannot tell a website whether it is on mobile data. There the switch is replaced by one line saying so.
- **Storage:** check free space before starting and between batches. Too little: do not start, and say "This needs about 300 MB. You have 120 MB free." Running out part-way pauses the job and keeps what is saved. A size is shown only when known.

**Accessibility.** The indicator is one button with a full spoken label. Screen readers hear start, each quarter, finish and problems, not every song. Colour is never the only sign. With Reduce Motion on, the bar changes without animation and nothing spins. Large text wraps rather than cutting off. Targets are at least 44 points.

## 7. Apple engine

- **All words and files travel by system transfer**, in one background session, handed over at the start while the app is open. A `429` puts that batch back with its `Retry-After` as the earliest start time.
- **On iPhone and iPad a continued task runs alongside.** It keeps the app awake to save batches and report true progress. If the system refuses or ends it, the transfers still finish.
- The stop button on the system's card and the system ending the task may look the same to the app. **Both therefore pause the job**, never delete it, and the app shows Resume. Step A0 checks whether they can be told apart.
- When the system wakes the app, it saves the finished files, updates the state and tells the system it is done.
- The batch request sends the sign-in when there is one (`optionalAuth`) and always the reading-scope header, so store builds stay public-domain only (D-017).
- New tables `download_job` and `download_item` are an additive step in `OfflineStore`. The generation check and the song write share one database transaction.
- On Mac, the manager asks the system not to slow the app down while a job runs, and lets the computer sleep as normal.
- Transfers sit behind a small interface so tests use a stand-in and never the network or the Keychain (rule #60).

## 8. Live Activity, Dynamic Island and equivalents

**The catch.** A Live Activity cannot fetch anything itself. Only the running app, or a push from our server through APNs, can change it. Once the app is suspended, a card we draw ourselves **freezes at its last number**.

**The answer.** A continued task keeps the app awake, and the system draws its own live progress card for it. So:

| Situation | Card shown |
|---|---|
| iPhone or iPad, continued task accepted | The **system's card**, true numbers. We do not add a second. |
| Continued task refused, or step A0 shows the system's card is not in the Dynamic Island | **Our own card**, started while the app is open |
| Live Activities switched off, or not supported | No card. The indicator in the app always works, plus the finish notification if chosen. |

If the person turns our Lock Screen switch off, no continued task is requested. System transfers still carry on.

**Our own card**
- *Lock Screen, StandBy:* book name, "412 of 1,355", bar, state.
- *Dynamic Island, compact:* download icon and percentage. *Minimal:* a small ring. *Expanded:* book name, count, bar, and Pause.
- *Apple Watch Smart Stack, CarPlay, Mac menu bar:* the system mirrors the iPhone's card in a small layout. Buttons do nothing in CarPlay.
- It shows the songbook name and counts only, never song titles, because a Lock Screen is public (rule #57).
- Each update carries a "stale after" time. Once stale, it says "Continues in the background" instead of an old number.
- It ends by itself: finished cards go after 15 minutes. A sign-out clear ends it at once.
- It ranks below the "now singing" card, so a service is never pushed aside by a download.
- It lives in the existing `iHymnsWidgets` extension. No new extension is needed.

**System limits.** Started only while the app is open (or from a special button action); at most 8 hours active, then up to 4 more on the Lock Screen; 4 KB of data; people can switch Live Activities off; none on Apple TV or Vision Pro. The system controls animation. The card also respects the dimmed always-on screen and Reduce Motion.

**Updates by push.** Our server already sends pushes for the "now singing" card. A download is different: only the phone knows its progress. The phone would have to report it to our server so the server could send it back, meaning a stored card address, a record of what is being downloaded, and a request per update. Recommended against (decision 4). The download card is started with **no push address**, and a test keeps it so.

**Equivalents elsewhere**

| Platform | Equivalent |
|---|---|
| Website, Chrome family | The browser's own download notice, from Background Fetch |
| Website, Safari and Firefox | The bar in the page; a finish notification if chosen and permitted |
| App icon badge (website) | Not used: a badge reads as an unread message |
| Mac | The indicator in the app; our own card from macOS 27.3 (A7) |
| Watch | Mirrors the iPhone card; nothing to build |
| Android (built last, D-028) | A user-started transfer job with an ongoing progress notification with Pause and Cancel. Android 16's `ProgressStyle` is aimed at journeys such as deliveries, so check whether a download qualifies. Record in #199. |

## 9. Website engine

- Pages send `DOWNLOAD_START`, `DOWNLOAD_PAUSE`, `DOWNLOAD_RESUME`, `DOWNLOAD_CANCEL`, `DOWNLOAD_STATUS`. Names live in `js/constants.js`. Every progress message names its job and songbook.
- The worker keeps jobs and items in IndexedDB (`ihymns-downloads`) and songs in the existing `ihymns-saved-songs` cache, which already survives updates.
- **Basic path, all browsers:** fetch one batch inside `event.waitUntil`, save, report. Any open page then asks for the next step. If the worker is stopped, the next page message or page load carries on from saved state.
- **Better path, where Background Fetch exists:** remaining batches are handed to the browser as one named fetch. Results can only be read when it ends, whether it finished, failed or was stopped, so whatever arrived is saved then and the rest returns to the basic path. If a person cancels in the browser's notice, the job is paused, not deleted.
- One lock (`navigator.locks`) covers saving and clearing, so two tabs cannot run the same job twice and a clear cannot overlap a save.
- `CLEAR_SONG_CACHES` follows the order in section 5: stop, raise the generation, clear. It also cancels any Background Fetch.
- Worker requests use `cache: 'no-store'`.
- `offline-ui.js` and `settings.js` lose their own progress tracking and read from one new module, `js/modules/downloads.js`.

## 10. Tests

New tests are written with each step and fail first. Swift tests run **only** with `bash appApple/Scripts/swift-test-isolated.sh`.

| Area | What is proved |
|---|---|
| PHP | Manifest and batch agree with `song_detail` for the same reader; public-domain, licensed and gated readers; 50-id limit; ids from another book refused; private caching (F1); ETag changes on swap, edit and scope; empty book; rate limit |
| Worker | Pure queue rules: resume, 4 attempts, `Retry-After`, no space, one extra pass; clear during a download leaves nothing behind (F2); Background Fetch stopped half-way |
| Swift unit | The same queue rules; late reply after a clear refused; scope mismatch stops the job; state survives rebuilding the manager; wake-up handling; which card is chosen, never two |
| UI, Apple | Start, close the sheet, open a song, switch tabs: the indicator continues; Pause, Resume, Cancel; largest text size |
| UI, website | Start, move through three pages, reload, resume; the bar never doubles up; keyboard and screen reader |

**Guards** (find their files from the tree, ignore comments, and are proved able to fail by breaking the code):
1. `test-apple-download-owner.js`: no view or view model creates the manager, and no `onDisappear` cancels a download.
2. `test-web-download-owner.js`: no page module starts a bulk song fetch or keeps its own download state, and every worker download path is inside `waitUntil`.
3. `test-download-clear-order.js`: on both platforms, stopping and raising the generation come before clearing.
4. `test-apple-download-activity.js`: the download card has no push address and no song title, and is never started alongside a continued task.
5. The existing `test-pd-scope-guard.php` and `test-content-scope.js` cover the new actions and messages.

**Real devices only** (never reported as passed until done): leaving the app mid-download, swiping it away, locking the phone, aeroplane mode, Low Power Mode, Dynamic Island, StandBy, Android Chrome with the app closed, and an iPhone Home Screen app.

## 11. Risks

| Risk | Answer |
|---|---|
| Content saved after a clear | Generation number checked with every write; guard 3 |
| People expect it to continue after swiping the app away | Say so in one line on the progress screen; resume automatically |
| Batches of 50 are slow on shared hosting | Measure in S2. Aim for under 2 seconds; otherwise drop to 25. |
| System card behaves differently on devices | Step A0 first; our own card is the fallback |
| Two ways to download on the website | One saved state and one set of rules; Background Fetch added only after the basic path works |
| The browser deletes saved songs | Ask for persistent storage; show "Needs downloading again" honestly |
| Old service workers during an update | `bulk_songs` stays |
| Uncommitted Apple project changes by others | A5 touches `Info.plist` and the project file: start only when those have landed |

## 12. Decisions for the owner

Each can be asked as one Claude Question. Server and website steps S1 to W2 are not blocked by any of them.

**Decision 1. Should downloads use mobile data?**
Songs' words are text; audio and sheet music are much larger. *Blocks W3 and A3.*
- **A. Words on any connection; audio and sheet music on Wi-Fi only (recommended).** A switch allows everything on mobile data. A download works anywhere, and nobody gets a surprise bill from audio.
- **B. Wi-Fi only for everything.** Safest for data. But someone away from Wi-Fi taps Save and nothing happens until later.
- **C. Any connection for everything.** Simplest. A book with audio could use a lot of someone's allowance.

*Why A:* it protects people from the costly part without making the button seem broken. Safari and Firefox cannot tell a website which connection is in use, so there the choice cannot be enforced and the page will say so.

**Decision 2. When someone cancels part-way, what happens to songs already saved?** *Blocks W3 and A3.*
- **A. Keep them (recommended).** Cancel stops the rest. The message says "412 songs kept", with a Remove button.
- **B. Remove them.** The device goes back to how it was. Someone who cancels by mistake starts again.
- **C. Ask each time.** Clear, but one more question on every cancel.

*Why A:* nothing useful is lost, and removing is one tap away.

**Decision 3. Should progress show on the Lock Screen and in the Dynamic Island without asking first?** The card shows the songbook's name and a count, never song titles. *Blocks A5.*
- **A. On by default, with a switch in Settings (recommended).** People see progress straight away and can turn it off. The phone's own setting for Live Activities also applies.
- **B. Off by default, with a switch.** Nothing new appears on anyone's Lock Screen, but most people will never find it.
- **C. Ask the first time.** Explicit, but adds a question to a simple task.

*Why A:* the person has just started the download, so the card is expected, and it shows nothing private.

**Decision 4. Should our server push updates to that card in the first version?** While the app is asleep, only a push can change a card that we draw ourselves. *Blocks A6 only.*
- **A. No (recommended).** Apple's own progress card stays correct because the system keeps the app awake. If that is not available, our card says "Continues in the background" instead of a number. Nothing about downloads is sent to our server.
- **B. Yes.** Our card could keep counting. The phone would have to tell our server what it is downloading, and we would store an address for each card, change the privacy page and send many more requests.

*Why A:* B costs privacy and server load to improve a rare case.

**Decision 5. Should people be told when a download finishes and they are not in the app?** This needs the phone's or browser's permission to send notifications. *Blocks W4 and A5.*
- **A. Off, with a "Tell me when it finishes" switch beside the download (recommended).** Permission is asked only when someone turns it on.
- **B. Ask permission at the first download.** More people get the message, but many refuse such requests, and a refusal is hard to undo later.
- **C. No notification at all.** Least work. On the website and Vision Pro, people must come back to check.

*Why A:* permission is asked only of people who want it.

**Decision 6. On iPhone and iPad, whose progress card should we use?** *Blocks A5 and A6.*
- **A. Apple's card first, ours as the backup (recommended).** Apple's shows true progress after the person leaves the app, but we control only its words, not its design. Ours appears if Apple's is not available, or if testing shows Apple's does not appear in the Dynamic Island.
- **B. Always our own card.** Our design everywhere. But the number stops moving soon after the person leaves the app.
- **C. Apple's card only.** Less to build. When the system refuses it, nothing shows on the Lock Screen.

*Why A:* a correct number matters more than our own design.

**Settled from existing principles, not asked** (say if you disagree): unfinished downloads resume by themselves; books download one after another; audio and sheet music stay off by default; the indicator sits in the existing strip (D-125); Low Power, Low Data and Data Saver settings are followed, with "Download Anyway"; no app icon badge; Apple TV and Watch get no "Save All" in this work.

## 13. Steps

**Who:** Sonnet at medium effort builds; Opus at high effort reviews. **Limits:** if a builder's tests still fail after 2 attempts, the step returns to Opus for a new approach. Reviews: at most 3 rounds, serious faults only; the rest become issues. Every step ends with its tests, documents, commit, push and a note on #2416.

| Step | Work | Builds | Reviews |
|---|---|---|---|
| **S1** | Fix `bulk_songs` caching (F1), with a test that fails first | Sonnet | Opus |
| **S2** | Shared `song_detail` builder; `offline_manifest`, `offline_songs`; allowance; `api-docs.yaml`; measure speed | Sonnet | Opus (security, reading scope) |
| **W1** | Pure queue rules and IndexedDB state, with tests | Sonnet | With W2 |
| **W2** | Worker takes over the queue: `waitUntil`, resume, pause, cancel, generation number and clearing order (F2, F3); guards 2 and 3 | Sonnet | Opus (data safety) |
| **W3** | `downloads.js`, the bar, Downloads section, settings, storage messages; remove the old progress code | Sonnet | Opus (accessibility, polish) |
| **W4** | Background Fetch path, Background Sync nudge, finish notification | Sonnet | Opus |
| **W5** | Help pages, What's New, changelog; browser checks | Haiku | Opus |
| **A0** | Small trial on a real iPhone: continued task, `Info.plist` keys needed, its card, the stop button, Live Activities off, locked phone. Results go on #2416. Throwaway code, not merged. | Sonnet | Opus reads the results and confirms or changes A4 to A6 |
| **A1** | `download_job` and `download_item` tables; queue rules; tests | Sonnet | With A2 |
| **A2** | Manager built in `makeLive()`; system transfers; batch request with sign-in and scope; generation number and clearing (F2, F4); guards 1 and 3 | Sonnet | Opus (data safety, concurrency) |
| **A3** | New progress screen, indicator, Downloads section, settings, storage and network rules; UI tests | Sonnet | Opus (accessibility, native feel) |
| **A4** | Waking for finished transfers; resume at opening; Mac and Vision Pro behaviour | Sonnet | Opus |
| **A5** | Continued task on iPhone and iPad, Lock Screen switch, finish notification | Sonnet | Opus |
| **A6** | Our own card and Dynamic Island layouts, as the backup; guard 4 | Sonnet | Opus |
| **A7** | Optional: our own card on Mac, macOS 27.3 and later. Only if A6 shows it is small; otherwise its own issue. | Sonnet | Opus |
| **A8** | Help, What's New, store privacy answers checked, real-device list | Haiku | Opus |

S1 and S2 come first. W steps run in order, then A steps. A0 may run early because it changes nothing else.

**Issues to open when building starts:** ordinary song opening on Apple does not send the sign-in (F4); saving for offline on Apple TV and Watch; Android design note added to #199; D-081 to use this manager, noted on #2382.

## 14. Not checked

Nothing here was run. These points come from reading code, Apple's headers and public documents, and need the step shown:
- whether the system's card appears in the Dynamic Island, and whether stopping it differs from the system ending it (A0);
- whether continued tasks need a background mode as well as a permitted identifier (A0);
- whether the offline database can be written while the phone is locked (A0);
- whether SwiftUI's wake-up hook works on every platform here, and what a Mac does with transfers after quitting (A4);
- how large and how slow a batch of 50 songs is, and the size of a full book (S2);
- whether Safari's removal of unused site data spares Home Screen apps (W5);
- `navigator.locks` inside service workers in every supported browser (W1);
- whether an Android download may use the new progress style (Android work).

## 15. Sources

[Live Activities](https://developer.apple.com/documentation/activitykit/displaying-live-data-with-live-activities) · [Continued tasks](https://developer.apple.com/documentation/backgroundtasks/bgcontinuedprocessingtask) · [Background transfers](https://developer.apple.com/documentation/foundation/downloading-files-in-the-background) · [Background Fetch](https://developer.chrome.com/blog/background-fetch) · [Browser storage limits](https://developer.mozilla.org/en-US/docs/Web/API/Storage_API/Storage_quotas_and_eviction_criteria) · [Safari storage policy](https://webkit.org/blog/14403/updates-to-storage-policy/) · [Android progress notifications](https://developer.android.com/develop/ui/views/notifications/progress-centric)

## Changed by D-138 (2026-12-28)

The website no longer hands downloads to the browser's Background Fetch (section 4's Chrome-family row, section 6's "better path", the W4 Background Fetch step and the matching tests are withdrawn). The decision is `docs/decisions/138-*`. On the website, in every browser, a download runs while iHymns is open and carries on from where it stopped the next time it is opened; the bar says "Keep iHymns open to finish. If you close it, the download carries on next time." The Apple and Android sections are unchanged. The text above is left as written for the history.
