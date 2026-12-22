# Plan: safer saving in the editors, and every time shown in the viewer's own time zone (#2286, #2287, #2288, #2289, #2290)

**Date:** 2026-12-22 · **Status:** plan only, nothing built · **Decisions this carries out:** D-024, D-025, D-026 (`docs/decisions/024-editor-autosave-off-by-default.md`, `025-editor-safety-and-save-feedback.md`, `026-timestamps-in-local-time-zone.md`)
**Planned by:** Opus. **Built by:** Sonnet or Haiku, as each step says (section 7).

## 0. The change in one paragraph

Editors stop writing to the live database on their own. A change waits until the person presses Save or Ctrl/Cmd+S. An admin can switch auto-save back on for a channel, with a delay of 10 to 120 seconds (default 15). Even then, auto-save never creates a tune, publisher or work, never moves a song to another songbook, and never creates a new song; those happen only on a real Save. Leaving with unsaved work asks Save / Discard / Stay. Closing the tab triggers the browser's own warning. A private copy of unsaved work is kept only in that browser and offered back as "Restore". Every time shown to a person goes through one formatter and appears in their own time zone, or in UTC labelled "UTC" when the zone cannot be read. Storage stays UTC. Native `confirm()` and `alert()` are replaced by one shared dialog and the existing toast. Save buttons lock while saving. Deleting a musician, tune, publisher, link or credit can be undone for 10 seconds.

## 1. What exists today (checked in code)

| Area | Fact | Where |
|---|---|---|
| Legacy editor | `markModified()` → `scheduleAutoSave()` at `_autoSaveDelayMs = 3000`; `enqueueSave()` is the #1178 serial promise chain shared by manual and auto save; `updateSaveUiState()` drives `#btn-save` and `#status-text` (role=status, write-only-on-change); `warnBeforeUnload` on `modifiedSongIds`; new songs already carry a client draft id until saved (#1380, `data.previousId` → `assignedId`). Reached only via `?legacy=1` or `editor_v2_default = '0'` | `manage/editor/editor.js` 4947-5094, 5180, 5226, 6259-6304; `manage/editor/index.php` 77 |
| v2 shell | `flushers[]` + `ctx.registerFlush`; `loadSong()` flushes before switching; the Save button (`#v2-save-btn`) runs `Promise.all(flushers)` in parallel and sums the failure counts; `#v2-status` is the persistent status strip; `toast()` wraps `window.iHymnsToast` | `manage/editor/editor2.php` 732-870, 1355-1398 |
| v2 tabs with debounce + pending + flush | metadata-tab (500 ms), structure-tab (500 ms), credits-tab (1000 ms), links-tab (600 ms), media-tab annotations (500 ms). Five copies of the same timer/pending/flush code. `flushPending()` calls `pending.clear()` BEFORE the results come back, so a failed save is lost from the queue | `v2/*.js` (`SAVE_DEBOUNCE_MS`) |
| v2 immediate writes | metadata-tab checkboxes (`save(field, checked)` "immediate", ~598), songbook select (~520, re-keys the SongId, #1679), origin city (~753); tune `saveTune()` → `api.setSongTune` on `change` (~837-854); holder `saveHolder()` → `setCopyrightHolder` (~1145-1162); multi-holder `setCopyrightHolders` (~1245); work `commitWorkPick()` → `setSongWork` and `triggerWorkAutolink()` → `autolinkWork` (~992-1058); structure-tab type/number/label/lang `change` → `saveComponent()` immediately (563-639); tags, alt titles, external IDs, counterparts, media, voices write per action | `v2/metadata-tab.js`, `v2/structure-tab.js`, others |
| voices-panel | No debounce, no pending map, no `registerFlush`. 14 write sites; queues behind an unsaved section via structure-tab `onComponentSaved()` (#2073 D3) | `v2/voices-panel.js`, `v2/structure-tab.js` 330-350 |
| New song | Plain New modal calls `editorApi.createSong` at once (editor2.php 1324); Missing-Numbers `runPrefill()` creates at once (1481); the wizard's `finish()` creates, then sets number, alt titles and components as separate best-effort calls (`v2/new-song-wizard.js` 590-660) | |
| Server create/copy engine | `create_song` (api2 2328) = `ed2_allocateSongId` + `songInsertNewRow` (`includes/song_create.php`) + `ed2_touchRevision`; `duplicate_song` already does create + `ed2_applySongSnapshot()` (api2 1946), which writes scalars, components, credits, tags and links and re-links the tune through `ed2_songTuneApply()` | `manage/editor/api2.php` |
| Registry find-or-create | `tuneFindOrCreateByName()` (`includes/tune_helpers.php` 215), `publisherFindOrCreateByName()`/`publisherResolvePickedOrCreate()` (`includes/publisher_helpers.php` 182/366), `workFindOrCreateByTitle()` (`includes/work_admin.php` 656). Each reached from ONE api2 write (`ed2_songTuneApply` 1145, the holder apply ~1290, `song_work_set` 3409) | |
| Settings | `tblAppSettings` through `getAppSetting()`/`setAppSetting()` (`includes/maintenance.php` 100/213); per-channel switches use `includes/channel_switch.php` (`channelSwitchEnabledHere()`), e.g. `includes/cross_site_sync.php`; the "Song Editor" card on `/manage/configuration` (`save_editor_default`, 699 and 2179) is global; every configuration action is mapped `web_only:configuration-secrets` in `tests/php/test-manage-action-api-coverage.php` 594-625 | |
| Admin shared scripts | `admin-footer.php` loads Bootstrap JS, `toast.js` (`window.iHymnsToast.show(msg,type,duration)`), dupe-detect, bulk-import widget, reading progress; `head-libs.php` loads link-detect, combobox, error-monitor. Admin CSP has no `script-src` (`manage/includes/auth.php` 145), so admin inline scripts work; the public shell enforces a nonce CSP (rule #30) | |
| Toast bug | `window.showToast` is never defined on admin pages, so api-keys, deleted-songs, duplicate-songs, musician-duplicates and vocal-parts-review always fall back to `alert()` | e.g. `manage/deleted-songs.php` 332 |
| Native dialogs | `confirm(`: 96 call matches in 44 files, 34 of them inline `onsubmit/onclick="return confirm(…)"`. `alert(`: about 55 real call lines in about 20 files (the rest are comments or sanitiser test strings). `prompt(`: 17 (out of scope) | tree grep |
| POST forms | 33 `manage/*.php` pages have `<form method="post">` (includes login.php, setup.php, setup-database.php); the musician drawer is `#musDrawer` / `#mus-drawer-form` (musicians.php 2844/2852), filled by JS before `drawer.show()` (4130, 4243) | |
| Delete twins | `/api` `admin_musician_delete` / `admin_tune_delete` / `admin_publisher_delete` exist (api.php 20549/21124/21347) but authenticate ONLY by bearer token (`getAuthenticatedUser()` 29363), so an admin page's session cannot call them. The pages' own POST cases do the deletes (`musicians.php` 1580 `delete_from_registry`, `tunes.php` 258, `publishers.php` 209); tables have no soft-delete column | |
| Time | `js/utils/datetime.js` = `normaliseServerTimestamp()` / `serverTimestampToMs()` (assumes naked values are UTC); `manage/activity-log.php` 366-1000 already converts `data-ts` cells to the viewer's zone (#805) with a UTC fallback; `manage/diagnostics.php` 451-456 uses the browser zone for a file name; nothing in the tree runs `SET time_zone`; `schema.sql` has 327 TIMESTAMP/DATETIME columns over about 55 distinct names (`CreatedAt`, `UpdatedAt`, `LastLoginAt` …); PHP pages mostly echo raw DB strings; JS formats in 11 files (`toLocale*String`) | |
| Personal browser data | `js/modules/account-data-owner.js` `PERSONAL_DATA_KEYS` + `clearPersonalDataAtSignOut()` (rule #54); storage keys live in `js/constants.js` | |
| Tests | `tools/run-node-tests.js` runs every `tests/*.js`; jsdom is a devDependency; `tests/lib/strip-source.js` strips comments; `tests/test-admin-global-wiring.js` proves every `window.iHymnsX` an admin page reads is loaded | |

## 2. Shared modules (one of each, rule: modularity)

### 2.1 Save policy: `includes/editor_save_policy.php` + `js/modules/save-policy.js`
- PHP: `const EDITOR_AUTOSAVE_SETTING_KEY = 'editor_autosave_channels'` (default `'none'`), `const EDITOR_AUTOSAVE_DELAY_KEY = 'editor_autosave_delay_seconds'` (default `'15'`); pure `editorAutosaveDelayClamp(?string): int` (10..120, junk → 15); `editorSavePolicy(): array{autoSave: bool, delaySeconds: int}` using `channelSwitchEnabledHere(EDITOR_AUTOSAVE_SETTING_KEY, 'none', false)`. Fails closed (any error → off).
- Browser: `admin-footer.php` emits ONE `<script type="application/json" id="ihymns-save-policy">{"autoSave":false,"delaySeconds":15,"userId":N}</script>` (JSON_HEX_* flags). Every admin page includes the footer, so this reaches all of them, including the bespoke-head editor2.php and editor/index.php. Module scripts run after parsing, so the element exists when they read it. The public site never gets it.
- JS: `readSavePolicy(doc = document) → {autoSave, delayMs, userId}`. A missing or garbage value gives `{autoSave:false, delayMs:15000}`, and the delay is clamped again in JS.

### 2.2 Unsaved changes: `js/modules/unsaved-changes.js` (ES module; also sets `window.iHymnsUnsaved` for admin inline scripts)
One registry of **sources**. A source is `{ id, isDirty(): bool, save(): Promise<boolean>, discard(): void, label?: string }`.
- `trackForm(form, opts)` creates a source for a plain form. The baseline is a normalised FormData snapshot taken at arm time; `rebaseline(form)` exists for JS-filled forms such as the musician drawer. Dirty means the current snapshot differs from the baseline, which catches added or removed dynamic rows, checkboxes and multi-selects; a file input with a file counts. `save()` runs `opts.onSave` if the page registered one (AJAX forms), else `form.requestSubmit(primarySubmit)`.
- `registerSource(src)` is the hook the v2 editor and the legacy editor use.
- One `beforeunload` listener for the whole page: `preventDefault()` only while any source is dirty, skipped during a submit that the page itself started.
- In-app navigation: a delegated click handler on same-origin `<a href>` (not `target=_blank`, not `#…`, not download, not modifier-clicks). While dirty it opens `chooseDialog()` from 2.5 with Save / Discard / Stay.
  - Save on an AJAX source awaits `save()`, then navigates.
  - Save on a plain POST form submits. The page reloads as normal and a toast then offers "Continue to <page>". The intended URL is kept in `sessionStorage` for one load, so no server URL contract is needed (rule #33).
  - Discard calls `discard()`, deletes the draft, then navigates. Stay does nothing.
  - `guardAction(fn)` lets the editors put the same prompt in front of an in-page switch (song switch, New, Duplicate).
- Ctrl/Cmd+S on `keydown` calls `preventDefault()`, then picks the source: (1) the source whose form contains `document.activeElement`; (2) the only dirty source; (3) the editor source. If none fits, a toast says "Press Save on the form you changed."
- Save lock (D-025 item 8). On `submit` of a guarded form: copy `event.submitter`'s name and value into a hidden input, disable every submit button, swap the label for a spinner plus "Saving…", and refuse a second submit. Everything is unlocked on `pageshow` with `persisted` (back/forward cache). `withSaveLock(button, asyncFn)` is the same lock for AJAX saves.
- Save-status label (item 6): `renderSaveStatus(el, state, at?)`. States are clean ("All changes saved"), dirty ("Unsaved changes"), saving ("Saving…"), saved ("Saved 14:05 GMT", time from 2.7, always with a zone), and partial ("Some changes were not saved"). It writes only on change (the legacy editor's M8 rule) and uses `role="status"`. For plain forms the module adds the label after the primary submit button; the editors pass their own element (`#v2-status`, `#status-text`).
- Arming: `admin-footer.php` loads the module and calls `armDocument()`. That arms `form[data-unsaved]` (and `data-unsaved="off"` forms stay unarmed by design). It also arms `form[data-draft]` for local drafts (2.3).

### 2.3 Local draft: `js/modules/local-draft.js`
- Key: `STORAGE_ADMIN_DRAFT_PREFIX + 'v1:' + userId + ':' + scope + ':' + recordKey`, with `STORAGE_ADMIN_DRAFT_PREFIX = 'ihymns_admin_draft:'` added to `js/constants.js`. Examples: `…:42:song:MP-1008`, `…:42:song:new:<uuid>`, `…:42:musicians:117`, `…:42:tunes:new`.
- Value: `{v:1, savedAt, page, entries:[{key, base, value}]}`. `base` is the value as loaded from the server, so a restore can see what someone else has changed since.
- Written 1 s after the last change; deleted on a successful Save, on Discard, and when the form submits.
- Limits: 7-day expiry, 256 KB per draft, 25 drafts per user (oldest dropped). Expired drafts and other users' drafts are purged on every admin page load (shared computers).
- Never stored: `type=password`, `type=file`, `type=hidden`, `autocomplete="one-time-code"`, any field named like `/(pass|secret|token|key|otp|totp|csrf|2fa|api)/i`, any element under `[data-draft="off"]`, and the whole of `/manage/configuration` and `/manage/users` (they get no `data-draft`). Never sent to the server.
- Sign-out: `manage/logout.php` redirects to `/manage/login?signed_out=1`, and the login page loads `clearAdminDrafts()`. Public sign-out also sweeps the prefix in `clearPersonalDataAtSignOut()`, and `tests/test-sign-out-clearing.js` is extended for it.
- Storage blocked or full: no throw, no draft, and a single quiet toast.
- Restore offer: when a form or record with a draft opens, a small banner reads "You have unsaved changes from <time> on this device. Restore / Delete". If any entry's `base` differs from the current server value, the banner names those fields and says restoring will overwrite them. Restore re-applies the values and leaves the form dirty; it never saves by itself.

### 2.4 v2 editor: `manage/editor/v2/pending-writes.js` + a Save coordinator in editor2.php
- `createPendingWrites({ tab, phase, onChange })` returns `{ queue(key, value, send, {base}), flush(), discard(), size(), snapshot(), restore(entries), hasKey(key) }`.
  - `send(value) → Promise<boolean>` is the tab's existing write (for example metadata `save(field, value)`).
  - `flush()` sends the entries one at a time in insertion order and resolves to the failure count. An entry is removed only when its send succeeded AND its value was not re-queued meanwhile (a stamp check, the `clearUnsentIf()` idea from `js/modules/unsent-edits.js`). A failed entry stays queued, so it is still "unsaved" and still in the draft.
  - Under the auto-save policy, `queue()` (re)starts one timer per tab at `policy.delayMs`. The timer calls the coordinator's `autoSave()`, never `send` directly. With auto-save off there is no timer at all.
  - This replaces the five `SAVE_DEBOUNCE_MS` copies.
- The coordinator, built inside the editor2.php boot script:
  - `ctx.registerFlush(fn)` becomes `ctx.registerPending(pw)`, which collects the pending-writes objects.
  - Phases: `'content'` → `'registry'` → `'identity'` (section 4).
  - One serial chain `saveChain = saveChain.then(run, run)` gives the #1178 guarantee: at most one Save runs; a second Ctrl+S during a Save queues one more run and never runs in parallel.
  - It registers ONE source with unsaved-changes.js (`isDirty = any pw.size() > 0 || voicesQueue.size() > 0`), drives `renderSaveStatus(#v2-status)`, writes the draft from `pw.snapshot()`, and wraps the song switch, New, Duplicate and Delete in `guardAction()`.
  - `autoSave()` runs only the `'content'` phase (D-025 item 1 and section 4).

### 2.5 Confirm dialog: `js/utils/confirm-dialog.js` (ES module; `window.iHymnsConfirm` set by admin-footer)
- `confirmDialog({title, body, confirmLabel='Delete', cancelLabel='Cancel', danger=true}) → Promise<boolean>`.
- `chooseDialog({title, body, choices:[{id:'save',label,primary},{id:'discard',label,danger},{id:'stay',label}]}) → Promise<id>`. Escape or a backdrop click resolves to the cancel choice ('stay').
- Built as a dynamic Bootstrap 5 modal: focus on the safe button, focus returned to the trigger, body as `textContent`.
- `installConfirmDelegation(root)`: `form[data-confirm]` on `submit` and `[data-confirm]` buttons and links on `click`. It cancels the event, asks, and on OK re-submits with `requestSubmit(submitter)` and a one-shot bypass flag. This is how the 34 inline `onsubmit="return confirm('…')"` attributes become `data-confirm="…"`.
- If Bootstrap is missing, the module falls back to native `window.confirm`. This is the ONLY native `confirm` the guard allows.
- Existing type-to-confirm modals (songbooks, users, setup-database, deleted-songs, duplicate-songs, musician-duplicates, data-health) stay as they are (D-025: "type-to-confirm stays").

### 2.6 Undo: `toast.js` action button + `js/modules/undo-delete.js`
- `window.iHymnsToast.show(message, type, duration, { actionLabel, onAction })` adds a button inside the toast. The text stays `textContent`. Existing callers are unchanged.
- `deferDelete({ label, elements, commit, restore })` hides the elements, shows "Deleted <label>. Undo" for 10 s, then calls `commit()`. If commit fails, the elements return with an error toast.
  - Undo calls `restore()`; nothing has been sent.
  - `pagehide` or navigation within the window commits at once with `fetch(…, {keepalive:true})`.
  - If the browser crashes in those 10 s, the delete never happens. That is the safe way to fail.
- Registry deletes (musician, tune, publisher):
  - `commit` POSTs the page's own action (`delete_from_registry` / `delete`) as FormData with `csrf_token` and `X-Requested-With: XMLHttpRequest`.
  - A new shared partial `manage/includes/admin-json-action.php` provides `adminActionWantsJson(): bool` and `adminActionRespondJson(bool $ok, string $message, int $status): never`. These three cases answer JSON when asked: 200 ok, 404 not found, 409 "still cited, needs override" (rule #35: callers branch on the status).
  - The shared confirm dialog stays in front of these registry deletes.
- Link and credit removal inside an editor or the drawer are local until Save, so Undo just puts the row back and removes the pending delete. No confirm is shown for those.

### 2.7 Time: `includes/time_display.php` + `js/utils/datetime.js` (extended, not forked)
- PHP:
  - `ihymnsTimeIsoUtc(?string $dbValue): ?string` (pure: space → `T`, keeps an offset, appends `Z`, keeps microseconds, invalid → null).
  - `ihymnsTimeHtml(?string $dbValue, string $style = 'readable'): string` returns `<time datetime="2026-12-22T09:00:00Z" data-ihymns-time="readable" title="2026-12-22 09:00:00 UTC">2026-12-22 09:00 UTC</time>`, escaped; empty or invalid returns the escaped raw text or an em dash.
  - `ihymnsTimeHtmlEpoch(int $ts, string $style)` for the activity-log `CreatedAtTs` path.
  - Styles: `readable` (default), `compact` (`YYYY-MM-DD HH:MM` for dense tables), `seconds` (activity log), `date` (the local date of an instant).
  - The no-JS fallback is always UTC text with the visible label "UTC".
- JS, added to `datetime.js`:
  - `viewerTimeZone() → string|null` (`Intl…resolvedOptions().timeZone`).
  - `formatInstant(value, {style, timeZone}) → {text, title, iso, zone}`. It uses `Intl.DateTimeFormat(undefined, {…, timeZone, timeZoneName:'short'})`. With no zone it uses 'UTC' and the text ends "UTC". The zone label is always present (D-026 rules out a bare time).
  - `timeElement(value, style) → HTMLTimeElement` for JS-built HTML.
  - `upgradeTimes(root)` rewrites `time[data-ihymns-time]:not([data-tz-done])`; it is idempotent.
  - `installTimeUpgrader(doc)`: one `MutationObserver` on `body`, run once, so fragments fetched later and rows appended later are covered.
- Wiring: `admin-footer.php` calls `installTimeUpgrader(document)`, and `js/app.js` calls it at boot. That covers the SPA fragments without inline script (rule #30). `/js/utils/datetime.js` joins `PRECACHE_ASSETS` in `service-worker.js.php`, because app.js now imports it statically.
- **Only instants are converted.** DATE columns, partial dates (`includes/partial_date.php`), service dates, birth and death years and "today" stamps are calendar dates and are never passed to the formatter, because converting them would shift the day. A guard enforces this (section 6).
- **Not converted (settled):** CSV/JSON downloads keep UTC ISO values with "(UTC)" in the header; emails keep UTC labelled "UTC" because the server cannot know the reader's zone; API responses for native apps are unchanged; diagnostics file names stay as they are.

## 3. The admin setting

- **Where:** the existing "Song Editor" card on `/manage/configuration`. Below the editor-default form, add a second form `action=save_editor_autosave`:
  - three switches, "Auto-save on Alpha (dev) / Beta / Production" (posted as `editor_autosave_ch[]`, a name deliberately different from the key literal, as cross-site sync does);
  - one number input, "Wait this many seconds after the last change (10–120)" (`editor_autosave_delay`, default 15);
  - the badge "Auto-save: off everywhere" / "on for: Beta".
- **Save handler:** stores the CSV (`'none'` when nothing is ticked, never `''`) and the clamped delay through `$saveSetting`, and writes `logActivity('app_setting.update', …)`. Plain-English success line: "Saved. Auto-save is on for: Beta. Other channels save only when someone presses Save."
- **Why per channel:** the three docroots share one database (rules #28/#41/#50 house shape). Without channels, ticking it on alpha would change production. The delay is shared.
- **API coverage:** add `'save_editor_autosave' => 'web_only:configuration-secrets'` to `tests/php/test-manage-action-api-coverage.php`.
- **How the browser reads it:** section 2.1. The editors read it once at boot; a change applies on the next page load.

## 4. How Save works in the v2 editor

1. Ctrl/Cmd+S, the Save button or the dialog's Save calls `coordinator.save()`, which joins `saveChain` (serial). The button locks and the status shows "Saving…".
2. **Phase `content`.** Tabs run in this fixed order, one after another, each tab's entries in insertion order: structure (components first: new sections need their ids before anything else) → metadata scalar fields (text, number, checkboxes, ordinary selects, origin city) → credits → links (`link_save_all`) → tags → alt titles → external IDs → arrangement → media annotations → the voices-panel queue (it releases as structure saves through `onComponentSaved`). Each call is one of today's api2 writes, unchanged on the server.
3. **Phase `registry`** runs only if `content` had no failures. It covers tune (`setSongTune`), copyright holder(s) (`setCopyrightHolder` / `setCopyrightHolders`), the work link (`setSongWork`) and then `autolinkWork` (after CCLI/ISWC are saved). These are the only calls that can create a tune, publisher or work, so creation happens only on Save.
   - A typed name that matches no picked item shows the hint "A new tune called "X" will be created when you save." under the box. This is the explicit "Create new X" of D-025 item 1; no extra button is needed.
4. **Phase `identity`** runs last, and only if both earlier phases had no failures. It is the songbook move and number change (`metadata_field_update` songbook/number), which can re-key the SongId (#1679). On a re-key, `onSongIdChange()` reloads the song under the new id. Running it last means no queued write can target a dead id.
5. Outcome:
   - All ok: "Saved 14:05 GMT", draft deleted.
   - Any failure: the failed entries stay queued; the status reads "Some changes were not saved. Press Save to try again." with each error toasted as today; the draft keeps them. Later phases are skipped and named in the message.
   - Transport failures are reported by `err.status` (rule #35).
6. **Auto-save on:** after `delaySeconds` of no new change, `autoSave()` runs phase `content` only. Registry and identity entries wait for a manual Save, the label says "Waiting for Save: tune, songbook", and the coordinator stays dirty.
7. **Song switch / New / Duplicate / Delete / leaving:** `guardAction()` → Save / Discard / Stay. Discard calls `discard()` on every pending-writes object plus the voices queue, and deletes the draft. Delete song discards rather than flushes (keeps #1851 FIX #1).
8. **Straight-away actions (settled, labelled in the UI "This happens straight away"):** these act on files, on other songs, or on the whole record, so they cannot sit in a browser queue:
   - media upload, delete, reorder and visibility;
   - counterpart link, unlink and dismiss suggestion;
   - revision restore;
   - duplicate song, delete song, bulk actions;
   - voice-part definitions and round edits on already-saved sections.
   They keep their own button and use the shared confirm dialog where a confirm exists today.
9. **The legacy editor (P10):**
   - `_autoSaveDelayMs` comes from the policy; when auto-save is off, `scheduleAutoSave()` returns at once.
   - When auto-save is on, it skips songs that still have a client draft id, and songs whose tune or copyright-holder text changed since the last save. Those wait for a manual Save, because `save_song_core.php` would run find-or-create.
   - `enqueueSave()` stays the serial chain.
   - It registers `modifiedSongIds` as an unsaved source in place of `warnBeforeUnload`, gets Ctrl+S, and `lastSaveTime` uses the formatter.

## 5. Local drafts and the new-song draft

- **Existing songs:** draft key `song:<SongId>`. It holds the coordinator's `snapshot()` (every pending entry with its `base`). On `loadSong()`, if a draft exists the Restore banner appears above the tabs; Restore calls each tab's `restore(entries)`, which re-renders the values. A re-key moves the draft to the new id.
- **New song (D-025 item 3):**
  - The New modal, the Guided wizard's finish and `runPrefill()` no longer call `createSong`. They open a **draft song**: `ctx.isDraft = true`, `songId = null`, store slices seeded (`song.Title`, `SongbookAbbr`, `Number`, the wizard's alt titles and seed components), draft key `song:new:<uuid>`.
  - A sidebar row "New song (not saved yet)" sits at the top.
  - Tabs that need a real id (media, voices, counterparts, revisions, export, external IDs) show "Save the song first to use this."
  - First Save calls the new api2 action **`create_song_from_draft`** (POST, `edit_songs`, same auth and CSRF as `create_song`). Body: `{songbook, title, number, snapshot:{song, components, credits, tags, links}, altTitles:[…]}`, the `ed2_buildSongSnapshot()` shape.
  - The server does it in ONE transaction: validate songbook → `ed2_allocateSongId` → `songInsertNewRow` → `ed2_applySongSnapshot($db, $songId, $snap)` → `songAltTitleAdd()` per alt title → `ed2_touchRevision(..., 'create')` → commit. Then `songbookRecomputeSongCount()` and `logActivity('song.create', …)`. Tune and holder find-or-create run inside the apply engine, so they happen on Save only.
  - The response is `{ok, songId, title, songbook}`. The client deletes the draft, swaps the sidebar row and calls `loadSong(songId)`. Any failure rolls everything back, so no half-made song is left; the draft stays and the error is shown.
  - The wizard's "number now taken" re-check moves to this Save. 409 means the number was taken meanwhile; that is a status code, not prose.
  - `createSong` stays in api-client only if another caller remains; otherwise it is removed and the guard (6.3) asserts zero callers.
  - On editor load, unsaved new-song drafts are listed in the sidebar with Restore and Delete.
- **Plain forms:** `data-draft="<scope>:<id|new>"` goes on the entity add/edit forms only: musician drawer (`musicians:<id|new>`, re-keyed on each open), tunes, publishers, works, songbooks, songbook-series, venues, organisations, my-organisations, licence-types, external-link-types and tags add/edit forms. Pages with dynamic rows register `restoreRows(name, count)` (musician drawer link, IPI, ISNI, other-id and alias rows; tune and work credit rows).

## 6. Inventories and guards (all tree-derived and mutation-proven, rule #34)

Every guard ships with a mutation log in its header: break the thing, watch the guard fail, restore it.

6.1 **`tests/test-no-native-dialogs.js`.**
- Walks `appWeb/public_html/**/*.{php,js}` (skipping `vendor/`, `editor/protos`, `editor/vendor`) and strips comments with `tests/lib/strip-source.js`.
- Flags call-position `confirm(` / `window.confirm(` / `alert(` / `window.alert(` (preceded by start, whitespace, an operator or `window.`, not `.foo.confirm(` methods) and inline `on\w+="…confirm(` attributes.
- The only allowed site is the fallback in `js/utils/confirm-dialog.js`, named by path.
- Lands in P12 for `alert`. The `confirm` half lands in P13 with a temporary baseline file that each P13 batch must shrink, and that P13c deletes.
- Mutations: add `alert('x')` to a fixture page; add an inline `onclick="return confirm()"`.
- `prompt(` is not covered (not decided); listed in section 8.

6.2 **`tests/test-unsaved-guard-coverage.js`.**
- Every `<form method="post">` (case-insensitive) in `manage/**/*.php` must carry `data-unsaved`, or `data-unsaved="off"` plus a non-empty `data-unsaved-reason`. Pure action forms (delete buttons, login, logout, setup) are "off" with a reason.
- Every `data-draft` form must also carry `data-unsaved`. Configuration and users pages must have no `data-draft`.
- `#mus-drawer-form` must call `rebaseline` (a source scan of the drawer's open path).
- Mutations: remove an attribute; add `data-draft` to configuration.php.
- `test-admin-global-wiring.js` already proves `window.iHymnsUnsaved` and `window.iHymnsConfirm` are loaded wherever they are read.

6.3 **`tests/test-editor-deferred-writes.js`.**
- Derives the WRITE methods from `manage/editor/v2/api-client.js` (`editorApi` entries built on `postJson`).
- Scans `v2/*.js` and the editor2.php inline module for each `api.<write>(` / `editorApi.<write>(`. Each must sit inside a `send` function passed to `queue(` or be on the straight-away list. That list is derived from a `STRAIGHT_AWAY_ACTIONS` export in `pending-writes.js`, so it is one list, not one typed beside the test.
- Registry writes (`setSongTune`, `setCopyrightHolder`, `setCopyrightHolders`, `setSongWork`, `autolinkWork`) must be queued with `phase:'registry'`; songbook and number with `phase:'identity'`.
- `createSong(` must have zero callers.
- No `SAVE_DEBOUNCE_MS` and no save `setTimeout` may remain in `v2/*.js`.
- Mutations: put back a direct `api.setSongTune(` on `change`; reintroduce a `SAVE_DEBOUNCE_MS` timer.

6.4 **Unit tests (jsdom):**
- `tests/test-save-policy.js`: missing, garbage and out-of-range values.
- `tests/test-unsaved-changes-core.js`: dirty detection over text, checkbox, multi-select and added rows; beforeunload only while dirty; Ctrl+S source choice; submit lock keeps the submitter value and blocks double submit; `pageshow` unlock; status label writes only on change.
- `tests/test-local-draft.js`: key shape, user scoping, expiry purge, denylisted fields never written, size cap, blocked storage, prefix sweep.
- `tests/test-editor-pending-writes.js`: failed entry kept, re-queue during flight kept, phase order, serial chain (a second save waits), auto-save runs `content` only, discard.
- `tests/test-confirm-dialog.js`: resolves true/false, Escape = cancel, delegation re-submits once, fallback only without Bootstrap.
- `tests/test-undo-delete.js`: no request before 10 s (fake timers), Undo cancels, `pagehide` commits with keepalive, a failed commit restores the rows.
- `tests/test-datetime-format.js`: forced zones `Asia/Kolkata`, `America/St_Johns` (half-hour offsets), `UTC`, no zone → "UTC" label; `upgradeTimes` idempotent; the observer upgrades appended nodes.

6.5 **PHP tests:**
- `tests/php/test-editor-autosave-setting.php`: clamp table; default off; each key literal appears in exactly one PHP file (the cross-site-sync technique).
- `tests/php/test-time-display-core.php`: ISO conversion table incl. microseconds and offsets; escaping; "UTC" label present.
- `tests/php/test-create-song-from-draft.php`: contract scan that the case uses `songInsertNewRow` + `ed2_applySongSnapshot` inside one `begin_transaction`/`rollback`, the entitlement and the 409 status, plus a real-database round trip if the PHP DB harness used by `test-account-export-core.php` is available.
- `tests/php/test-admin-json-action.php`: wants-JSON detection; the three delete cases branch on it.
- Extend `test-manage-action-api-coverage.php` for `save_editor_autosave`, and extend `test-editor-api2-contract.php` for the new action.

6.6 **Timestamp inventory: `tests/test-timestamp-render-sites.js`** (both the inventory method and the guard):
- (a) Instant names come from `appWeb/.sql/schema.sql`: every `TIMESTAMP`/`DATETIME` column name (about 55 today), plus the camelCase and snake_case forms (`createdAt`, `created_at`), plus every SQL `AS <alias>` whose expression names one of those columns, found per PHP file.
- (b) PHP render sites are `<?=`, `echo`, `print` and `htmlspecialchars(` within 80 characters of `['<name>']` or `->` `<name>`.
- (c) JS render sites are `textContent =`, `innerHTML`, `insertAdjacentHTML` and template literals that build HTML, reading `.<name>` or `['<name>']`, in `js/**` and `manage/**`.
- (d) Each hit must be wrapped by `ihymnsTimeHtml(` / `ihymnsTimeHtmlEpoch(` / `formatInstant(` / `timeElement(` / `renderSaveStatus(`, or appear on an allow-list (in the test, each with a reason) for non-display uses: `data-*` cursor attributes, hidden inputs, CSV builders, email bodies, `title=` attributes that already pair with a formatted cell.
- (e) A reverse guard: DATE-typed column names from schema.sql must never be an argument to the formatter, so no calendar date is ever shifted.
- The guard prints its full inventory (file:line) with `--list`, which is how P14 and P15 find their work.
- Mutations: unwrap one site; add a new fake `FooAt TIMESTAMP` column plus a raw echo in a fixture; pass a DATE column to the formatter.

## 7. Risks and data-loss edge cases

- **R1 Database clock not UTC.** No code sets `time_zone`. If a channel's MySQL session is not UTC, every converted time is off by that offset (activity-log hides this today by using `UNIX_TIMESTAMP`). P15 adds a read-only line to `/manage/diagnostics`: "Database clock vs UTC: +00:00" (`TIMEDIFF(NOW(), UTC_TIMESTAMP())`). **Stop condition:** if any channel shows non-zero, stop P14/P15 and report to the owner before converting.
- **R2 Failed saves were silently dropped** (`pending.clear()` before results). Fixed by keep-on-failure; covered by a test.
- **R3 Songbook re-key mid-save** would point queued writes at a dead id. Fixed by the identity phase running last and only when everything else succeeded.
- **R4 Registry junk rows** from typing pauses. Removed by the registry phase on manual Save only, even with auto-save on; the legacy editor holds back registry-dirty songs.
- **R5 Two tabs open on the same song.** Drafts are per browser, not per tab; the last writer wins on the server, as today. Restore shows fields whose server value changed since the draft (the `base` check). Not made worse.
- **R6 Plain-form Save then server error.** The draft is deleted on submit; if the page does not re-render the posted values they are lost. That is today's behaviour, not made worse; noted for a later "keep draft until success flag" pass.
- **R7 bfcache Back** restores locked buttons; unlocked on `pageshow`.
- **R8 Submitter value lost** when buttons are disabled; handled by the hidden copy.
- **R9 Undo window and crashes:** a crash in the 10 s window cancels the delete (the safe direction). Keepalive requests are capped at 64 KB; a delete body is tiny.
- **R10 Shared computer:** drafts are scoped by user id, purged for other ids, expire after 7 days, and are cleared on sign-out from either side.
- **R11 Storage full or private mode:** no draft and no crash; editing still works.
- **R12 Calendar dates shifted a day:** prevented by guard 6.6(e).
- **R13 New-song draft and number race:** the number is checked again at create time (409); the draft is kept.
- **R14 Big queues** (a long session with auto-save off) mean many sequential calls on Save. That is acceptable: each call is small, and the status shows progress "Saving 12 of 30…".
- **R15 Media and other straight-away actions** are not undone by Discard. They are labelled in the UI, and the Discard dialog says "Uploads and other actions marked 'happens straight away' are already saved."
- **R16 Parallel builds editing the same file:** waves are arranged so no two parallel phases touch the same file (section 8 lists them).

## 8. Build steps, in order

Retry limit: 2 attempts per step, then stop and report. Every step ends with tests green, a commit on the working branch, a CHANGELOG `[unreleased]` line, and the issue updated. User-facing steps also add help text in the same commit.

| # | Wave | Step | Model | Size | Files (main) | Tests | Docs |
|---|---|---|---|---|---|---|---|
| P1 | 1 | Auto-save setting: core, configuration card + `save_editor_autosave`, footer JSON, `save-policy.js` (nothing reads it yet) | Sonnet | S | `includes/editor_save_policy.php` (new), `manage/configuration.php`, `manage/includes/admin-footer.php`, `js/modules/save-policy.js` (new), `tests/php/test-manage-action-api-coverage.php` | `test-editor-autosave-setting.php`, `test-save-policy.js` | `manage/help.php` Configuration section, CHANGELOG |
| P2 | 1 | Confirm and choice dialog + delegation; footer sets `window.iHymnsConfirm`; app.js installs delegation | Sonnet | M | `js/utils/confirm-dialog.js` (new), `admin-footer.php`, `js/app.js` | `test-confirm-dialog.js` | CHANGELOG |
| P3 | 1 | Time formatter (PHP + JS + observer), PRECACHE entry; first adopters `manage/activity-log.php` (replace the #805 block) and `manage/editor/v2/revisions-tab.js` (`createdAt` sites 121, 366, 585, 634) | Sonnet | M | `includes/time_display.php` (new), `js/utils/datetime.js`, `admin-footer.php`*, `js/app.js`*, `service-worker.js.php`, the two adopters | `test-time-display-core.php`, `test-datetime-format.js`, extend `test-batch8-ui-helpers.js` | CHANGELOG |
| P4 | 2 | `unsaved-changes.js` + `local-draft.js` core, footer arming, login-page clear, `constants.js` key, account-data-owner prefix sweep | Sonnet | L | new modules, `admin-footer.php`, `manage/logout.php`, `manage/login.php`, `js/constants.js`, `js/modules/account-data-owner.js` | `test-unsaved-changes-core.js`, `test-local-draft.js`, extend `test-sign-out-clearing.js` | help: "Saving and unsaved changes" section; CHANGELOG |
| P12 | 2 | `alert()` → `window.iHymnsToast.show` (admin) or the module's existing app toast (public); fix the five `window.showToast` fallbacks; validation alerts become inline messages | Haiku | M | the alert files from section 1, EXCEPT `manage/musicians.php`, `tunes.php`, `publishers.php` and `editor/editor.js` (done in P11/P10) | `test-no-native-dialogs.js` (alert half) | CHANGELOG |
| P14 | 2 | Admin PHP timestamp sites → `ihymnsTimeHtml()` from the guard's `--list` | Haiku | M | the PHP files the guard lists (song-media, webhooks, organisations, deleted-songs, public-domain-review, requests, notifications, revisions, api-keys, my-organisations, users, …) | `test-timestamp-render-sites.js` (PHP half + DATE reverse guard) | CHANGELOG |
| P5a | 3 | `data-unsaved` / `data-unsaved="off"` + reason on all 33 pages; `data-draft` on the entity forms (not the musician drawer) | Haiku | M | `manage/*.php` forms only | `test-unsaved-guard-coverage.js` | CHANGELOG |
| P6 | 3 | `pending-writes.js` + coordinator; convert metadata text fields, structure text, credits, links, media annotations; status label, Ctrl+S, guarded song switch, existing-song draft + Restore | Sonnet | L | `manage/editor/v2/pending-writes.js` (new), `editor2.php`, `metadata-tab.js`, `structure-tab.js`, `credits-tab.js`, `links-tab.js`, `media-tab.js` | `test-editor-pending-writes.js`, `test-editor-deferred-writes.js` (first scope) | help: Song editor "Save, drafts, shortcut"; CHANGELOG |
| P15 | 3 | JS timestamp sites admin + public (`notifications.js`, `setlist.js`, `settings.js`, `devices.js`, `my-song-requests.js`, `service-projection.php` 1017, …) → `formatInstant`/`timeElement`; diagnostics "Database clock vs UTC" line (R1 stop condition) | Sonnet | M | listed files, `manage/diagnostics.php` | guard JS half | public `help/faq.md` time-zone line; CHANGELOG |
| P5b | 4 | Musician drawer (`rebaseline` on open, prompt on `hide.bs.offcanvas`, `data-draft`, `restoreRows`); tunes, publishers and works edit modals the same | Sonnet | M | `manage/musicians.php`, `tunes.php`, `publishers.php`, `works.php` | extend `test-unsaved-guard-coverage.js` | CHANGELOG |
| P7 | 4 | Checkboxes and selects queue; registry phase (tune, holder(s), work, autolink) + "will be created when you save" hint; identity phase (songbook, number); structure selects queue | Sonnet | M | `metadata-tab.js`, `structure-tab.js`, `editor2.php` | extend `test-editor-deferred-writes.js` | help; CHANGELOG |
| P10 | 4 | Legacy editor adopts the policy, unsaved source, Ctrl+S, holdbacks, formatter; its `alert`/`confirm` calls replaced here | Sonnet | S | `manage/editor/editor.js`, `manage/editor/index.php` | `test-editor-v1-autosave-policy.js` | CHANGELOG |
| P8 | 5 | Tags, alt titles, external IDs, arrangement, component add/delete/reorder queue; voices queue registered as pending; "happens straight away" labels on media, counterparts and revisions | Sonnet | M | `tags-tab.js`, `alt-titles-panel.js`, `external-ids-panel.js`, `arrangement-editor.js`, `structure-tab.js`, `voices-panel.js`, `media-tab.js`, `counterparts-panel.js`, `revisions-tab.js` | extend the deferred-writes guard to all v2 files | CHANGELOG |
| P11 | 5 | Toast action; `undo-delete.js`; `admin-json-action.php`; musician, tune and publisher deletes; local undo for links (drawer, v2 links tab) and credits (v2 credits tab); the three pages' own `alert`/`confirm` replaced | Sonnet | M | `js/modules/toast.js`, new modules, `musicians.php`, `tunes.php`, `publishers.php`, `v2/links-tab.js`, `v2/credits-tab.js` | `test-undo-delete.js`, `test-admin-json-action.php` | help; CHANGELOG |
| P13a | 5 | Admin PHP `confirm()` → `data-confirm` / `iHymnsConfirm` (not the editor, musicians, tunes or publishers) | Haiku | M | `manage/*.php` | `confirm` half of 6.1 with a shrinking baseline | CHANGELOG |
| P9 | 6 | `create_song_from_draft` + api-client method; draft mode in the shell; New modal, wizard and prefill open drafts; sidebar draft rows; remove `createSong` callers | Sonnet | L | `manage/editor/api2.php`, `v2/api-client.js`, `editor2.php`, `v2/new-song-wizard.js`, `v2/sidebar.js`, tab placeholders | `test-create-song-from-draft.php`, guard: zero `createSong(` | `api-docs.yaml` Editor API v2 section (new action, 409 meaning); help; CHANGELOG |
| P13b | 6 | `confirm()` in `editor2.php` and `manage/editor/v2/*.js` (after P9 lands, same files) | Haiku | S | editor files | baseline shrinks | CHANGELOG |
| P13c | 6 | `confirm()` in public `js/modules/*` and `js/app.js` (setlist, setlist-templates, export-ui, devices, settings, setup-bulk-runner, song-media-editor, card-layout); delete the baseline | Haiku | M | public modules | 6.1 now has no baseline | CHANGELOG |
| P16 | 7 | Docs pass (see the docs list below) | Haiku | S | docs only | — | — |
| P17 | 7 | Cross-tool review at High effort against every applicable standard, up to 3 rounds | (Codex or Opus) | M | — | — | — |

*P3 touches `admin-footer.php` and `js/app.js` only to add one call each; P1, P2 and P4 also edit `admin-footer.php`. Build P1, P2 and P3 in parallel on separate branches but merge them one after another (each footer change is a separate small block), or let P3 add its footer and app.js lines after P1 and P2 merge.

**Order rules:** P4 needs P1 and P2. P5a/P5b/P6/P10/P11 need P4. P7 needs P6; P8 needs P7; P9 needs P7 and P8. P14 and P15 need P3. P13b needs P9. P16 is last. At most 3 phases run at once, and no two parallel phases share a file. The waves above meet both conditions.

**Docs every step must update:** CHANGELOG `[unreleased]` (developer wording, issue numbers). The plain-English steps in the help column go in `manage/help.php` (the guard `test-admin-help-coverage.php` keeps sections present).
- P16 adds a `WHATS-NEW.md` entry with no technical words, for example:
  - "Your changes now wait until you press Save (or Ctrl/Cmd+S). If you try to leave with unsaved changes you're asked first, and a copy is kept on your device in case your browser closes."
  - "Times are shown in your own time zone."
  - "You can undo a delete for 10 seconds."
- P16 also updates `api-docs.yaml`: confirms `create_song_from_draft` from P9, and adds a note that API timestamps stay UTC.
- P16 also updates the public `help/troubleshooting.md` (time zone shown as UTC when the browser cannot report one) and `DEV_NOTES.md`.
- P16 adds two new `.claude/CLAUDE.md` rules:
  - **#58** "Editors save only on Save: one policy (`editor_save_policy.php`), one unsaved-changes module, one pending-writes queue with content → registry → identity phases, find-or-create only in the registry phase, drafts only in the browser" (guards 6.2/6.3).
  - **#59** "Every instant shown to a person goes through `ihymnsTimeHtml()` / `formatInstant()`; calendar dates never do; UTC is labelled" (guard 6.6).

## 9. Settled from the owner's principles (not asked; each reversible in one line)

1. Auto-save switches are per channel (Alpha/Beta/Production, off everywhere by default); the delay is shared.
2. Even with auto-save on, creating tunes, publishers and works, moving a song to another songbook or renumbering it, and creating a new song happen only on a manual Save.
3. Actions on files, on other songs or on the whole record (media, counterparts, revision restore, duplicate, delete, bulk, voice-part definitions on saved sections) still happen straight away and are labelled so; Discard does not undo them.
4. Registry deletes keep a confirm and also get Undo; link and credit removals get Undo only.
5. Emails, CSV/JSON downloads and API responses stay UTC (labelled); only what is shown on screen converts.
6. Local drafts cover the editors and the entity add/edit forms, never configuration or users pages.

**Owner questions:** none block the build. One stop condition is not a question: if `/manage/diagnostics` shows any channel's database clock is not UTC (R1), stop P14/P15 and report. **Out of scope, suggested follow-ups:** the 17 native `prompt()` calls (bulk tag in editor2.php and others) could use a shared text-input dialog; and the public and admin toasts could share one module.

### Critical Files for Implementation
- appWeb/public_html/manage/editor/editor2.php
- appWeb/public_html/manage/editor/v2/metadata-tab.js
- appWeb/public_html/manage/editor/api2.php
- appWeb/public_html/js/utils/datetime.js
- appWeb/public_html/manage/includes/admin-footer.php