# Apple app: fixes from the second-tool review of sign-out (#2300)
Written 2026-12-27 by an Opus planning agent from the code at `380842d7`. Status: **plan, not built.** Follows `docs/plans/signout-edges-simplify-2300.md` (D-065). Sonnet (medium effort) builds, Opus (high) reviews against section 2, then Codex re-checks these five points only. Source paths are under `appApple/Packages/iHymnsKit/Sources/IHFeatures/`; `VM` means `AppRootViewModel`. Everything below comes from reading the code; nothing was run.
## 1. The five findings
| # | Verdict | Why |
|---|---|---|
| 1 | **CONFIRMED** | `AccountSyncWorker.swift:208` asks for the held ids, then `:209` reads the rows. A delete tapped and saved between the two is in the rows but not in the held list, so it is sent. The account's answer removes the row, and `restoreSetlist` then finds nothing to restore. (The account's own Recently deleted still has it for 30 days.) **Swapping the two reads is not enough:** an Undo that finishes between them would leave a removal in the rows with nothing holding it, and the restored list would be deleted. |
| 2 | **CONFIRMED** | `ProfileSyncCoordinator.swift:148` records B on every sign-out, even where settings sync is off. When B returns, `takeOver` stops at `:103`. B's notebook was cleared, so `ProfileSyncEngine.swift:223` treats A's colour-vision mode as claimable and `:241-251` queues it for B's account. Settings changed while nobody is signed in reach the last leaver's account the same way. |
| 3 | **CONFIRMED** | `VM+Rejected.swift:22` clears the person without telling the coordinator. With nobody recorded, `:102` makes the next person the "first owner", who may claim. **Also:** if A was recorded, A's notebook survives a 401. Whatever anyone changes on the device before A returns then differs from it and is sent as A's. |
| 4 | **CONFIRMED, and wider** | `.busy` only books another try (`VM+ProfileSync.swift:45`), the count reads the queue alone (`ProfileSyncCoordinator.swift:136`), and `forget` cancels the try. The count is also zero for a new change when saving is **paused** (`VM+ProfileSync.swift:32` returns before the scan), when **offline** (the read fails before the scan, `ProfileSyncEngine.swift:131-133`), and when a failed lookup left `currentUser` nil (`VM+Auth.swift:287`, `VM+SyncStatus.swift:56`). |
| 5 | **CONFIRMED** | `SetlistDeleteSavedTests.swift:168` waits for the whole delete before the worker runs, and `:172` ends the offer by hand. Adding the entry after the save would still pass, although the test's own title says it would fail. |
## 2. The settings-owner rule
One stored record, `DisplaySettingsHolder`, replaces the `deviceOwner` number: **unknown**, **held by P**, or **left by P**. It is one value under one key (`"held:7"`, `"left:7"`), so no half-written state exists. An older `deviceOwner` number is read as "left by". This replaces the earlier "who" flag; it does not add a second one.

1. **Held by P** means P is signed in and every difference between the device and P's notebook is P's own doing. Only `takeOver(P)` sets it, and only where settings sync is on. `land`, the scan and the count work only while P holds.
2. **Leaving ends the hold at once, by every route.** `leave` first notes P's own unsent changes in P's notebook, then records "left by P". It uses the holder's number, not `currentUser`, which can be nil. If nobody holds (sync off) but the person is known, it records "left by" them. If neither is known, it changes nothing.
3. **Taking over never sends what is already on the device.** For each bound setting: P's waiting change, else the value in P's notebook, else what the device shows, unless somebody **else** left it, in which case "not set". Whatever is then on the device is written in the notebook as the starting point. So only a later change by P can differ from it and be sent.
4. **The account's values are adopted by the first full read, as now.** The Apple "claim" step goes: no case is left where it is safe. This also matches the privacy page, "settings you pick while signed in follow your account".
5. **Leaving too early is harmless,** because P's changes were noted first and `takeOver` puts them back.

**What a person may notice:** a theme or colour-vision mode chosen before the first sign-in stays on that device, but is not copied to the account until it is next changed. (Text size, chords, dyslexia reading and pause history already work this way.) This is applied from "when unsure, never send"; tell the owner in one line and write it on #2300.
### Every sequence
A and B are people; `x` is a setting value; "on/off" is the site's settings sync. "Never" in the last column means never sent as somebody else's.

| # | Sequence | Record at the end | On the device | Sent |
|---|---|---|---|---|
| 1 | Nobody ever; `x` set; A in (on) | held A | account's value, else `x` | nothing |
| 2 | 1, then A changes to `y` | held A | `y` | `y`, to A |
| 3 | A held, out; B in | held B | B's own, else not set | nothing |
| 4 | A held, out; `x` set by nobody signed in; A in | held A | A's account, else `x` | `x` never |
| 5 | 4, but B signs in | held B | B's own, else not set | `x` never |
| 6 | Off: A sets `x`, out; B in, out; on: B in (finding 2) | held B | B's account, else `x` | `x` never |
| 7 | Off: A sets `x`, out; on: B in | held B | B's own, else not set | `x` never |
| 8 | Off: A sets `x`, 401; on: B in (finding 3) | held B | B's own, else not set | `x` never |
| 9 | A held, sets `x`, 401 before sending; A in | held A | `x` | `x`, to A |
| 10 | A held, 401; somebody sets `y`; A in | held A | A's notebook value | `y` never |
| 11 | A held, unsent `x`, 401; B in, changes `y`, out; A in | held A | `x` | `x` to A; `y` to B |
| 12 | Off: A out; B sets `x`, out; on: A in (test B9) | held A | A's account, else not set | `x` never |
| 13 | A held; sync goes off; A sets `x`; sync on again | held A | `x` | `x`, to A |
| 14 | A held, app closed and opened, still signed in | held A | unchanged | A's unsent changes |
| 15 | A held, signed out by any unseen route; `x` set; A or B in | held A or B | as 10 or 3 | `x` never, once `leave` has run (see 3c) |
| 16 | B signed in but not yet known (offline); sets `x`; then known | held B | as 3 if A left; `x` if nobody did or B did | nothing until B's next change |
| 17 | A chooses "Sign out anyway" with unsent `x`; A in again | held A | A's account, else `x` | nothing |
| 18 | A held, A's run still going; A out; B in | held B | B's own | A's late answer is refused by `land` |
| 19 | A's account deleted; B in | held B | B's own, else not set | nothing |
## 3. Code changes
- **a. `ProfileSyncState.swift`:** the holder record (`holder()`, `setHolder(_:)`) in place of `deviceOwner`. Move the scan out of the engine into one shared function, `noteDeviceChanges(schema:bindings:local:)` on `ProfileSyncState`. A setting with no notebook entry adopts the device value; it is never "claimable".
- **b. `ProfileSyncCoordinator.swift`:**
  - `takeOver` as rule 3. Always save the notebook, then the holder, then tell the screens if a value changed. Delete the `claimed = true` / `cursor = 0` trick.
  - `land` checks for *held by* `userId`.
  - `leave(userId:)` as rule 2: on the main thread, no `await`, safe to call twice. `forget` calls it first, then clears the notebook of the person who left.
  - `unsentChanges(userId:)` loads a **copy** of the holder's notebook, applies the shared scan and returns the queue. It saves nothing. `pendingCount` is its size. Keep "zero once switched off".
  - `forget(userId:discarding:)` takes the agreed changes themselves, not a queue number: nil clears all, otherwise only entries with the same setting, action and value go. A run landing late can renumber the queue, so numbers are not safe. Delete `highestPendingNumber`.
  - `waitUntilIdle()` passes through to the engine.
- **c. View model:**
  - `VM+SavedItems.swift`, `refreshAccountState`: when the state is `.noAccount` and `hasFinishedSessionRestore`, call `profileSync.leave(userId: currentUser?.id)`. This one place covers every route.
  - `VM+Rejected.swift`: also call it directly, before `currentUser = nil`.
  - `VM+SyncStatus.swift`: count settings for the holder (else `currentUser`). When `appStatus?.profileSync == false`, count only what is already queued.
  - `VM+SignOutCheck.swift`: `SignOutAgreement.settings` is the agreed changes; empty means "nothing agreed". Delete `keepAllSettings`.
- **d. `ProfileSyncEngine.swift`:** scan **before** the read as well as after it, so a new change is not overwritten by an older value from the account. Reduce `claimMissing` to "the first full read is done". Add `waitUntilIdle()`, copied from `AccountSyncWorker.swift:125`.
- **e. Finding 4, impossible rather than unlikely.** `syncProfileSettings` gets an internal form that returns its outcome. In `prepareSignOut`, while it is `.busy` (at most three times), wait until the engine is idle and run again; then count. The count compares the device with the notebook, so busy, paused, offline, failed or a third `.busy` still counts the change and asks.
- **f. Finding 1, impossible rather than unlikely.** In `AccountSyncWorker.sendSetlists`, in this order: read the rows; then, for each **removal**, immediately before sending it, (i) ask for the held ids and skip if held, then (ii) ask the store whether that row is still removed with the same `changeId` (new read-only `isStillRemoved(owner:setlistId:changeId:)` in `OfflineStore+SetlistUndo.swift`) and skip if not.
  - *Why this is enough:* the entry is added before the save and goes only after the restore. So a removal in the rows is either held at (i), or its offer is over: undone, which (ii) sees, or final. A new delete of the same list has a new `changeId`.
  - *The one gap:* `endSetlistUndoOffers` can drop an entry while its Undo is still saving. Run the Undo inside a task kept in `setlistDeleteSaves` under its own key (`<id>#undo`). Make sign-out wait **in a loop until that list is empty**, then end the offers with no `await` between.
## 4. Tests (each must go red under the change named)
| Test | Red when |
|---|---|
| T1. Table-driven: every row of section 2, run on the coordinator, engine and pretend server, checking record, device value and sends | any one rule is dropped |
| T2. Every order of up to four of: A in, B in, out, 401, change a value, switch sync. Each change writes a different text size, plus a colour-vision change. No value is ever sent for anyone but the person who held when it was made | `forget` or `leave` records "held"; claiming returns; the 401 route skips `leave` |
| T3. View model: a real 401 with sync off, then B in with sync on, sends nothing | the `leave` calls are removed |
| T4. The engine is held mid-read, a setting changes, sign-out is asked for: it waits, sends, and signs out without a question | the wait is removed (it would ask) |
| T5. Saving paused, offline, and `currentUser` nil: a new settings change is counted and asked about | the count goes back to the queue, or to `currentUser` |
| T6. "Sign out anyway", then another change before the reset: the later one is kept, the agreed one goes, even after a late landing renumbers them | matching by number returns |
| T7. Worker: one due removal Y; the held closure saves a delete of X and returns the earlier (empty) list. Only Y is sent | the held list is read before the rows |
| T8. Worker: X is removed; the held closure restores X and returns empty. Nothing is sent | step (ii) is dropped, or runs before (i) |
| T9. Sign-out begins while an Undo is still saving: the list is back and no removal is sent | the wait does not include Undo |
| T10. New A6: the entry exists straight after the tap, before any `await`; runs started **during** the save send nothing; the timer then ends by itself and exactly one removal is sent | the entry is added after the save, or is never removed |
- **Existing tests to change:** in `ProfileSyncEngineTests`, `claimOnlyWhereAllowed` becomes "sends nothing, keeps the value"; `deleteAndNone`, `refusalsDecideByReasonWord` and `tooBigHalvesThenDrops` make their change after the take-over. In `ProfileSyncTakeOverTests`: B2 likewise; B5 checks a full read and no sends; B8 and B9 stay true; `firstPersonUnchanged` becomes row 1. In `AccountSyncReviewRound2Tests`: `unreadableMeansKeep` and `laterSettingsChangesKept` use values.
- **Node guards** (keep a self-test for each): in `tests/test-apple-sync-review-fixes.js` update the landing, take-over and agreement checks, and add: worker order rows, held, `isStillRemoved`, send; `refreshAccountState` and `endRejectedSignIn` call `leave`; no `isClaimable` in `IHFeatures`. In `tests/test-apple-sync-status.js` update the landing pattern. In `tests/test-apple-sign-out-guard.js` require the idle wait before the count.
## 5. Steps, documents, risks
| Step | Tier | Work |
|---|---|---|
| 1 | Sonnet | 3f with T7 to T10 |
| 2 | Sonnet | 3a to 3d (all but the sign-out wait) with T1 to T3, T5, T6 and the changed tests |
| 3 | Sonnet | 3e with T4; then all Apple Node guards, `Scripts/loc-budget.sh`, builds for each platform |
| 4 | Haiku | `CHANGELOG.md`, rule #56 in `.claude/CLAUDE.md` (never claim; hold and leave), `docs/HANDOFF.md`, file headers, a comment on #2300 |
| 5 | Opus, then Codex | Review against section 2, then these five points only |
- Run Swift tests only with `bash appApple/Scripts/swift-test-isolated.sh --filter X`. If a fix needs another stored flag or a second list, stop and return to this plan.
- **Risks.** Sign-out can wait for a slow settings request, as it already does for set lists. People who chose settings before signing in see them stay on that device only (section 2). If the site switches settings sync off and on around a 401, A's older notebook value replaces a change made in between; nothing wrong is sent. In rows 6 and 16, B may still *see* a value somebody else left; it is never sent.
- **Closed by this plan:** the earlier plan's separate issue 1 (a setting changed offline is not counted). **Still open:** its issue 2, waiting settings in a notebook have no 30-day limit; file it if no issue exists.
