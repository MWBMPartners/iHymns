# Apple app: one rule for who is reading (#2607)

**Date:** 2 January 2027. **Decision:** D-261 (also D-252, D-257). **Also closes:** #2603 points 1 to 4.
**Who does what:** plan and check by Opus; build by Sonnet, medium effort; one check at the end.
**State:** built (steps 1 to 6), then the room-token and unread sign-in faults fixed. Section 3 describes the code before the work.

## 1. The rule

> **First find the sign-in saved on the device. Then ask. Every request says who is asking, and every
> answer is used only for the person it was asked for.**

In practice:

1. **One identity.** The `Authorization` header is the only way the app says who is asking. It carries
   whichever sign-in is in use: the device's own, or the older shared one. The app neither sends nor
   keeps website cookies.
2. **Every request carries it**, except the requests that sign somebody in, and usage statistics.
3. **Songs wait for the sign-in lookup, not for the network.** For a device with its own sign-in, the
   wait is one read from the device.
4. **One reader of the site status.** Only `loadAppStatus()` reads `app_status` and acts on its reader
   type (the word `licensed` or `public-domain`). It acts only if the app knows who is signed in, and
   the same person is signed in now as when it asked.
5. **Saved songs are emptied by that word, or by a licensed person signing out. Nothing else.**
   No answer (offline, rule off, failed check) changes nothing.
6. **Songs held in memory belong to one sign-in.** When the sign-in changes they are dropped and, if a
   screen had asked for them, fetched again.

## 2. What the server accepts (no server change needed)

- `getAuthenticatedUser()` in `api.php` reads the `Authorization` header first and the `ihymns_auth`
  cookie only if there is no header. `pdScopeRequestRestricted()` uses it for every action, so **all song
  actions already honour the header**. So does `song-media.php`.
- A sign-in that is no longer valid gets a normal signed-out answer from song actions, **not a 401**.
  Only actions that need a sign-in answer 401. The app must not expect a song request to report it.
- Every `/api` answer carries the header `X-iHymns-Content-Scope` while the rule is on. It says
  `public-domain` after a failed check too, so **only `licensed` may be believed from it**. The body
  field `contentScope` is left out after a failed check (D-177), so that field stays the one that can
  empty anything.
- `songs_index` answers are marked `no-cache`, and their tag includes the reader type.

## 3. What is wrong today

| # | Found by reading | Effect |
|---|---|---|
| a | Song requests send no header. Password and email sign-ins also set a website cookie, which the shared session stores and sends. Key and swap sign-ins set none. | Whether a licensed reader sees everything depends on how they signed in. |
| b | The cookie is a second identity the app does not control. Signing out of the older shared sign-in makes no server call, so its cookie can remain. | The server can still treat a signed-out device as signed in. |
| c | Lists can load before the saved sign-in is found, and are not dropped after a sign-in if the reader type was not remembered. | Short list all session. |
| d | Four places read `app_status`, each with its own follow-up: `loadAppStatus` (finished off by `settleLaunchContentScope`), `refreshContentScope`, `askContentScopeAfterSignOut`, `pollSavingStatus`. The last stores the word without acting on it. | The source of the repeated faults. |
| e | Sheet music, downloads and audio use plain URLs, so they too relied on the cookie. | Sending the header on `/api` only would break them for licensed readers. |
| f | Media downloads do not check the HTTP status. | An error page can be saved as a song's file, or replace a good saved file. |
| g | Home and Songbooks on iPhone, iPad and Mac do not listen for a change of reader. | The earlier reader's Song of the Day and book list stay. |

## 4. Cases

"Word" is the remembered reader type. "Saved" is saved songs, saved files and recently viewed.
"List" is the song list in memory, its stored copy and Spotlight.

| Case | Asked as | Word | Saved | List |
|---|---|---|---|---|
| Launch, own sign-in, online | that person, from the first request | acted on | kept unless it changed to `public-domain` or back | loaded once, full |
| Launch, older shared sign-in or automatic key | songs wait until the swap or key step ends | first status answer not acted on; the second is | as above | loaded once |
| Launch, nothing saved | nobody | acted on | emptied if the word was `licensed` or unknown and is now `public-domain` | loaded once |
| Launch, saved sign-in no longer accepted | that person, then nobody | sign-out rule | emptied if licensed | dropped, fetched again |
| Launch, saved sign-in cannot be read (own, older shared or automatic key) | nobody | **not acted on** | kept | signed-out list; replaced after a sign-in |
| Launch, automatic key not checked just now (503, 429, timeout, offline, switch not read) | nobody | **not acted on** | kept | signed-out list |
| Following a church's live service | current person; `app_status` carries no room token | about the person only; `licensed` on an answer to a request with the room token is ignored | kept, on coming to the front and at sign-out | unchanged |
| Launch offline, signed in or out | no answer | unchanged | kept and readable | stored copy |
| Connection returns, status never read | current person | acted on | by the word | fetched when asked for |
| Sign-in by hand | new person | acted on | by the word | dropped, fetched again |
| Request in flight when the sign-in changes | asked again as the new person | status answer dropped | unchanged | never mixed |
| Licence gained or lost while open | current person | acted on at the next status read (at most every five minutes, on coming to the front) | emptied on change | fetched again |
| Licence gained, no status read, then sign-out | n/a | `licensed` seen on any answer counts | emptied (#2603, 1) | dropped |
| Sign-out, licensed | nobody | forgotten, asked once, 5 second limit | emptied at once | dropped, fetched again |
| Sign-out, word `public-domain`, never heard `licensed` | nobody | kept (D-252) | **kept** | dropped, fetched again |
| Sign-out, word unknown | nobody | asked once, 5 second limit (#2603, 2) | emptied only if `public-domain` | dropped, fetched again |
| That question times out | nobody | stays unknown | kept; the next `public-domain` answer empties it | fetched |
| Signs in again before that answer | n/a | late answer dropped (#2603, 3) | unchanged | by the new sign-in |
| Songbook download running at sign-out | stops | n/a | nothing more written (#2603, 4) | n/a |
| Rule off (no word) | current person | unchanged | kept | dropped on sign-in or sign-out only |

Unchanged on purpose: going from `public-domain` to `licensed` also empties saved songs (rule 57; the
website does the same).

## 5. Build steps

Write the failing tests of each step first and see them fail. Commit per step. Run Swift tests only with
`bash appApple/Scripts/swift-test-isolated.sh` (rule 60). Tests use in-memory token stores. New code goes
in new files where a file is near the limit in `Scripts/loc-budget.sh`.
`K` = `appApple/Packages/iHymnsKit/Sources`.

### Step 1. Every request says who is asking (`K/IHAPI`)

Tests first:
- `songs_index`, `song_detail`, `songbooks`, `search`, `search_num`, `song_links`, `related_songs`,
  `song_of_the_day`, `work`, `musician`, `live_follow_join`, `live_follow_poll`, `service_join`,
  `service_poll` and `song_request` carry the header when there is a sign-in, and none when there is not.
- The sign-in requests and `analytics_ingest` never carry it.
- No request uses cookie handling.
- A read in flight when the sign-in changes is asked again and returns the second answer.

Build:
- `Endpoint.optionalAuth` defaults to `true`. Set it to `false` on `auth_login`,
  `auth_email_login_request`, `auth_email_login_verify` (both), `auth_register`, `auth_forgot_password`,
  `auth_device_code_request`, `auth_device_code_poll`, `auth_enrol_key_redeem`, `analytics_ingest`.
- `makeURLRequest`: `httpShouldHandleCookies = false` always (today only with a presence token).
- `performIdempotentGET`: for an optional sign-in with no `signedInAs` given, take `currentSignIn()` for
  each attempt. If it differs when the answer arrives, ask again. Requests that need a sign-in keep
  today's behaviour.
- `RedirectCookieGuard` also removes `Authorization` when the host changes.
- Note `licensed` from the `X-iHymns-Content-Scope` answer header when the request carried a sign-in;
  `takeHeardLicensed()` reads and resets it. Ignore every other value.
- Update tests that expect no header where a token is set (`ViewHistoryAPITests`,
  `FavoritesAndAuthAPITests`, `SetlistsAPITests`); read each one first.

### Step 2. Media says who is asking

Tests first: a media fetch to the site's host carries the header; one to another host does not; a 403 or
404 throws and leaves the saved file unchanged; 304 is "not modified"; a saved file on the device is read
without a request; the audio cookie is made only for the site's host and only when signed in.

Build:
- `APIClient+Media.swift`: one fetch function (header on the site's own host only, content-scope header,
  no cookies, optional `If-None-Match`, throws on a bad status or if the sign-in changed).
- Use it, through `AppRootViewModel+Media.swift`, in place of the five `URLSession.shared` uses:
  `SheetMusicViewModel`, `MediaDownloadViewModel`, `SongDetailViewModel`, `SongbookBulkSaveViewModel`,
  `MediaCacheRevalidator`. Keep their injectable fetchers.
- Audio streams from a URL, so give `AVURLAsset` one `ihymns_auth` cookie with the public option
  `AVURLAssetHTTPCookiesKey`, limited to the site's host and `/song-media/`. It is made in memory for that
  asset and never stored. `song-media.php` accepts it.
- `makeLive`: remove any `ihymns_auth` cookie an earlier version left in `HTTPCookieStorage.shared`.

### Step 3. Find the sign-in first, then ask

Tests first:
- Own sign-in: no `app_status` before the saved sign-in is in use; the first `songs_index` carries it,
  even if a screen asks before the lookup starts; one `songs_index` and one `app_status` in all.
- Songs are released before a slow `auth_me` answers.
- Older shared sign-in and automatic key: songs wait, then carry the new sign-in.
- Nothing saved: one `app_status`, no wait for it.
- Unreadable store: songs load signed out; saved songs and word unchanged.
- A saved song opens offline.

Build:
- `APIClient` gets a gate: closed only if built with `holdsSongsUntilSignInIsKnown: true` (default
  `false`), opened by `markSignInKnown()`. Requests with an optional sign-in wait for it. `app_status`
  does not (`Endpoint.waitsForSignIn: false`). Requests that need a sign-in do not.
- `SessionController+Launch`: `restoreFromStorage` takes a question ("is device sign-in on?") instead of a
  value, and asks only when there is no own sign-in but there is a key or a shared sign-in. If somebody
  signed in by hand meanwhile, stop. Keep the `Bool` version for existing tests. Order, "signed out here",
  and every custody rule of rule 56 stay as they are.
- Open the gate right after the sign-in is put in use in `restoreOwnToken` and `enterLegacyMode`, and
  always when the lookup ends, including when it throws.
- `restoreSessionIfNeeded()` keeps one shared task, so a second caller waits for the same work.
  `makeLive` builds the client with the gate and starts that task itself. Otherwise a Siri request with no
  window open would wait for ever.

### Step 4. One status reader, one clearing rule

Tests first: each row of section 4 not yet covered, in `AppRootViewModelLaunchScopeTests` and
`AppRootViewModelContentScopeTests`. At least: list loaded signed out, then sign-in with a failed status
read, gives the full list; late signed-out answer after a new sign-in is ignored; sign-out finishes within
the limit when the site does not answer; `licensed` seen only on an answer header empties at sign-out;
`public-domain` on an answer header empties nothing; the five-minute status read acts on the word.

Build:
- `loadAppStatus(quick:)` is the only reader. It notes who is asking, reads, and drops the answer if that
  changed. It stores the status (without the word if the app does not know who is signed in), the CAPTCHA
  settings and the device sign-in switch, then calls `applyContentScope`. A failed read changes nothing.
  `quick` means one attempt with a 5 second limit.
- `knowsWhoIsSignedIn`: true after a lookup that worked, a sign-in, or a sign-out.
- **Delete** `settleLaunchContentScope`, `refreshContentScope`, `askContentScopeAfterSignOut`, the
  `hasFinishedSessionRestore` test inside `loadAppStatus`, and the separate read in `pollSavingStatus`.
  Their callers use `loadAppStatus`. After a sign-in, still post `.signedIn` if the read worked.
- `noteReader()`: remembers the sign-in that memory belongs to. If it changed, drop the list, raise an
  observable counter `readerChange`, and refetch if the list was wanted. Call it after the launch lookup
  (the first call only remembers) and after each sign-in, before the status read. Sign-out updates both.
- `clearContentScopeAtSignOut`: licensed = word `licensed` or `takeHeardLicensed()`. Licensed: empty
  everything. Otherwise: empty the list only. Keep the word only if it is `public-domain` and the person
  was not licensed. If no word is left, `await loadAppStatus(quick: true)`. Drop its `memory` argument;
  tests set `contentScopeMemory`.
- `applyContentScope`: refetch only if a screen had asked, and do not wait for the list, so sign-out does
  not wait for it either.
- `forgetStoredSongList` also empties `URLCache.shared`.
- When the connection returns and no status was ever read, call `loadAppStatus()`.

### Step 5. Screens and downloads

Tests first: Home and Songbooks reload after `readerChange`, and do not load twice at a signed-in launch;
a songbook download stops at sign-out and writes nothing afterwards.

Build: `HomeView` and `SongbooksView` reset and reload on `readerChange`. `SongbookBulkSaveViewModel` and
`cacheAllMedia` note `syncMonitor.sessionNumber` at the start and stop before any write if it changed.

### Step 6. Guards and records

- `tests/test-apple-content-scope.js`: replace the checks tied to the deleted functions. From the tree:
  `apiClient.appStatus(` is called in one place; `applyContentScope(` only from `loadAppStatus`;
  `optionalAuth: false` only on the actions listed in step 1; no `URLSession.shared.data` in `IHFeatures`;
  `makeLive` uses the gate and starts the lookup. Break each one and see it fail.
- Update `tests/test-apple-view-history.js` and `tests/test-apple-device-signin-contract.js` for the new
  default. Run every `tests/test-apple-*.js`.
- Rule 57 in `.claude/CLAUDE.md`: add the rule in section 1 in one sentence. `CHANGELOG.md`,
  `appApple/WHATS-NEW.md` (people who sign in see their full song list straight away), and issues #2607
  and #2603.

## 6. Limits and risks

- Reordering the launch touches sign-in. Existing `SessionController` tests must pass unchanged, apart
  from calls that use the new question form.
- `savedSignInSecondReadFails` expects a status from the first read. With an own sign-in there is now one
  read, so a failed one leaves no status. Change that expectation; saved songs and word stay as tested.
- Not checkable by package tests: audio with the supplied cookie, and the header reaching
  `song-media.php` on the real host. Check both on a device against the alpha site, signed in as a
  licensed reader, before TestFlight. Also check that a signed-out device gets the short list.
- A store build sends the public-domain header; a Debug build does not. Check a Release build too.

## 7. Questions for the owner

None. D-252, D-257 and D-261 settle every choice here.

## 8. Nothing is saved while an unlicensed person follows a service (D-264)

**State:** built (steps A to C) and checked by Opus: clean. Device checks under "Limits" are still to do.
Small points tidied afterwards: a song the account may not have says so; the TV keeps a room song out of
"recently shown" even if the service ends while it loads; files left out on joining a service are reported.

### The rule

> **While the app holds a service's room key (the presence token), and for any song fetched with it, nothing
> is written to the device unless the person's own reader type is `licensed`. Nothing is deleted either.**

- "Own reader type" is `appStatus?.contentScope`, or else the remembered word. `app_status` never carries the
  room key, so it describes the person. No word counts as not licensed. A store build always has a word once
  the status has been read; only a Debug build on a site with the rule off is stricter than it needs to be.
- Ask the API client whether it holds the key, not `liveState`: the TV's follower engine does not change
  `liveState`.
- It also covers a song still on screen after the service ends. Saving then fetches it again as the person.
- It covers public-domain songs during the service too. That is what D-264 says, and it is one rule to explain.

### Every place that keeps something

| Place | Today, while following | After |
|---|---|---|
| Save for Offline, Save All | saves the room's copy | refused, with a message |
| Files of saved songs, and their refresh | `fetchMedia` sends no room key, so only files the person may have | not written, not refreshed |
| Recently viewed, Your Activity, the account's view history | title added | not added |
| Stored song list and Spotlight | `songs_index` carries the room key, so a list loaded in a service is the room's | asked for without the key: always the person's own list |
| The system's web cache (`URLCache.shared`) | can keep `song_detail` answers, words included, on disk | room answers use a session with no cache |
| TV "recently shown" (song ids only) | added | not added |
| Top Shelf, Siri song names | built from the song list | safe once the list is the person's own |
| Favourites and set lists from the account | asked for with the room key, so hidden titles could come back and be kept | asked for without it |
| Watch, widgets, Live Activity, Handoff | no words from a followed service; Handoff is a web address only | no change |
| "Share" copy of a file (temporary folder) | only files the person may have | no change |

Tapping the heart or adding to a set list still works: it keeps a title and number the person chose, not words
or files, and D-264 does not name it.

### Build steps

Failing tests first, one commit per step. Swift tests run only when the coordinator says so, and only with
`bash appApple/Scripts/swift-test-isolated.sh` (rule 60). Files near 400 lines (`AppRootViewModel`,
`SongDetailView`, `SongDetailViewModel`, `APIClient`): put new code in new files.

**Step A. The room key goes only on reads that are shown and not kept (`IHAPI`).**

Tests: with a room key held, `song_detail`, `search`, `search_num`, `song_links`, `related_songs`, `work`,
`musician`, `service_poll` and `live_follow_poll` carry it; `songs_index`, `song_of_the_day`, `songbooks`,
`favorites`, `user_setlists`, `setlist_get` and `app_status` do not. A `song_detail` answer fetched with the key
is not in the session's `URLCache`; one fetched without it is treated as today. `songDetailAnswer` says
`fromRoom` when the key was held at the start, and when it was set or cleared while the request ran.

Build:
- `Endpoint.sendsRoomToken` defaults to `false`; set `true` on the nine actions above only. Correct the
  comments in `Endpoint` and `makeURLRequest`. Update tests that expect the cookie elsewhere; read each first.
- `performOnce`: a request with the `Cookie` header uses `roomSession`, made once from `session.configuration`
  with `urlCache = nil` (this keeps the tests' pretend site). Everything else keeps `session`.
- `APIClient+Room.swift`: `isInRoom`; a counter raised by `updateServicePresenceToken`; and
  `songDetailAnswer(id:)` returning the song and `fromRoom`. `songDetail(id:)` calls it.

**Step B. One question, asked before every write (`IHFeatures`).**

Tests (new `AppRootViewModelRoomSavingTests`, pretend site as in `AppRootViewModelRoomAndUnknownTests`).
Following, word `public-domain` or none:
1. opening a song adds nothing to recently viewed or Your Activity and sends no `song_view`;
2. Save for Offline writes no song and no file, the button stays "Save for Offline", a message is set;
3. Save All writes nothing and says why; joining halfway through stops it, and songs saved before that stay;
4. a saved song's file is not refreshed;
5. a list loaded during the service is the person's own, in memory, in the store and in Spotlight;
6. songs, files and recently viewed from before are unchanged after joining, during, and after leaving;
7. a saved song can still be opened and can still be removed;
8. TV "recently shown" gets nothing;
9. leave, then save the song still on screen: the site is asked again without the key; a refusal saves nothing
   and sets a message, an answer saves that answer and not the room's;
10. the service ends while a song is loading: it is not recorded.

Following, word `licensed`: 1 to 4 and 8 work as they do today. Not following: every existing test passes unchanged.

Build:
- `AppRootViewModel+RoomSaving.swift`: `mayKeepSongs(fromRoom: Bool = false) async -> Bool`, the rule above, and
  the one message: "Songs can't be saved on this device while you follow a service. Songs you saved earlier
  are still here."
- `saveSongForOffline(_:fromRoom:)` and `cacheMediaForOffline` throw when it says no. These are the only doors
  to the store for songs and files.
- `SongDetailViewModel`: keep `fromRoom` with the loaded song. Ask before both `recordRecentlyViewed` calls and
  before `MediaCacheRevalidator.revalidate`. Move `toggleOfflineSave` to `SongDetailViewModel+OfflineSave.swift`:
  removing always works; set `isSavedOffline = true` only after the save succeeded (today a failed save also
  shows as saved); if the song is from the room and the room is left, fetch again first; otherwise set
  `saveProblem`. Show it with one alert modifier in a new file.
- `SongbookBulkSaveViewModel`: ask before the first song and before each write; new phase `.blocked`, shown with
  the message and how many were saved.
- `cacheAllMedia`: ask before each download, so nothing is fetched for nothing.
- `TVHomeViewModel.recordProjected`: ask first (its caller starts a task).

**Step C. Guards and records.**

- `tests/test-apple-content-scope.js`, from the tree: `sendsRoomToken: true` only on the nine actions;
  `offlineStore.saveSongForOffline(` and `offlineStore.cacheMedia(` each called in one place, after the
  question; every `recordRecentlyViewed(` and `recordProjected(` call follows it; `roomSession` has no cache.
  Break each and see it fail. Run every `tests/test-apple-*.js` and `Scripts/loc-budget.sh`.
- Rule 57 in `.claude/CLAUDE.md` (one sentence), `CHANGELOG.md`, `appApple/WHATS-NEW.md`, and #2607.

### Limits

- On a device, before TestFlight: follow a licensed service on alpha with an unlicensed account, try every
  save, leave, switch to flight mode, and check that no song from the service opens.
- While following, browsing shows the person's own song list. Songs the service puts on screen, and search
  results, still come from the room.

### Questions for the owner

None. D-264 settles the behaviour; favourites and set lists are this plan's reading of it.
