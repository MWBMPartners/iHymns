# Lines per slide: a church default, your usual, or just this time

**Issue:** #2569. **Decisions:** D-240 (extends #1065), D-241, D-242. **Pattern followed:** the ProPresenter Album box (D-197, #2486, `propresenter-album-text-2296.md`). **Written:** 1 January 2027, by reading the code and running the real exporters. Steps 1 to 4 are built; see section 4a for what D-241 adds.

"Lines per slide" means: cut each verse or chorus into slides of at most that many lines. "Whole section" means one slide per verse or chorus, as now.

## 1. Decided by the owner
Both on 1 January 2027, after this plan was first written.

- **D-241, a leftover line:** what happens to it is a setting, and the strict count is the default. Section 3a says how; section 4a says what it changes in each step.
- **D-242, Collections:** they get a presentation export straight after this work, as a separate piece for staff on the Collections page. It uses the same control, so it gets the number and the leftover setting with it.

## 2. What is true today
Proved by running the exporters at 0 and 2 lines on one song with chords, notes, a blank line and marked singing groups.

| Format | Does the number work? |
|---|---|
| ProPresenter 7 (song, bundle, songbook, set list) | **Yes.** 4 slides became 11. Chords and notes stayed on the right lines. Re-import gives whole sections back. |
| ProPresenter 6 | **Yes**, and re-imports whole. |
| FreeShow, VideoPsalm, EasyWorship | **Yes in the file.** Not tried in the real VideoPsalm or EasyWorship. Re-import gives many short sections. |
| OpenLyrics / OpenLP | **No real effect.** The file changes, but OpenLP joins the pieces again. |
| OpenSong | **Almost certainly no effect.** We write an empty line; OpenLP's OpenSong reader skips empty lines and expects `\|\|`. |
| OpenLyrics and OpenSong, lines marked for a singing group | **Never split**, on purpose (#2071). |
| Proclaim | **Ignored.** Same file either way. |
| ChordPro | Ignored, correctly: a musician's chord sheet has no slides. |

The screens also disagree: the public Export menu and set list offer 0, 2, 4, 6 or 8 and forget the choice; the editor has a 0 to 20 box and remembers it; the editor's "Export selected songs" and "Export a whole songbook" boxes **use that remembered number without showing it**. There is no church or account setting. The Apple and Android apps have no presentation export. The public site (`main`) has no picker on its song and songbook menus yet; it is on alpha and beta.

## 3. How it will work

**Which number is used.** The first of these that exists:
1. **Just this time:** what is showing in the export box. It lasts until the page is left, as now.
2. **My usual:** saved by the person.
3. **My church's default.**
4. Whole section on one slide.

**"Not set" is not the same as "whole section".** Not set follows the church. Choosing "Whole section" is a real choice and beats the church. A church can choose it too.

**More than one church.** Same number: use it. Different numbers: do not guess. Export whole sections, say why, and offer "Follow Hope Church (2 lines)" or "Follow Grace Church (4 lines)". The answer is remembered, and follows that church if its number changes. If the person leaves the church, go back to "not set".

**No lock for churches.** D-197 asked only for a default. One person may need 2 lines for the stream and whole verses for the hall, which a lock would stop.

**The box.** One shared control, everywhere: "My church's setting (2 lines)", "Whole section", then 1 to 8. A saved number above 8 (up to 20) is shown as an extra choice. Under it, where the number comes from, and a **Make this my usual** button when it differs. The finishing message says what was used ("2 lines per slide, from Hope Church").

**Where to cut, the same in every format.** One function works out the slide ranges for a section; each format only writes them.
- Lines, chords, notes and singing groups are cut with the same ranges, so nothing moves to another line.
- When splitting, an empty line ends the slide and is not shown or counted. An empty line that carries a chord or note is kept. With "Whole section", nothing changes: output must stay byte for byte as it is now.
- A singing group that runs over a cut is named again on the next slide. This replaces "never split" from #2071, because D-240 covers every export.
- Custom section names still never go into the files (rule #45).
- Translations are not exported by any of these formats, so there is nothing to keep together. If they are added, a line and its translation count as one line and stay together.

**Bringing files back in.** ProPresenter and OpenLyrics must come back as whole sections. An empty line used as a cut does not come back. FreeShow, VideoPsalm, EasyWorship and Proclaim files do not say which slides belong together. Joining "two choruses in a row" would be a guess and could damage a song, so we do not; the help page says to use "Whole section" for a file meant to be brought back in.

**Offline.** The saved choice is on the device. If the church's default cannot be read within three seconds, export whole sections and say so.

**Storage.** No database change.
- **Church:** `linesPerSlide: {"lines": N}` (0 to 20) beside `pp7Album` in `tblOrganisations.ExportDefaultsJson`.
- **Person:** new account setting `export.linesPerSlide`: nothing, `{"mode":"own","lines":N}` or `{"mode":"org","org":ID}`. Settings list version 6 becomes 7. Web only.
- **Old editor number** (`ihymns_export_lines_per_slide`): not carried over and never read (D-244). Editors choose their number once with "Make this my usual". Sign-out still clears it.
- It can name a church, so it is personal: cleared at sign-out with the other personal data, never in the cookie shared between sites (rule #52). The account download includes it already, as it holds all saved settings.

**API (rule #48).** `my_organisations` also sends `exportDefaults.linesPerSlide`. `org_admin_settings_update` accepts `linesPerSlide`, `pp7Album` or both (today it refuses anything but `pp7Album`), checks everything before saving anything, and sends back what was stored. `easyworship_export` refuses numbers outside 0 to 20. All in `api-docs.yaml`.

## 3a. The leftover line (D-241)

| Choice | Stored as | 5 lines at 2 | 5 at 4 | 7 at 4 |
|---|---|---|---|---|
| **On its own slide** (default, strict count) | `strict` | 2, 2, 1 | 4, 1 | 4, 3 |
| **Share lines out evenly**, never above the number | `even` | 2, 2, 1 | 3, 2 | 4, 3 |
| **Add it to the last slide** | `join` | 2, 3 | 5 | 4, 3 |

- **`join` acts only when exactly one line is left alone**, so a slide is never more than one line over. Two or more leftover lines make their own slide.
- **`even`** uses as few slides as the strict count and puts the longer slides first.
- Where an empty line ends a slide (section 3), the lines before and after it are worked out separately.
- At 1 line per slide or "Whole section" there is never a leftover, so the setting is ignored and not shown.

**Same three levels, travelling with the number.** The code gives no reason to differ. Number and leftover are one choice: whichever level supplies the number supplies the leftover. So "2 lines, joined" from a church never mixes with a person's own 4. Picking another number in the export box keeps the leftover then in force.

**Churches with the same number but different leftovers:** use the number with `strict`, and do not ask. That never goes above what they agree on. Someone following one church gets that church's choice.

**Storage.** One optional key, `leftover`, beside `lines`; missing means `strict`, and `strict` is not written. Everything saved already stays valid, with no database change.
- Church: `linesPerSlide: {"lines":2,"leftover":"join"}`.
- Person: `{"mode":"own","lines":2,"leftover":"join"}`. `{"mode":"org"}` never carries it.

**On screen.** In the export box: one closed line under the number, shown only at 2 lines or more: "Leftover line: on its own slide". Opening it (a plain `<details>`) gives the three choices, each with an example worked out for the number picked, such as "Add it to the last slide (5 lines: 2, 3)". Settings and My Organisations show the list open. "Make this my usual" saves both. The finishing message mentions the leftover only when it is not `strict`.

## 4. Build steps
Sonnet, medium effort, one commit each, tests in the same commit, each new check proved able to fail (rule #34). Opus reviews after steps 5 and 9, then the usual review by another AI tool.

### ProPresenter first
1. **The rules, no screens.** New `manage/editor/slide-lines.js`, a plain script like `pp7-looks.js`: `LIMITS`, `normalise(value)`, `resolve({once, saved, churches})` giving `{lines, from, church, ask}`, and `slideRanges(lines, cells, n)`. Move the church loader out of `pp7-looks.js` so both settings share one request. *Test:* new `tests/test-slide-lines.js` (order of levels; not set against whole section; two churches same, different, left, unreadable; 5 at 2; empty lines; n of 1, 20 and 21).
2. **ProPresenter 7 uses it.** `chunkLines()` and `chunkParallel()` in `propresenter-export.js` cut by `slideRanges()`. *Tests:* `test-propresenter-export.js`, `test-pp7-slide-notes.js`, `test-pp7-roundtrip.php` at 0, 1, 2 and 4. Whole-section output unchanged. Keep test files independent of our exporter where D-029 and rule #47 require it.
3. **One control on every screen.** New `js/modules/slide-lines-control.js`, used by the Export menu (`export-menu.php`, `export-ui.js`), the set list (`setlist.js`), the editor (`v2/export.js`) and both editor boxes (`v2/book-export.js`, `editor2.php`), which now show it. The Export menu is in a page copy shared by everyone, so the script fills in the person's choice, never the server (rule #6). Keyboard and screen-reader labels. For ChordPro and, until step 8, Proclaim say "does not use slides" or "not available yet". *Tests:* `test-export-ui.js`, `test-pp7-setlist-export.js`, `test-pp7-export-buttons.js`, `test-v2-export-menu-formats.js`, `test-songbook-list-export.js`; and a check that finds every screen calling an exporter and fails if one lacks the control.
4. **My usual, saved to the account.** `profile_registry.php`, `constants.js`, `profile-sync.js`, `account-data-owner.js`, and the Apple copy `profile-schema.json` (data only, no Swift change). A line in Settings, Exporting. `privacy.php`: "your ProPresenter Album choice" becomes "your export choices". *Tests:* `test-profile-registry.php`, `test-profile-registry-lockstep.js`, `test-sign-out-clearing.js`, `test-settings-badges.js`, `test-settings-page-badges.php`, `test-privacy-page-promises.php`, and a new sync test modelled on `test-pp7-album-sync.js`.
5. **The church default.** `org_export_defaults.php` stays the only reader and writer. Saving now reads and writes inside one locked transaction, so two settings saved together cannot wipe each other. A field on My Organisations with Save and Remove, both logged; `api.php`; `api-docs.yaml`. *Tests:* `test-org-export-defaults.php` (real database: a member or another church's admin is refused; saving one setting keeps the other), `test-manage-action-api-coverage.php`, and a new levels test modelled on `test-pp7-album-levels.js`.

**ProPresenter can be released here.** Before that, by hand: open a 2-line song, songbook and set list in the real ProPresenter.

### Then the other formats that exist
6. **ProPresenter 6, FreeShow, VideoPsalm, EasyWorship.** Cut by `slideRanges()` in `format-export.js`; the same rule in PHP in `easyworship_export.php`, with one shared list of examples that both the JavaScript and PHP tests read. *Tests:* `test-interchange-roundtrip.php`, and a new EasyWorship test (none exists by that name).
7. **OpenLyrics / OpenLP and OpenSong.**
   - *OpenLyrics:* end each slide except the last with `<p style="page-break-after: always;"/>` inside `<lines>`. That is OpenLP's own "forced split" (in its source since 2.9.5; 2.4 has no such code). The standard's `break="optional"` is **not enough**: OpenLP then splits only when the words do not fit. This element is not in the OpenLyrics standard, so write it only when splitting, and do not write both. Our reader must treat it as a line break, not join two lines.
   - *OpenSong:* put `||` at the end of the slide's last line. Our reader must learn `||` and `|`. OpenLP treats `||` as "split only if needed", so the help page sends OpenLP users to OpenLyrics.
   - Singing groups as in section 3. *Tests:* `test-openlyrics-export-parts.js`, `test-export-voice-markers.js` (both assert "never split" today), `test-interchange-roundtrip.php`.
8. **Proclaim.** `buildProclaim()` takes the number and puts an empty line between slides. Keep it marked Experimental: we could not confirm Proclaim's rule.
9. **Words and records.** `help.php`, `manage/help.php` (its format list is out of date), `help/exporting.md`, `help/setlists.md`, `help/settings.md`, `CHANGELOG.md`, `WHATS-NEW.md`, wiki, #2569. What's New, with each step as it lands:
   - Steps 2 to 4: "**Choose how many lines go on each slide**: set your usual number once and every export uses it, or change it for one download."
   - Step 5: "**A church can set the number for everyone**: members' exports follow it unless they choose their own."
   - Steps 6 to 8: "**More programs split slides properly**", naming only those tried for real.
   - The Apple and Android logs need nothing: they have no such export.

**By hand, NOT RUN until done:** real ProPresenter, OpenLP, OpenSong, FreeShow, VideoPsalm, EasyWorship and Proclaim; VoiceOver, keyboard only and touch.

## 4a. What D-241 changes in each step
Additive. Steps 1 to 4 are already committed (`beb9d916`, `7e0982e9`, `b4b37c1b`, `4007cbca`), so their part is one new commit, **4a**, before step 5.

| Step | Change |
|---|---|
| **1** (in 4a) | `slide-lines.js`: add `LEFTOVERS = ['strict','even','join']`. `normalise()` keeps a known `leftover` on `own` at 2 lines or more, and treats an unknown one as `strict`. `churchesFrom()` reads it. `resolve()` also returns `leftover`. `slideRanges(lines, carried, n, leftover)` already takes the argument (`75d9a5f8`); add `even` and `join` to its `slideSizes()`. Without the argument the result is exactly as now. *Test:* the table in 3a, empty lines, same number with different leftovers. |
| **2** (in 4a) | `propresenter-export.js`: new option `slideLeftover`, passed to `slideRanges()` wherever `linesPerSlide` is. *Test:* each choice, with chords and notes on the right lines, and a round trip. |
| **3** (in 4a) | `slide-lines-control.js`: the `<details>` line; `slideLinesFor()` also returns `leftover`; the "Make this my usual" comparison includes it. Every caller passes it on: `export-ui.js`, `setlist.js`, `editor2.php` (two boxes), `v2/export.js`, `v2/book-export.js`. *Test:* extend `test-slide-lines-screens.js` so a caller that passes the number without the leftover fails. |
| **4** (in 4a) | Add `'leftover' => enum strict, even, join` to the shape of `export.linesPerSlide` in `profile_registry.php`, and to the Apple copy. **Stay on version 7:** it has not been released. The check refuses any key it does not know, so this must land before version 7 reaches `alpha`; after that it needs version 8. The `maxBytes` of 128 is enough. *Test:* `test-slide-lines-sync.js` and the lockstep test. |
| **5** | `org_export_defaults.php` accepts the optional `leftover` and refuses an unknown word. A second list on My Organisations. `my_organisations`, `org_admin_settings_update` and `api-docs.yaml` carry it. |
| **6** | `format-export.js` passes it on. `easyworship_export.php` has the same three rules, checked against the shared examples; `easyworship_export` takes `slideLeftover`, described in `api-docs.yaml`. |
| **7, 8** | Pass it to `slideRanges()`. Nothing else. |
| **9** | One sentence in each help page. What's New, added to the first bullet: "You can also choose what happens to a line left over." |

## 5. Formats not built yet: expected behaviour only
MediaShout (#1061), G-Presenter (#1087) and any later slide format: use the shared control and the same order of settings, cut with `slideRanges()` (number and leftover), mark the cut in the way that program really obeys (proved in the program), and add a test that the number changes the slides.

## 6. To file as issues, not part of this
- Presentation export for Collections (D-242), next after this work.
- `admin_export` in `api.php` has its own older OpenSong and VideoPsalm writers that ignore this setting. No caller was found in this repository. Retire it or point it at the shared writers.
