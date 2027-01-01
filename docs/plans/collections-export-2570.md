# Collections: export for presentation software

**Issue:** #2570. **Decisions:** D-242 (build it, for staff on the Collections page), D-240 and D-241 (lines per slide), D-146 to D-151 (which songs may be exported), D-029 (label what is unproven). **Written:** 1 January 2027, by reading the code at `632b0fb6`. Nothing here has been run.

A Collection is a hand-picked group of songs from any songbooks. Inside the code it is called a catalogue, and stays so (rule #24). People only ever see "Collection".

## 1. Decisions for the owner
**None.** These are our readings of earlier decisions, not new owner decisions:

| Point | What we do | From |
|---|---|---|
| Who can export | Anyone who can open the Collections page (`manage_songbooks`; administrators by default). No public export. | D-242 |
| Which songs go in | The same check as the Song Editor's exports: administrators get every song; other staff get what their account or licence allows. Songs left out are named, with the reason, before a file is made. | D-146, D-149 |
| Songs in a switched-off songbook | Included if the check allows. The page already lets staff put them in a Collection. | #1765 |
| Deleted songs | Not in the file and not mentioned, as on the page now. | #1694 |
| Order | The order the page shows. The page has no way to reorder songs, and this does not add one. | |
| ProPresenter 7+ | Two choices: **songs only** (one bundle, as for a songbook) and **as a playlist** (as for a set list, named after the Collection). We do not know whether ProPresenter opens a bundle of several songs, or finds the songs in our playlists, so both say "Experimental". | D-029; tests T5, T7 and T8 in `propresenter7-fix-2296.md` |
| iHymns JSON | Not offered: it is for moving songs, not for presenting. | #2570 |

## 2. What exists and is reused

| Need | Already there |
|---|---|
| The songs, checked, 50 at a time | `POST /manage/editor/api2?action=export_songs`, called by `exportSongsFor()` in `manage/editor/v2/export-check.js` |
| Saying what was left out | `showLeftOut()` in `js/modules/export-left-out.js` |
| Every format's file | `buildSongbookExport()` in `js/modules/export-ui.js`; it loads the exporters itself |
| ProPresenter playlist | `loadPP7()` and `exportSetlistAsProplaylist()` |
| EasyWorship | `easyworship_export` in `api2.php` (one song or one songbook today) |
| Lines per slide and leftover line | `mountSlideLines()`, `slideLinesFor()`, `slideLinesNote()` |
| ProPresenter look and Album box | `mountPp7Options()` |

**Missing:** any API that lists a Collection's songs, EasyWorship for a Collection, and the screen.

**Do not** write a second song reader, export check, format builder or lines-per-slide box. **Do not** use the public `song_export`: it leaves out songs in switched-off songbooks.

## 3. The screen
Each Collection row gets an **Export** button beside the library-catalogue (MARCXML) one, disabled at 0 songs. It opens **one** pop-up shared by all rows. A drop-down menu would be cut off by the scrolling table.

The pop-up holds: "Export “Christmas”", a Format list, Lines per slide, the ProPresenter choices (only for the two ProPresenter 7+ entries), a progress line, an error line, Cancel and Export.

Formats, in order: OpenSong; OpenLyrics / OpenLP; ProPresenter 6; ProPresenter 7+, songs only (Experimental); ProPresenter 7+, as a playlist (Experimental); VideoPsalm; FreeShow; Proclaim (Experimental); ChordPro; EasyWorship (Experimental).

**What happens on Export**
1. Get the Collection's song list (step 1's new API).
2. At 500 songs or more, ask first.
3. `exportSongsFor(ids)`, showing "Checking songs… 150 of 420".
4. If anything was left out, `showLeftOut()` with the titles. Stop if nothing is left.
5. Make the file. Every format except EasyWorship is built from the songs of step 3 only.
6. Close the pop-up and say what was made, `slideLinesNote()`, and for ProPresenter `howToOpen`. On failure, keep it open with a plain message chosen by HTTP status (rule #35).

File names use the Collection's title: "Christmas.zip", "Christmas [Bundle].probundle", "Christmas.proplaylist". Song file names already carry the songbook's short name, so song 5 from two books cannot clash.

## 4. Build steps
Sonnet, medium effort, one commit each, tests in the same commit, each new check proved able to fail (rule #34). Opus reviews after step 4, then the usual review by another AI tool. No database change. Steps 1 and 2 touch `api.php` and `api2.php`: start once the merge work (#2508) in `api.php` is committed.

### 1. List a Collection's songs
- `includes/catalogue_admin.php`: one constant for the order (`SortOrder`, then title, then song id), and `catalogueAdminVisibleSongs($db, $id)` giving `[{id, title}]` through `songVisibleSql()`. Mark it `@disabled-visible` with the reason. The file already has its public-domain exemption. Backtick every name in the SQL. Use the constant in `catalogues.php`'s own song query too, so page and file cannot disagree.
- `api.php`: `GET admin_catalogue_songs&id=N` gives `{ok, collection: {id, title, slug}, songs: [{id, title}]}`. Same gate as its sister actions (`manage_songbooks`). 400 bad id, 403, 404 unknown, 503 no table. Sent `private, no-store`. It returns titles only, never words.
- `api-docs.yaml` entry.
- *Tests:* add it to the lists in `test-api-coverage-batch4bi.php`; `test-pd-scope-guard.php` and `test-api-gate-parity.php` still pass. New `tests/php/test-collection-export.php` on a real database, using `lib/live_http_harness.php`: order; deleted song absent; switched-off songbook's song present; signed-out person and plain editor refused; unknown id 404.

### 2. EasyWorship for a Collection
- `api2.php` `easyworship_export`: accept `catalogue_id` as well as `id` and `abbr`. For it, also require `manage_songbooks` with `ed2_requireEntitlement()`. The list comes from step 1's function, never from the browser.
- `songbook_export_bundle.php`: a small function that yields those songs 50 at a time through `exportLoadSongs(SongData::forAdmin(), …)`. They then go through `editorExportAllowedPages()` as now. An administrator's songs skip that check, so drop the "missing" and "unreadable" place-holders here and count them in `X-Left-Out-Count`. Allow 300 seconds, as the songbook export does.
- The file is named after the Collection. Update `api-docs.yaml` and the action list at the top of `api2.php`.
- *Tests:* in `test-export-scope-staff.php`, a Collection route: an administrator gets all the songs; a plain editor is refused; an editor **given** `manage_songbooks` gets only the songs they may export; 2 lines per slide changes the file. `test-easyworship-export.php`, `test-editor-api2-contract.php` and `test-editor-api-write-method.php` still pass.

### 3. Small changes to shared parts
Every existing caller must behave exactly as now.
- New `includes/export_formats.php`: the format names now typed inside `includes/partials/export-menu.php`. The partial and the new pop-up both read it.
- `export-ui.js`: `confirmLargeExport(count, what = 'songbook')`, so it can say "collection"; `buildSongbookExport()` uses `extraOptions.onProgress` when given. Its own progress message is silent on admin pages, which do not have `window.iHymnsApp`.
- `pp7-options.js`: `showFor.value` may be a list, so the panel shows for both ProPresenter 7+ entries.
- `export-check.js`: `exportSongsFor()` takes an optional `onProgress(done, total)`, and a failed check carries the HTTP status (`err.status`); today it is only in the sentence.
- *Tests:* `test-export-ui.js`, `test-pp7-export-buttons.js`, `test-songbook-list-export.js`, `test-pp7-looks.js`, `test-editor-export-check.js`, each with a case for its new option and its old behaviour.

### 4. The button and the pop-up
- `manage/catalogues.php`: the button (Collection's id, title and count in `data-` attributes, title in its spoken name) and the one pop-up. Show the button only to people the editor API also accepts (`hasRole(…, 'editor')`), so nobody gets a button that always fails.
- New `js/modules/collection-export.js`, loaded as a module with a version in its address, doing section 3:
  - Most formats: `buildSongbookExport({songs, songbook: {name: title}}, '', key, slides.lines, count, {slideLeftover: slides.leftover, onProgress})`. Left-out songs were already shown, so do not pass `leftOut`.
  - Playlist: give `exportSetlistAsProplaylist()` the title and the **allowed** songs' ids, in order.
  - EasyWorship: fetch the file instead of opening a link, so a refusal shows in the pop-up. If `X-Song-Count` is lower than the number allowed, say how many could not be added.
  - Messages through `window.iHymnsToast`. Titles set as text, never as HTML. Export is disabled while working; closing the pop-up part way means no file is saved.
- *Tests:* new `tests/test-collection-export.js`: every format in the list reaches a builder with the number **and** the leftover; two Collections opened in turn export the right one; a left-out song is not in the file or the playlist; everything left out makes no file; 401, 403, 429 and 500 wording; closing part way saves nothing. `test-slide-lines-screens.js` finds the new screen by itself: add it to the "known" list. Also `test-manage-action-api-coverage.php`, `test-unsaved-guard-coverage.js`, `test-no-native-dialogs.js`, `test-icon-button-names.js`, `test-polish-guard.js`.

### 5. Words and records
`manage/help.php` (Collections section: how to export, who can, why a song may be left out), `wiki/Import-&-Export-Fidelity.md`, `CHANGELOG.md`, `PROPRESENTER-TESTING.md` (add a Collection bundle and playlist; correct its out-of-date line saying playlists cannot be imported). `WHATS-NEW.md`, one line: "**For administrators: export a Collection**: send a whole Collection to your presentation program from the Collections page." Update #2570 and #2439, and `docs/HANDOFF.md`. The Apple and Android logs need nothing.

**By hand, NOT RUN until done:** a small Collection with songs from two songbooks, at 2 lines per slide, in the real ProPresenter (bundle and playlist), OpenLP, OpenSong, FreeShow, VideoPsalm, EasyWorship and Proclaim. In VideoPsalm, check that two songs with the same number both appear: its one file holds them all. VoiceOver, keyboard only, touch, and a phone-width screen.

## 5. Release
Release with or after the lines-per-slide work (#2569), never before it.

## 6. Found, not part of this
- The public Export menu lists Proclaim without "Experimental", which D-029 asks for. File an issue.
- The Collections page shows the raw words `curated` and `admin_only` as visibility. File an issue.
- If ProPresenter does not open a bundle of several songs (T5), songbooks and Collections both change to a `.zip` together, as `propresenter7-fix-2296.md` step 7 says.
