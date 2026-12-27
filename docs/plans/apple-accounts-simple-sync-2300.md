# Apple app: one simple rule set for account sync (#2300, decision D-060)

Written 2026-12-26 by an Opus planning agent from the real code. Status: **design, not built.**
Tiers: Sonnet (medium effort) builds each step; Opus (high) reviews; Codex gives the second-tool review.

**Covers:** favourites and set lists in the Apple app: saving, sending, reading, signing in and out.
**Does not cover:** the five display settings (`ProfileSync*`, which keep their own notebook), sign-in itself
(rule #56), the website, or live services.

## 1. The idea

**Every saved item carries two facts beside it: who it belongs to, and whether the account has it yet.**
Both live in the same database row as the item, and change in the same all-or-nothing database write (a
"transaction"). The screen shows only the rows of the account that is open.

There is no list of past changes to replay. The app sends what each item *is now*, one request at a time. The
account decides every clash and the device follows its answer.

### What the design guarantees

1. An item is shown to, counted for and sent to its own account only.
2. An edit is on disk before any request is made, and stays marked until the account confirms *that* edit.
3. An answer from the account is applied only while the sign-in that asked is still the open one.
4. An unsent edit is never overwritten by a read.
5. When two versions of a set list clash, the one not chosen is kept where the person can find it.
6. Items made without an account join an account only when the person presses "Add to My Account".

## 2. What is stored

All in the app's existing database (`OfflineStore`, GRDB), added by one new migration, v9.

### 2.1 Item rows: `saved_favorite` and `saved_setlist`

| Fact | Meaning |
|---|---|
| `owner` | `device`, or an account number. First half of the row's key |
| item id | Song id, or set-list id. Second half of the key |
| content | Favourite: tags and the other saved fields. Set list: the whole list, including fields this app version does not know |
| `isRemoved` | The person removed it here, and the account has not confirmed that yet |
| `changeId` | A random id written by every edit. **Empty means the account has this version** |
| `editedAt` | When the last edit was made here (used only to tell the server how old the edit is) |
| `accountUpdatedAt` | Set lists only: the account's own "last changed" text that this copy is based on. Empty = never confirmed |

"Marked" below means `changeId` is not empty. A row with `owner = device` is never sent.

### 2.2 The one "who owns what is on this device" record: `account_on_device`

| Fact | Meaning |
|---|---|
| account number | Whose rows these are |
| sign-in mark | A SHA-256 fingerprint of the sign-in token, never the token (`TokenFingerprint`, already in `IHAuth`) |
| `openId` | A new random id each time the account is opened here |
| `closedAt` | Empty while open. **At most one account is open**, enforced by a unique index |

### 2.3 The only three states

| State | When | What the person sees |
|---|---|---|
| **No account** | Signed out | The existing signed-out screens |
| **Connecting** | Signed in, but the account number is not known yet (first launch offline) | "Connecting to your account"; nothing can be edited or sent |
| **Open** | The account number is known | Their items, editable online or offline |

Hand sign-in, automatic sign-in and the shared-sign-in swap all return the account number with the token. An
offline launch recognises the account by its sign-in mark. So "Connecting" is rare, and leaves as soon as `auth_me`
answers.

## 3. The rules

**R1. Every edit is one transaction.** It is a small function applied to the *stored* row (not to a copy held by a
screen), so quick edits in a row all land. It sets a new `changeId` and `editedAt`.

**R2. One way to the screen.** After each transaction the store returns a complete snapshot (favourites, set lists,
number unsent, number held only on this device) with a rising number. One function, `show(snapshot)`, sets the
on-screen lists and ignores an older number.

**R3. One worker, one request at a time.** It sends each marked item, then reads the account's full lists, then
stops. It is started by an edit, a launch, returning to the front, pull to refresh, Try again, and the connection
coming back. Starting it while it runs means "go round once more".

**R4. Set lists go one per request, always as a merge.**

- `mode: merge`, never `replace`. A merge never removes a list merely because it was not mentioned.
- `deleted` is always present: `[]`, or the one id being removed.
- `since` is always present: this row's `accountUpdatedAt`, or the fixed date `2000-01-01 00:00:00` if the account
  has never confirmed it. The server's clash protection is therefore always on, and no device-wide sync time is kept.
- `ageSeconds` is now minus `editedAt`, never below 0.

**R5. Favourites:** additions go in groups of at most 500 (the server's limit); removals go one by one through
`favorites_remove`.

**R6. Clearing a mark needs all of these**, checked in one transaction:

1. the account's `openId` is the one that made the request;
2. the answer is a real save: not `readOnly`, not `truncated`, not an error;
3. the answer shows the change was taken (item present, or removed item absent);
4. `changeId` is still the one that was sent.

If only point 4 fails, a newer edit exists: the row stays marked and goes again. Its `accountUpdatedAt` moves forward
only if the account's copy equals what was sent.

**R7. A full read changes unmarked rows only.** It replaces, adds and removes those to match the account. Marked rows
are not touched.

**R8. The account decides clashes.** The server's rule stays as decided in D-036: the newest change wins, by the
server's clock.

| The account's answer | What the device does |
|---|---|
| Saved, or `resolution: device` | Clear the mark (R6) |
| `resolution: account` | Take the account's copy. This device's version is in **Earlier versions** for 30 days |
| A clash with no `resolution` (older server) | Take the account's copy and keep this device's version as a new list, "<name> (from this device)", in one transaction |
| The list was deleted elsewhere, edited here | Keep the edited version as a new list with a new id and remove the old row, in one transaction |

R6 point 4 applies here too: an edit made while the answer was on its way is never replaced by it. It stays marked and
is sent again.

**R9. The ask is a button, not a state.** While the question is open nothing is held and nothing is waiting on it,
because device-only rows are separate from the account's rows. Closing it is the same as "Keep Only on This Device".

**R10. A pause is not a save.** `readOnly: true` and the 409 `account_writes_off_here` both mean "paused": marks stay,
reading goes on, and the worker sends again when saving is allowed.

## 4. What happens, action by action

| The person... | Outcome |
|---|---|
| signs in (same person as last time) | Their items reappear at once, unsent edits are sent, then the account's lists are read |
| signs in (a different person) | They see their own account only; the earlier account's confirmed items are removed from the device, and its unsent ones are held out of sight for 30 days (decision A) |
| signs in by hand, with items made without an account | The existing question appears once: "Add to My Account" or "Keep Only on This Device" |
| chooses Add | The items move to the account as unsent and are sent; one the account already has is not duplicated |
| chooses Keep, or closes the question | Nothing changes; the Account screen shows "N items only on this device" with an Add button for later |
| is signed in automatically at launch | No question; only the "N items only on this device" row |
| signs out | Unsent edits are sent first; if any remain, the app asks; then that account's items are removed from the device |
| signs out and picks "Sign out anyway" | The unsent edits are discarded, as the question says |
| finds their sign-in has expired | Items are hidden but kept, and return when the same person signs in |
| edits offline, then reconnects | Each edited item is sent once, in its final form; the status line counts down to "All saved" |
| adds then removes the same heart offline | Only the final choice is sent |
| edits one set list on two devices | The newest change wins; the other version is in Earlier versions for 30 days |
| changes one favourite on two devices | The last choice to reach the account stands |
| deletes a set list elsewhere, untouched here | It disappears here at the next read; it is in Recently deleted for 30 days |
| deletes a set list elsewhere, edited here | The edited version stays as a new set list |
| deletes a set list here, edited elsewhere | It is deleted; the last version is in Recently deleted for 30 days |
| deletes a set list, then taps Undo within 10 seconds | Nothing was sent and the list is back |
| uses the app while saving is paused | Everything works; edits stay on the device and are sent when saving resumes |
| has more than 500 favourites | They go in groups of 500 and a mark clears only for items the account returned |
| has more than 500 set lists | No limit applies; they go one at a time |
| has a set list over the server's size limit (200 songs) | It stays on the device, marked "Not saved", with the reason; the others still go |
| deletes their account | That account's rows and record are removed from the device |

## 5. Server and website

**Server changes needed: none.** Checked in `user_setlists_sync`, `favorites_sync`, `favorites_remove` and
`includes/setlist_versions.php`: merge mode, per-request `since`, `ageSeconds`, `deleted`, `tombstones`, `conflicts`
and `readOnly` all exist.

**One small server improvement, now built and tested against a real MariaDB (second-tool review round 1, commit d10699fb; test: tests/php/test-setlist-versions-core.php section 6):** send `resolution: account` only when the
refused copy really was stored in Earlier versions. Without it, leave `resolution` out, and R8 makes the device keep
its own copy.

**The website already works on most of these ideas** (`account-data-owner.js`, `merge-ask.js`, `unsent-edits.js`,
`sign-out-guard.js`): one recorded owner, current state plus an "unsent" mark instead of a list of changes, the same
question and wording, the same newest-wins rule, and the same sign-out question.

| Reused as is | Different on Apple, and why |
|---|---|
| Question wording and choices; closing means keep | The owner is on each row, because Apple has a database |
| Newest change wins, decided by the server | One list per request with its own `since`; the site sends all lists with one shared time |
| Send, count, ask, clear at sign-out | A hidden 30-day hold of unsent items (decision A) |

No website change is part of this plan.

## 6. Swift code: delete and keep

Paths are under `appApple/Packages/iHymnsKit/Sources/`.

### Delete

| File | What goes |
|---|---|
| `IHFeatures/AppRootViewModel+MergeAsk.swift` | The whole file; a much smaller ask replaces it |
| `IHFeatures/MergeAskStores.swift` | The whole file (owner note, pending-ask notes, set-aside box) |
| `IHFeatures/AppRootViewModel+SetlistSend.swift` | The whole file |
| `IHFeatures/SetlistSyncStateStore.swift`, `SetlistEditStampStore.swift` | Both files; now columns on the row |
| `IHFeatures/SyncStatusMonitor.swift` | Every ask, owner, hold, per-item change-number and send-chain property, and `MergeAskRules.mustAsk` |
| `IHFeatures/AppRootViewModel+Favorites.swift` | Queueing, flushing, re-sending and refresh internals |
| `IHFeatures/AppRootViewModel+Setlists.swift` | `persistAndSync`, `flushPendingSetlistOps`, refresh internals |
| `IHFeatures/AppRootViewModel+SyncStatus.swift` | `sendsAreHeld`, `resolveUnknownOwner` |
| `IHPersistence` | `PendingFavoriteOp`, `PendingSetlistOp` and their functions. The old tables go only in S10 |

### Keep

| Code | Note |
|---|---|
| `isFavorite`, `toggleFavorite`, `createSetlist`, rename, add, move, share | Same names and signatures, so screens do not change |
| Each request tied to the sign-in it started with (commit `ee4cecad`) | A second, separate protection beneath `openId` |
| `MergeQuestion` and the wording in `MergeAskRules` | Counts now come from the snapshot |
| `SyncStatusRules`, `SyncStatusViews`, last-saved time, refusal reasons | The count is simply the number of marked rows, plus unsent settings |
| `AppRootViewModel+SignOutCheck.swift` | Simplified: one count, one unreadable case |
| `AppRootViewModel+SetlistUndo.swift`, `+SetlistSafety.swift` | Go through the worker. Use This Version first requires that list to have no mark (rule #62) |
| `ProfileSync*`, `SessionController*` | Unchanged |
| `syncMonitor.sessionNumber` | Stays only for non-item requests (profile, history, settings, content scope, the sign-in check). Saved items use `openId` instead |

### New (each file well under the 400-line limit)

| File | Job |
|---|---|
| `IHPersistence/SavedItems.swift` | Row and snapshot types |
| `IHPersistence/OfflineStore+SavedItems.swift` | Edit, read, move-to-account and count transactions |
| `IHPersistence/OfflineStore+AccountOnDevice.swift` | Open, close, 30-day expiry |
| `IHPersistence/OfflineStore+ApplyAnswer.swift` | The only function that applies an account answer (R6 to R8) |
| `IHFeatures/AccountSyncWorker.swift` | The one worker (R3) |
| `IHFeatures/AppRootViewModel+SavedItems.swift` | `show(snapshot)`, the ask, Add to My Account |

## 7. Upgrade from the current build

The app is in internal testing only, but nothing saved may be lost.

1. Migration v9 creates the new tables and copies, never moves, the old rows.
2. Rows with a recorded owner go to that account. An entry in an old queue becomes a mark; a queued delete becomes a
   marked `isRemoved` row. Saved edit times become `editedAt`.
3. Rows with no recorded owner or an unanswered question become `device` rows. The app never guesses an owner.
   **Applied from principles, not an owner decision (2026-12-26):** the old single set-aside box records no owner, so
   the copy cannot tell whose items are in it. By the rule "never lose the only good copy; when unsure, keep it", those
   items stay as plain `device` rows and nothing is lost. This only affects internal test devices, because Apple accounts
   sync was never released. The 30-day owner-only hold of D-061 applies to items that the NEW code holds (a different
   person signs in while the earlier account still has unsent changes), not to this old box.
4. The owner and set-aside notes are in `UserDefaults`, which a database migration should not read. The app reads them
   once before opening the store and passes them in as a plain value, so the migration can be tested.
5. The old tables and notes are removed in a later migration (S10), only after a check that every old row has a new one.

## 8. Build steps

Each step is one Sonnet task at medium effort, with its own commit on the working branch. S1 to S5 add code beside the
old code, so the app keeps working. S6 to S8 are the switch and are not released separately.

Every test listed is **mutation-proven**: make the named change, watch the test fail, put it back. Swift tests run
only through `bash appApple/Scripts/swift-test-isolated.sh`.

| Step | Build | Tests, and the change that must turn each red |
|---|---|---|
| **S1** Store | v9 tables, copy of old rows, edit and snapshot transactions, `move to account` | 20 quick edits all land (edit a passed-in copy); rows of another owner never appear (drop the owner filter); every old row arrives (skip queued deletes) |
| **S2** Requests | `readOnly` on `SetlistSyncResult`; one builder for a single set-list send | `readOnly` decoded (drop the field); always merge, `since` and `deleted` always present (use `replace`; allow nil `since`) |
| **S3** Account record | Open, close, sign-in mark, `openId`; the "Connecting" state | Only one open account (drop the index); offline launch opens the right account (ignore the mark); unknown account allows no edits (allow them) |
| **S4** Worker: favourites | Worker loop, groups of 500, removals, `apply` for favourites | Edit during a send stays marked (drop the `changeId` check); late answer ignored (drop the `openId` check); 501 items all confirmed (treat `truncated` as saved); paused answer keeps marks (ignore `readOnly`) |
| **S5** Worker: set lists | Per-list sends; every row of the R8 table | One test per R8 row (swap the outcomes); an edit made during a clash survives (skip point 4); one over-size list does not stop the rest (stop on first refusal) |
| **S6** Switch over | Edit functions and lists use the store and worker; `show(snapshot)` | Older snapshot ignored (drop the number check); offline edits survive a restart; existing favourites and set-list screen tests pass |
| **S7** The ask | Question after a hand sign-in; "N items only on this device" row | Closing sends nothing (treat close as Add); automatic sign-in never asks (ask always); Add does not duplicate (drop the "already there" check) |
| **S8** Leaving | Sign-out, expired sign-in, different person, 30-day expiry, account deletion; the owner-only 30-day hold applies to items the new code holds | Unsent edits always asked about (skip the count); unreadable count asks (treat as 0); held rows never counted or shown to another account (count all owners); day 31 removes them (drop expiry) |
| **S9** Around it | Undo, duplicate, Earlier versions, Recently deleted, status line, widgets or other readers of the old lists | Undo sends nothing; Use This Version refuses while the list is marked (drop the check); the status count equals marked rows |
| **S10** Clean up | Delete section 6's list; remove old tables and notes after the check; rewrite the guards below | Guards' own self-tests; the removal is skipped if any old row has no new one |
| **S11** Finish | Optional server improvement; `CLAUDE.md` rules #54, #56, #62; `CHANGELOG.md`, `WHATS-NEW.md`, help, `docs/HANDOFF.md`, #2300; privacy page if decision A is approved | `test-setlist-versions-core.php` for the server change; `test-privacy-page-promises.php` for any new promise |

S9's builder must first list every reader of the old tables by searching the tree. That list was not made here.

### Guards (Node, read the Swift source, list built from the tree)

| Guard | Now checks |
|---|---|
| `tests/test-apple-sync-status.js` (rewrite) | No queue types, set-aside or change-number names remain; only `OfflineStore+*` writes the item tables; every query on them names an owner; one place applies answers; wording, hint and Larger Text checks stay |
| `tests/test-apple-setlist-protocol.js` (rewrite) | One call site for set-list sync; always merge; `since` and `deleted` never nil |
| `tests/test-apple-sign-out-guard.js` (update) | Every table with a `changeId` column is counted; unreadable means ask |
| `tests/test-apple-setlist-safety.js` (update) | Same promises, new function names |

`AccountRequestSignInTests` and `AccountRequestHarness` stay. The other account and sync Swift tests are replaced by
the tests above: carry over each promise that still applies, and list any dropped one with its reason in the commit.

### Checks after S10

1. Isolated Swift tests, all Node Apple guards, `Scripts/loc-budget.sh`, and builds for iPhone and iPad, Mac, Apple TV,
   Apple Watch and Apple Vision.
2. One Opus review (high effort) of the whole new part against sections 1 to 4, not of the difference alone. Fix
   serious findings, then re-check only the fixes.
3. Codex review of the files named in section 6, "New", plus the four edited view-model files. At most 3 rounds (A6.5).
   Smaller findings become issues.
4. By hand, against the alpha site: two devices editing one list; airplane mode; pause saving; a sign-in that expires;
   VoiceOver on the question and the status line.

**Stop rule for the build:** if a fix needs a new stored fact or a fourth state, stop and return to this design.

## 9. Risks and what was not checked

| Risk | Effect, and what limits it |
|---|---|
| Server times are whole seconds | Two devices saving one list in the same second may not be seen as a clash |
| An answer is lost, then the list is edited again | The server may see the device's own earlier save as the other side of a clash. The newest edit normally wins; the other copy is in Earlier versions |
| A wrong device clock | Changes only `ageSeconds` and the 30-day expiry; an edit "from the future" counts as made now |
| Many unsent lists | One request each, and each answer holds all lists: slower after a long time offline |
| A favourite for a song the account does not know | Stays marked and is shown as waiting; it is not sent in a tight loop |
| Two windows on Mac or iPad | Safe if they share one store and worker; S6 must confirm that they do |
| The database cannot be opened | Existing behaviour is unchanged; not improved here |

**Not checked:** nothing was built or run (no Swift tests, server calls or devices). Also not checked: how long the
server keeps its record of deleted lists, a server without the deleted-lists table (deletes would stay marked), and
the project wiki.

## 10. Decisions for the owner

None of these blocks S1 to S5. D-036 (newest change wins, the other kept) stands and is not reopened.

**A. When someone else signs in, what happens to the earlier account's changes that were never sent?** (Affects S8.)
This arises only if a sign-in expired; signing out normally already sends or asks.

| Option | What it does |
|---|---|
| **A1. Hold them out of sight for 30 days (recommended)** | They return if their owner signs in again, and are removed after 30 days. Nobody else sees them or that they exist |
| A2. Delete them at once | Nothing stays on the device, but the unsent work is gone |
| A3. Show them in a "Recently deleted" list on the device | Easy to recover, but less private on a shared device |

A1 is recommended because it keeps the only copy and keeps it private. It needs one sentence on the privacy page.

**B. Should signing out always ask when something has not been saved to the account?** (Affects S8.) The question
currently depends on the newer account sync being switched on for the site.

| Option | What it does |
|---|---|
| **B1. Always ask (recommended)** | Nobody loses unsent work without being told. One extra question, only when something is unsent |
| B2. Keep it tied to that switch | One question fewer where the switch is off, but no warning there that unsent work will go |
