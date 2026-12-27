# Apple app: two simpler rules for shared devices (#2300)

Written 2026-12-27 by an Opus planning agent, from the code at `0d6f219b`. Status: **plan, not built.**
Adds to `docs/plans/apple-accounts-simple-sync-2300.md`. Sonnet (medium effort) builds, Haiku does the documents,
Opus (high) reviews, then Codex checks these two rules only.

Two subjects: a set list deleted shortly before sign-out, and display settings when two people share a device.
Paths are under `appApple/Packages/iHymnsKit/Sources/`; `VM` means `IHFeatures/AppRootViewModel`.

## 1. The two rules

**Rule A. A delete is saved when it is tapped. Undo puts the saved row back.**
The ten seconds only delay *sending*. A tapped delete is at once an ordinary unsent change in its owner's rows, so
sign-out counts it, asks about it, keeps it for 30 days and sends it later exactly like any other unsent change.
Nothing about a delete exists only in memory, except the offer to undo it.

**Rule B. The display settings on a device belong to one person at a time, and one function writes them.**
When a different person signs in, one uninterrupted step on the main thread gives the settings to them, before any
settings request. From then on, a settings run may write only through one function, which first checks that the
settings are still that person's and the sign-in is the one the run started with.

| Situation | Why it cannot go wrong under these rules |
|---|---|
| Account state changes while a delete waits | The delete is already in its owner's row; no later step has to save it |
| A kept delete needs sending later | It is a normal marked row, sent the next time its owner signs in |
| The next person has a list with the same id | Rows are keyed by owner, and no list of hidden ids filters the screen |
| A late settings answer for the earlier person | The one write function refuses it, on the same thread that changes the person |
| The earlier person's theme stays on screen | The function that writes a setting also tells the screens to reload |

No new database column or table, and no fourth account state.

## 2. Rule A in detail

**Store** (`IHPersistence/OfflineStore+SavedItems.swift`; move to a new `OfflineStore+SetlistUndo.swift` if it nears
400 lines). Two transactions:

- `removeSetlistForUndo(owner:setlistId:)` does what `.remove` does now and returns the snapshot plus a **receipt**: the
  owner, the row as it was, and the removal's `changeId`. No row to remove means no receipt.
- `restoreSetlist(_ receipt:)` puts the earlier row back, with its earlier `changeId` and `editedAt`, **only if** the
  stored row is still removed and still has the receipt's `changeId`. So a list that was all saved is all saved again,
  returns to the same place, and nothing is sent. `accountUpdatedAt` stays as stored now. A device-only list has no row
  after a delete, so it is inserted again if that id is free.

**View model** (`VM+SetlistUndo.swift`):

1. `requestDeleteSetlist` stays a plain function, so the screens do not change. It notes the owner now, adds the
   entry (which makes the worker hold that id back) **before** saving, then saves in a task it returns for tests.
2. Saved: show the snapshot, keep the receipt, start the ten seconds. Not saved: drop the entry and log it; the list
   stays on screen, because nothing was deleted.
3. Time runs out: remove the entry and call `syncAccount()`. Nothing else is left to do.
4. Undo is offered only once there is a receipt. It cancels the timer first, restores, and removes the entry last, so
   the worker cannot send in between. If restoring fails, the offer returns for another ten seconds.
5. `endSetlistUndoOffers()` cancels timers and forgets entries. Call it in two places only: at the start of
   `prepareSignOut()` (after waiting for a save still running), and in `refreshAccountState()` when the owner on screen
   changes. That second place covers sign-out, a rejected sign-in and an expired one.
6. `heldForUndoSetlistIds()` returns only entries whose owner is the owner on screen.

### Delete

| Where | What goes |
|---|---|
| `VM+Auth.swift`, `resetLocalUserState` | `lateDeletes`, `unsavedDeletes`, the `isCommitting` loop, the save loop inside `do`, both `pendingSetlistDeletes` filters, and its `cancelSetlistUndoTimers()` call. Keep: read the open account, work out `leaving`, `closeOnDevice` |
| `VM+SignOutCheck.swift` | `SignOutAgreement.deleteIds` and its uses. The removal's mark is already in `marks` |
| `VM+SetlistUndo.swift` | `withoutHeldDeletes`, `commitSetlistDelete`, `commitPendingSetlistDeletes`, `cancelSetlistUndoTimers`, `isCommitting`, and the stored `index` |
| `VM+SavedItems.swift` | `expectingOwner` in `applySetlistEdit`; `withoutHeldDeletes` in `show(_:)` (a snapshot already leaves removed rows out) |
| `VM+Setlists.swift` | `expectingOwner` in `removeStoredSetlist` (Apple TV still uses the function) |
| `VM+SyncStatus.swift` | `+ pendingSetlistDeletes.count`: the marked row is counted, so adding it would count twice |
| `VM+Rejected.swift` | Its two lines that clear timers and waiting deletes (the owner change does it) |

**What a person may notice:** if the app is closed within the ten seconds, the delete now stands (today the list comes
back). A list the account had is in Recently deleted for 30 days. A list never sent to an account is gone. This is
applied from the rule "do what the person asked"; it is easy to say to the owner in one line and does not block.

## 3. Rule B in detail

**One write function**, on the main thread, in `ProfileSyncCoordinator`:
`land(writes, state, userId, stillCurrent) -> Bool`. With no `await` inside, it:

1. returns false, changing nothing, unless `deviceOwner == userId` and `stillCurrent()`;
2. writes the settings, saves the notebook, and posts `ihProfileSettingsApplied` if any value really changed.

**The engine** (`ProfileSyncEngine.swift`) stops writing. `ProfileSyncTransport` gains `land`; `apply` returns a list of
writes; every present `local.write` and `stateStore.save` becomes a `land` call. Land after each page and each batch,
**before** scanning, and land the scan **before** sending: a scan that lands proves it read that person's settings. A
false answer throws `notSignedIn` and ends the run. The two error paths use `land` too. Keep `isCurrent` checks
around requests. `.done(changedLocal:)` becomes `.done`, because telling the screens is no longer the caller's job.

**Change of person:** `takeOver(userId:)` in the coordinator, one step on the main thread:

- `deviceOwner` is this person: do nothing.
- Nobody is recorded: record this person and change nothing. The first-sign-in claim rules stay as they are.
- Someone else is recorded: for each bound setting write this person's own waiting change, else the value last agreed
  with their account, else "not set"; if their notebook has never finished a first read, set `claimed = true` and
  `cursor = 0`, so everything is read but nothing on the device is claimed as theirs; record them; post the reload.

The other person's notebook is not opened or changed. Their waiting changes stay there until they sign in again.

**Call it** from one small helper in `VM+ProfileSync.swift` (guard: `profileSync` is on and the person is known): in
`syncAfterSignIn` directly after `refreshCurrentUser()`, and in `syncProfileSettings()` **before** the paused check.

**Three small parts that go with it:**

1. `SettingsViewModel.reloadFromStore()` must not save. Today its `didSet` writes back, which turns "not set" into
   "system", "none" or "off" and would then be sent as the person's own choice. Use an `isReloading` flag that `didSet` obeys.
2. `forget(userId:)` records that person as `deviceOwner` if nobody is recorded, so settings used where settings sync
   was off are not claimed for the next person. Signing out still leaves the display settings as they are.
3. `.busy` in `syncProfileSettings()` schedules another try through `schedule`, so a finishing earlier run cannot
   swallow the new person's first one.

**Delete:** `putBackOwnChoicesIfPersonChanged` and its call; every `changedLocal`; the notification in
`ProfileSyncCoordinator.sync`; direct `local.write` / `stateStore.save` in the engine.

Where settings sync is off for the site, nothing changes: settings stay the device's, shared as today.

## 4. Steps

One commit each. Run Swift tests only with `bash appApple/Scripts/swift-test-isolated.sh --filter X`.

| Step | Tier | Work |
|---|---|---|
| 1 | Sonnet | Rule A store functions and their tests (nothing uses them yet) |
| 2 | Sonnet | Rule A view model, the deletions in section 2, tests and guards |
| 3 | Sonnet | `SettingsViewModel` reload without saving, with its test |
| 4 | Sonnet | Rule B: `land`, `takeOver`, engine, call sites, deletions, tests and guards |
| 5 | Haiku | Documents (section 6) |
| 6 | Opus, high | Review the result against section 1, not only the difference |
| 7 | Codex | Check rules A and B only. Serious findings only; the rest become issues |

**Stop rule:** if a fix needs another in-memory list, another "who" flag or a new column, stop and come back here.

## 5. Tests and guards

Each new test must go red under the change named beside it.

| New test | Must go red when |
|---|---|
| A1. Straight after the tap the owner's row is removed and marked, with ten seconds still to run | the save waits for the timer |
| A2. State forced to `.noAccount`, then `resetLocalUserState(discarding:)`: a delete tapped after the agreement is still a marked row | leaving discards marks that were not agreed |
| A3. A signs out with a kept delete; B, who has a list with the same id, sees it; A signs in again and the removal is sent | the screen filters by id, or held rows are not sent |
| A4. Undo restores content, place, `changeId` and `editedAt`, and sends nothing | Undo saves a new edit |
| A5. Undo after the removal was sent, or after the owner changed, changes nothing | the `changeId` or owner check is dropped |
| A6. A worker run inside the ten seconds does not send the removal; one after it does | the entry is added after the save, or never removed |
| A7. The store cannot save: the list stays on screen and no Undo is offered | failure is treated as deleted |
| A8. One waiting delete counts as one unsent change | the old extra count is left in |
| B1. A's read is held; B takes over; A's answer arrives: B's settings and both notebooks are unchanged | `land` skips its check |
| B2. A's run is stopped between scan and send; B takes over: nothing is sent and A's notebook gains nothing | the scan is not landed before sending |
| B3. B takes over and the server returns no changes: the open `SettingsViewModel` shows B's theme and reading mode | the reload is not posted |
| B4. A's waiting change (a value, and separately a removal) survives B's visit and is what is sent when A returns | `takeOver` ignores waiting changes |
| B5. B is new: A's colour-vision mode is not kept, claimed or sent | `claimed` is left false after a take-over |
| B6. Saving paused, or offline: B still does not see A's settings | `takeOver` runs after the paused check |
| B7. Reload with "not set" leaves the stored keys absent | `didSet` saves during a reload |
| B8. Nobody recorded, A signs out, B signs in: A's values are not claimed | `forget` does not record A |
| B9. B's run finds the engine busy, and runs again afterwards | `.busy` is only noted |

**Existing Swift tests**

- `AccountSyncReviewRound2Tests`: remove `lateDeleteChecksOwner`, `deleteStaysUntilSaved` and
  `dueDeleteChecksOwnerAfterRefresh` (A2, A3, A5 and A7 replace them). Keep `workerRejectionClearsUndo` and also expect
  the stored removal. Keep `deleteDuringSignOutKept` and `unreadableMeansKeep` without `deleteIds`.
- `AppRootViewModelSetlistSafetyTests`: remove `undoRefusedWhileCommitting`; in `undoBringsBackInPlace` expect the row to
  be marked removed until Undo. Wait for the returned task here and in `AccountLeavingTests`.
- `ProfileSyncEngineTests`: move the two "another person synced the device last" tests to coordinator tests (B4, B5);
  `.done(changedLocal:)` becomes `.done`.

**Guards (Node; keep a self-test for every check)**

- `tests/test-apple-sync-review-fixes.js`: remove the checks for `chosenUnder`, the due delete's owner, "cleared only
  after it is saved", and "put back". Edit the "agrees nothing", "never read as everything" and "rejected sign-in"
  checks. Add: `resetLocalUserState` does not mention `pendingSetlistDeletes`; the engine has no `local.write` or
  `stateStore.save`; `land` checks owner and sign-in before writing and has no `await`; `takeOver` is called before the
  paused check; no file outside `ProfileSync*` writes `deviceOwner`.
- `tests/test-apple-setlist-safety.js`, `judgeUndo`: the request saves through `removeSetlistForUndo`; only the timer's end
  calls `syncAccount`; Undo calls `restoreSetlist` and no request; sign-out ends the offers before it counts.
- `tests/test-apple-sync-status.js`: the count uses marked rows only; the settings-run check looks for `land`.

Then run all Node Apple guards, `Scripts/loc-budget.sh` (`AppRootViewModel.swift` is at 390 of 400 lines), and builds
for every Apple platform.

## 6. Documents

- **Privacy page** (iHymns apps for Apple devices paragraph): "Your display settings stay on the device when you sign
  out. Where your settings are kept in your account, they are replaced by the next person's own settings when someone
  else signs in." Add the matching check to `tests/php/test-privacy-page-promises.php`.
- **`WHATS-NEW.md`**, in the existing 1.4.0 "Clearer saving" entry: "If you share a device, your theme and reading
  settings are your own: the next person to sign in sees theirs."
- **`CHANGELOG.md`**: one entry for both rules. **`.claude/CLAUDE.md` rule #56**: one sentence for each rule.
- **`docs/HANDOFF.md`**, #2300, and the owner's "simplify" decision in `docs/decisions/` (no D-065 file exists yet).
- File header comments in `VM+SetlistUndo.swift`, `ProfileSyncEngine.swift` and `ProfileSyncCoordinator.swift`.

## 7. Risks and limits

| Risk | What limits it |
|---|---|
| B sees default settings for a moment after signing in | Their own arrive with the first read; better than showing A's |
| Whether the site syncs settings is unknown at launch | The take-over waits for that answer; until then nothing is sent |
| A list is edited elsewhere during the ten seconds, then Undo | The restored row is unmarked, so the next read brings the newer version |

**Separate issues, not part of this work** (both from reading the code):

1. A setting changed while offline is not yet in the notebook, because a run reads before it scans. Sign-out therefore
   does not count it, and a take-over replaces it.
2. Waiting settings changes kept in a notebook have no 30-day limit, unlike favourites and set lists (D-061).

**Not checked:** nothing was built or run. There are six bound settings, not five: theme, colour vision, text size,
chords, dyslexia-friendly reading and pause history.
