# Apple Home screen on every device: review and plan (#2376)

Written 2026-12-27 by an Opus planning agent from the real code. **Status: plan only.** Nothing was built or run.
Decisions followed, not re-asked: D-017 to D-020 (public-domain rule), D-022 and D-023 (iPhone Duo and iPad layout), D-028 (Android last), **D-030 (one shared Home core on every platform)**, D-031 and D-057 (brand), D-043, D-045 and D-047 (Apple TV), D-060 and D-061 (accounts).

**In short:** D-030 already says what Home should hold: search and number entry, Continue reading, Next set list, Song of the Day, Browse songbooks, Recently viewed. The Apple TV half was built (`267ada4c`). The iPhone, iPad, Mac and Vision half was not, which is why it looks bare. This plan builds it, makes it use a large screen properly, and tidies the TV.

Paths: `F/` means `appApple/Packages/iHymnsKit/Sources/IHFeatures/`. "Catalogue" means the song list the server has already filtered for this person.

## 1. What Home shows today

| Device | What Home shows | Files | Checked how |
|---|---|---|---|
| iPhone | Song of the Day; Continue Reading; Your Activity; one "Browse Songbooks" button; Recently Viewed. A new person sees **only two cards**, then blank space. No search, number entry, set lists, favourites or live service. Set lists and Live sit under the tab bar's "More" button. | `F/HomeView.swift`, `F/HomeViewModel.swift`, `F/AdaptiveTabShell.swift` | Code, and the 22 Dec store picture |
| iPhone Duo, open | The same column, beside a page saying "Select a Song" | same | Code. On screen: NOT VERIFIED |
| iPad | The same narrow column on the left third; the rest is blank ("Select a Song") | same (`ListAndSongSplit`) | Code, and an older picture (made before the current layout) |
| Mac | The same column, squeezed further. **"Your Activity" is unreadable: its words are stacked one letter per line** | `F/RootContainerView.swift` (`splitView`), `F/HomeActivityCard.swift` | Code and picture |
| Apple Vision | As Mac. The blue "SONG OF THE DAY" label almost vanishes on the glass | same as Mac | Code and picture |
| Apple TV | Rows of large tiles: Continue, Song of the Day, Songbooks, Recently projected; proper loading, offline and "nothing shown yet" states; a sign-in hint | `F/TVHomeView.swift`, `TVHomeViewModel.swift`, `TVHomeShelves.swift`, `TVHomeTiles.swift`, `TVShelfRow.swift` | Code only. On screen: NOT VERIFIED (the TV pictures are older than Home) |
| Apple Watch | No Home. It opens on the service or TV remote, or a "No TV paired" message | `F/WatchRelay/WatchRootView.swift`, `WatchRemoteView.swift` | Code. On screen: NOT VERIFIED |

## 2. Gaps

**iPhone, iPad, Mac and Vision, compared with the TV design**
- No songbook tiles, only a button. The TV shows every book in its own colour.
- No offline state for the page. The TV has one, with Retry. The phone keeps a saved song list but Home does not use it.
- Titles come from a stored copy of what was viewed, not from the catalogue. The TV looks every title up, so a song that becomes hidden disappears.
- **Two faults found while reading (fix first, step 1).** (a) Home does not listen when the reader changes, so after a sign-out today's song stays on screen, and the song list held in memory is not fetched again (the TV does both). (b) After a sign-out, Recently viewed, Your Activity and recent searches stay unless the person had a licence, so the next person on a shared iPad can see them. The website clears personal data at sign-out (rule #54). From reading only: NOT VERIFIED on a device.

**Compared with the web Home** (`appWeb/public_html/includes/pages/home.php`, `js/modules/home-page.js`)
- The web has these and Apple does not: a search button, song number, random song, join a live service, favourites, coloured songbook tiles, Popular Songs, Popular Themes, Most Viewed, and hiding or reordering sections.
- The web has no Continue reading or Next set list card yet either. That stays with #2297.

**Apple TV, compared with its own plan**
- The paired-phone hint in the H1 plan is missing; only the sign-in hint was built.
- Song of the Day loses its first line and its label (for example "Christmas Song of the Day").
- Every song tile looks the same grey, so the page has no focal point.
- When a service is being followed, Home does not say so until a tile is pressed.

## 3. Proposed Home for each device

### 3.1 The rows, in order (D-030)

| # | Row | Shown when | iPhone | iPad, Mac, Vision, open Duo | Apple TV |
|---|---|---|---|---|---|
| 1 | **Live now** ("Following Grace Church", "On the TV: Amazing Grace") | a service or TV link is running | yes | yes | "Following a service", opens Live |
| 2 | **Search box** (opens Search, ready to type) and buttons **Number**, **Random song**, **Join a service** | always | yes | yes | no: these are tabs or remote jobs |
| 3 | **Continue reading** (the last song) | something was viewed | yes | yes | yes, D-045 rules |
| 4 | **Next set list** (name, date, number of songs) | signed in and there is one | yes | yes | owner question 2 |
| 5 | **Song of the Day** | loaded | yes | wide card | wide tile |
| 6 | **Songbooks** (coloured tiles, "See all") | catalogue has songs | row | grid | row, as now |
| 7 | **Favourites** (newest 10, "See all") | there is at least one | yes | yes | no: personal, shared screen |
| 8 | **Recently viewed** | two or more viewed | yes | yes | "Recently projected" |
| 9 | **Popular songs** | fewer than four recently viewed songs | yes | yes | no: keeps the page short |
| 10 | **Your Activity** | something recorded | yes | yes | no: personal |

- **Next set list** uses the date a person can already give a set list on the website (`setlist_schedule_upcoming`, which exists; Apple does not call it yet). If no list has a coming date, the card shows the most recently changed list and is headed "Latest set list", never "Next", because we do not know that it is next.
- **Popular songs** fills the empty space for a new person, then steps aside once they have songs of their own.
- **Left out on purpose:** Popular Themes (Apple has no themes screen to open) and Most Viewed (Your Activity covers it).

### 3.2 What differs by device
- **iPhone, and Duo when closed:** one column; rows 6 to 9 slide sideways.
- **iPad, Mac, Vision, open Duo:** full width, two columns of cards where there is room, songbook tiles in a grid (owner question 1). Nothing sits in the Duo's fold. Mac and iPad: every card works by keyboard, and pointer hover shows. Vision: labels use the system's own text colours so they stay readable on glass; no blue text.
- **Apple TV:** same rows and one-press projecting. Song of the Day becomes a wide tile with its first line and label; add the paired-phone hint and the "Following a service" tile. Colours stay on the shared tokens, so the brand redesign (#2298) restyles it. Moving backdrops stay separate (D-047).
- **Apple Watch:** stays a remote (D-030). Only its empty screen improves: "Start a set list or connect to a TV on your iPhone, and the controls appear here." No songs, so there is nothing to filter and nothing to keep up to date.

### 3.3 Rules for every device
- **New or signed-out person:** search, buttons, Song of the Day, Songbooks, Popular songs. Empty rows are not drawn. One quiet line at the end, "Sign in to keep favourites and set lists on all your devices", can be dismissed for good.
- **Public-domain rule (rule #57):** every song tile on every row is looked up in the catalogue; if it is not there it is not drawn, and no stored title is used. A set list card shows the person's own list name and a count, never song titles. Nothing hints that other songs exist (D-018). When the reader changes, Home empties first, then loads again.
- **Offline:** use the saved song list when the server cannot be reached, with one line "You're offline. Showing songs saved on this device." and Retry. The saved list holds titles, not every song's words, so a song not saved for offline says so when opened. Song of the Day and Popular are left out, not shown as errors. If nothing is saved, show the full offline message with Retry.
- **Accessibility:** row titles are headings; each card reads as one sentence ("Continue reading, Amazing Grace, Mission Praise number 31"); targets are at least 44 points; no movement under Reduce Motion; text uses system sizes only. At the largest text sizes, sideways rows become plain lists and the buttons stack, so nothing is cut off. Today's activity card must also wrap instead of squeezing.
- **Loading:** quiet placeholder cards of the final size, so the page does not jump.

### 3.4 One source, not one copy per device
- `TVHomeShelves` becomes the shared, screen-free `HomeShelves`: it takes the catalogue, history, favourites, set lists and a **setting for who can see the screen** (`personal` or `shared`), and returns the rows. TV uses `shared`; everything else uses `personal`. `TVSongTile` and `TVBookTile` become shared tile data.
- `HomeViewModel` does all the loading for all devices. `TVHomeViewModel` keeps only what is truly TV: the "shown on this TV" list and the Top Shelf banner. There is one per window, made by the app's outer container, so switching sections does not load again.
- Tile and row **drawing** stays separate for TV (remote focus) and touch. The number pad reuses `PhoneNumberPadView`, joining reuses `LiveJoinSheet`, songbook colours reuse `IHSongbookTileStyle`.
- The catalogue lookup is built once per catalogue load, not on every redraw (about 14,000 songs).

## 4. Build plan

Order matters. Steps 1 and 2 touch `AppRootViewModel*.swift`, which another builder is changing now: **start only when that work is committed.** One builder at a time. Swift tests run only with `bash appApple/Scripts/swift-test-isolated.sh --filter <name>`; never a plain `swift test`, and nothing here touches the Keychain (rule #60).

| Step | What | Tier | How it is tested |
|---|---|---|---|
| 1 | Fix the two sign-out faults in section 2: every way out (sign out, sign out everywhere, rejected sign-in, deleted account) clears viewed songs, activity, recent searches and today's song, and fetches the song list again. Signing out offline must still empty the old list | Sonnet, medium | Swift tests written first and seen to fail, for licensed and unlicensed readers. Guard `tests/test-apple-home.js`: every exit reaches the one clearing function |
| 2 | Shared `HomeShelves`, tiles and loading; the TV moves onto it with no visible change; saved song list used when offline | Sonnet, medium | Existing `TVHomeShelvesTests`, `TVHomeViewModelTests` and `tests/test-apple-tv-home.js` still pass (its file-name pattern must be widened, not weakened). New tests: hidden song never returned on any row; `shared` never returns personal rows; order; limits; offline |
| 3 | Two server reads Apple does not have yet: `setlist_schedule_upcoming` and `popular_songs`. No server change | Sonnet, medium | Decoding tests from recorded answers; signed out makes no set list call; a date is shown as a calendar date and never moved by time zone (rule #59); a deleted list is ignored |
| 4 | New Home for iPhone, with every state in 3.3 and a "What Home shows" screen in Settings (a switch for each of rows 5 and 7 to 10, kept on this device) | Sonnet, medium | Guard: Home files never ask the server for songs themselves, take titles only from the tile type, have spoken labels and no fixed text sizes. Existing `test-native-feel-apple.js` and `test-apple-duo-navigation.js` pass |
| 5 | Large-screen Home (owner question 1): iPad and Duo first, then Mac and Vision. Try Mac and Vision in a small test first, because Apple's three-column view cannot simply drop a column; if it fights back, widen the middle column instead and report it | Sonnet, medium | Navigation tests: place kept when a Duo opens and closes; a place saved by the older version still opens; a song link opened from Home still opens on Home |
| 6 | TV polish in 3.2, and the set list row if question 2 says so | Sonnet, medium | `TVHomeShelvesTests`; guard: set list row only behind its switch, switch off by default and turned off at sign-out; nothing of it in the Top Shelf banner |
| 7 | Watch wording; help text, `WHATS-NEW.md`, `CHANGELOG.md`, handoff, #2297 and #2376 | Haiku, medium | Existing Watch tests; `node tools/run-node-tests.js` |
| 8 | Review of the whole change, then a second AI tool (rule A6) | Opus, high | Serious problems fixed and only the fixes re-checked, three rounds at most |

**Every guard must be proven able to fail:** break the code on purpose, see it go red, restore it, and list the breaks in the file's header (rule #34).

**Build check after each of steps 2 to 7, all five platforms, unsigned:** `bash appApple/Scripts/check.sh build` covers iPhone/iPad, Mac, TV and the Watch code. It has **no Vision build**, so also run `xcodebuild -project appApple/iHymns.xcodeproj -scheme iHymns -destination 'generic/platform=visionOS Simulator' CODE_SIGNING_ALLOWED=NO build`, using the same output folder as the script. If a simulator is not installed, write NOT RUN. Files stay under 400 lines (`loc-budget.sh`).

**By eye before calling it done:** new, signed-out, signed-in and offline, each in light, dark and the largest text size, on iPhone, iPad, Mac and Vision; the TV with a real remote; VoiceOver on one phone. These are working pictures only; store pictures wait (D-043).

**Separate issue to file:** Apple apps cannot *set* a set list's date, only the website can. The server action exists. Until it is built, Apple-only users see "Latest set list".

## 5. Owner questions

**Question 1. On iPad, Mac, Vision and an open iPhone Duo, should Home fill the whole screen?**
- *Why it needs deciding:* D-022 (OD-2) chose "list beside the words" for iPad and Duo. That suits real lists such as Search. The pictures show Home squeezed into a narrow strip next to a large blank area, with broken text on Mac. Changing Home changes part of that decision, so it is yours.
- **A. Fill the screen (recommended).** Home uses the full width. Opening a song shows the song full width, and Back returns to Home. Songbooks, Search, Favourites and Set lists keep the list beside the words. Cost: from Home you cannot see your cards and a song's words at the same time.
- **B. Keep the strip and fill the blank side** with Song of the Day's details. Home and words stay side by side, but the cards stay cramped and the songbook tiles have little room.
- **C. Leave the layout alone.** Least work. Large screens still look mostly empty when the app opens.
- *Recommendation: A,* because Home is a page to choose from, not a list to read beside. Do nothing means C. Blocks step 5 only.

**Question 2. Should the Apple TV's Home be able to show the signed-in person's next set list?**
- *Why it needs deciding:* it is the most useful thing for a church about to start, but everyone in the room sees it, and a list name can be private ("Funeral for ..."). D-043 fixed the TV's rows without it, and D-045 keeps personal things off the TV unless the "This is my own TV" switch is on. That switch also shows viewing history.
- **A. Never.** Nothing private can appear. Leaders keep running set lists on the TV from their phone, as they can now.
- **B. Only with "This is my own TV" on.** No new switch, but a church would have to show the leader's viewing history to get its set list.
- **C. A separate switch, "Show my next set list on this TV", off by default (recommended).** The church gets the set list without the history. Cost: one more switch in the TV's Settings. Signing out turns it off.
- *Recommendation: C.* Do nothing means A. Blocks only the last part of step 6.

### Settled from principles (no answer needed; say if you disagree)
- Row order is D-030's. Favourites, Popular and the three buttons are the "extras" D-030 allows.
- People can hide rows on this device; dragging rows into a new order and syncing the choice wait for feedback.
- The Watch stays a remote, and the iPhone keeps its seven tabs (both D-030).
- "Latest set list" is used when we do not know what is next, because the app must not claim more than it knows.
- Offline shows what is saved, with one line of explanation, not an error card for each row.
- Colours come only from the shared tokens. No new colours before the brand redesign.
- The request can be read as "the iPhone needs work" or "the TV needs work too"; the plan does both, with the phone first.
- Home Screen widgets stay in #1414 and #2326.
