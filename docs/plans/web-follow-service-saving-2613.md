# Website: nothing is saved while an unlicensed person follows a service (#2613)

**Date:** 2 January 2027. **Decision:** D-266 (same rule as D-264 for the Apple apps).
**Who does what:** plan and check by Opus; build by Sonnet, medium effort; one check at the end.
**State:** built (commits `62618927`..`6181b591`). A later check found the pass opens more than the
right to view copyrighted words (a song's own licence rule, and audio); fixed as section 3 now says.

Words used here: the **room pass** is the cookie `ihymns_sf_presence_token` that the browser holds while it follows
a service (or a Go Live session). The **worker** is `service-worker.js.php`, which keeps the offline copies.

## 1. The rule

> **If the room pass is what opens songs for this person, nothing from that answer is written to the device.
> Joining, following or leaving never deletes anything.**

- The server decides, because only it knows the church's licence and the person's own. It says so on each answer.
- It covers every song during the service, public-domain ones too, as in the app.
- Nothing changes for a person who is licensed in their own right, when the church has no licence, or when neither
  the public-domain rule nor the content lock is on for the site. There the pass opens nothing.

## 2. What is wrong today

1. `app_status` and `auth_me` work out `contentScope` with the room pass included. Joining changes the word to
   `licensed` and leaving changes it back; `content-scope.js` empties every saved song each time.
2. The worker keeps what the room shows. `CACHE_SONG`, `UPDATE_SONG_CACHE`, the older bulk paths and the download
   manager store any good answer; `networkFirstRevalidated`, `networkFirstWithCache` and the page-load branch do not
   look at `no-store` at all.
3. `song-media.php` and `audio-media.php` answer `private, max-age=86400`, so the browser and the worker keep files.
4. `router.js` adds the song to recently viewed and sends `song_view` to the account.

## 3. Design

### The server's answer: `X-iHymns-Keep`

New `includes/room_keep.php`:

- `roomKeepDecide(array $facts): ?string`, pure. No pass: `null` (no header, answer unchanged). Otherwise `'no'` when a
  check failed, or when the church is licensed **and** a rule in force would close songs to the person without the pass:
  - public-domain rule on, and `pdScopeViewerState($userId, null)` is `restricted`; or
  - content lock on, and `accessViewerContext($userId, 'PWA', null)` has neither `bypass` nor the
    `view_copyrighted` ability.

  Also `'no'` (the pass opens more than that right):
  - content lock on, the person's own licences lack `ccli`, and any song has a `require_licence: ccli` rule;
  - `song-media.php`: the entry check or the media-kind check refuses the person without the pass;
  - `audio-media.php`, signing on: the entry check or the level's audio right refuses the person without the pass;
  - `bulk_audio`, content lock on: the level's audio right refuses the person without the pass.

  In every other case `'yes'`.
- `roomKeepSend(?int $userId)`: gathers the facts through `pd_scope.php` and `access_context.php` (no second copy of
  either rule), then sends the header. An error sends `'no'`. For `'no'` it also registers
  `header_register_callback()` to replace `Cache-Control` with `private, no-store` just before the answer leaves, so a
  later `header()` call cannot undo it. Nothing else in the tree uses that callback today.
- `ROOM_BLIND_ACTIONS = ['app_status', 'auth_me', 'song_history']`: answers about the person, or that the page stores.
  For these, `pdScopeRequestPresenceToken()` returns `null` (a flag set through `pdScopeState`, before the first
  scope check in `api.php`), and no `X-iHymns-Keep` is sent. That alone fixes fault 1. The Apple apps never send the
  pass with `app_status`, so nothing changes for them.

Called from `api.php` (where `X-iHymns-Content-Scope` is sent), `index.php`, `song-media.php`, `audio-media.php` and
`og-image.php`, after each has worked out who is signed in. `X-iHymns-Content-Scope` keeps describing the answer.

### The worker obeys it

`swMayKeep(response)`: false only when the header is `no`. It is separate from `swResponseCacheable()`, because a
licensed person may deliberately save a `no-store` page. Asked before **every** store of something fetched.
A refused answer stores nothing, overwrites nothing, deletes nothing and sends no "update available" message.

The page tells the worker nothing; each answer carries its own verdict. That also covers a service that is joined
or ends while a request is running.

### The page asks before offering

New `js/modules/room-saving.js`:

- `noteKeepAnswer(passAtStart, response)`: `apiFetch` calls it for every same-origin answer. It remembers the header
  with the pass that was held when the request started, and ignores the answer if the pass has changed since.
- `mayKeepSongs()`: no pass: true. Pass held: true only if the last answer for that pass was `yes`. Not known yet: false.
- `ROOM_SAVING_MESSAGE`: "Songs can't be saved on this device while you follow a service. Songs you saved earlier are
  still here."

Keep the module free of an import loop with `api-client.js` (it needs only `presence-identity.js`).

### Every place that keeps something

| Place | After |
|---|---|
| Save Offline, songbook and "all songs" downloads, audio, Ready for Worship, "update this song" | refused with the message; the worker refuses too |
| A download already running when the person joins | pauses; songs already saved stay; the person resumes it after |
| Songs, files, pages and the song list kept just by browsing | not written; earlier copies stay |
| The browser's own web cache | `no-store` on room answers |
| Recently viewed, recent songbooks, `song_view` | not added |
| Recently viewed read back from the account | the person's own answer, without the pass |
| Hearts and set lists | still work (they keep a title and number, as in the app) |
| Opening or removing a song saved earlier | still works |

## 4. Build steps

Failing tests first, one commit per step. Run each test with a time limit. Break each new guard once and see it fail.

### Step A. The server

Tests:
- New `tests/php/test-room-keep.php`: the full table for `roomKeepDecide` (pass or none; church licensed or not; each rule
  on or off; person licensed or not; failed check); `roomKeepSend` never throws; each of the five entry files calls it, after
  the person is known; the two rules are called, not copied.
- `tests/php/test-pd-scope-core.php`: with a pass set and the flag on, the pass reads as none; with the flag off, as today.
- `tests/php/test-lock-check-failure.php`: today it expects a follower's `app_status` to say `licensed`. Change that to the
  person's own word, in `auth_me` too. Replace the "follower licence unreadable" case for `app_status` with: the field
  is still sent, because the pass is no longer read. Say why in the test.

Build section 3, "The server's answer". Add the header and the changed `contentScope` text to `api-docs.yaml`.

### Step B. The worker

Tests, new `tests/test-room-saving-worker.js`, loading the real worker the way `test-offline-cache-policy.js` does, with
pretend `caches` and `fetch`:
1. `X-iHymns-Keep: no`: nothing is written by `CACHE_SONG` (both kinds), `UPDATE_SONG_CACHE`, `CACHE_ALL_SONGS` (manager, basic
   and older path), `CACHE_AUDIO_URLS`, media revalidation, the songbook page warm-up, or any branch of the fetch handler;
2. copies that were there before are unchanged, and no update message is sent;
3. `yes` or no header: as today;
4. from the tree: every `.put(` in the worker is preceded by `swMayKeep(` in the same block, or carries a
   `/* room-keep-exempt: reason */` mark (install-time files, moving an old copy to a new name).

In the download tests: a room answer to the list, a batch, or the final re-check writes nothing and deletes nothing. For the
list and a batch the job becomes `paused` with problem `following-service`; resuming it afterwards finishes it.

Build:
- `swMayKeep()` and its calls.
- `swDownloads()`: `fetchManifest` and `fetchBatch` also return `keep`. In `download-core.js`, check it in `tryRequest` straight
  after the reply and **before** the status and scope checks (otherwise joining cancels the job as
  `reading-rights-changed`). In `finishOrRecheck`, a room answer counts as no answer.
- `downloads.js`: text for a job paused this way: "Paused while you follow a service".

### Step C. The page

Tests, new `tests/test-room-saving-page.js`:
1. `mayKeepSongs()`: no pass, `yes`, `no`, not known yet, pass changed while the request ran;
2. every place that posts `CACHE_SONG`, `CACHE_ALL_SONGS`, `CACHE_AUDIO_URLS`, `UPDATE_SONG_CACHE` or `DOWNLOAD_START`
   or `DOWNLOAD_RESUME`, found from the tree, asks first;
3. a song page whose own answer said `no` is not recorded, even if the service ended while it loaded;
4. join then leave, with the app status read after each: no `CLEAR_SONG_CACHES` is sent. A person who really loses their
   licence, or a licensed person who signs out, still clears (the existing `test-content-scope.js` passes unchanged).

Build:
- `room-saving.js`; the call in `apiFetch`; add the file to the worker's list of stored files.
- `router.js`: keep the header from the song page's own answer with that page. Skip `CACHE_SONG`, `recordView`,
  `trackRecentSongbook` (song and songbook pages) and `song_view` when it said `no` or `mayKeepSongs()` is false.
- `offline-ui.js`, `settings.js`, `downloads.js`, `setlist.js` (Ready for Worship) and the update button in `app.js`: ask
  first, show the message, and leave the button as it was. Do not start the "Saving" state.
- `settings.js` `saveSongOffline`: if the song is not in the store after the wait, say "This song could not be saved." (today
  the button just goes back). This is what a person sees who leaves, then tries to save a song still on screen that
  their own account may not have.

### Step D. Records

`CHANGELOG.md`; `WHATS-NEW.md` (one plain bullet); the "Songs you view are also automatically cached" line and the
live-service topic in `includes/pages/help.php`; `help/live-follow.md`; one sentence in rule 57 of `.claude/CLAUDE.md`;
`docs/HANDOFF.md`; #2613 with the commits. Then run `npm test` and the PHP tests, and the one Opus check.

Another piece of work also has changes waiting in `CHANGELOG.md` and `api-docs.yaml`. Commit only your own lines.

## 5. Limits

- Audio kept as plain files under `/data/audio/` is sent by the web server without our code, so it has no header and may still
  be kept by playing it. Those files are open to everyone today, service or not. The download button is still refused.
- A browser whose remembered word became `licensed` only because of a service, before this fix, can clear its saved songs
  once more on its first visit after the update. That memory cannot be told from a real licence.
- Songs already saved from a service before this fix are not hunted down.
- An old worker ignores the new header until the browser updates it, normally on the next visit.
- While following, the song list and search still show what the room may see. They are just not stored.
- Check by hand on alpha with an unlicensed account and a licensed service: join, try every save, play a file, leave, go
  offline. No song from the service opens, and the earlier saved ones do.

## 6. Questions for the owner

None. D-266 and D-264 settle the behaviour. Two readings of them, for the record: saving is refused only where the church's
licence is what opens the songs; and a running download pauses rather than being cancelled.
