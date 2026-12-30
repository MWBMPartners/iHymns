# ProPresenter export: what the Album box says (#2486, part of #2296)

Written 2026-12-30 by an Opus planning agent from the real code. **Status: steps 1 to 8 built 2026-12-30; steps 1 to 3 checked (no serious fault); steps 4 to 8 not yet reviewed or tried in a real browser or ProPresenter; step 9 waits on #2487.**

Decisions followed, not re-asked: D-197 (this feature), D-170 (blank unless switched on), D-169 (translators and Notes), D-146 to D-152 (what may be exported), D-017 to D-020 (public-domain rule).

**In short:** when the Album box is on, its text is made from **tags** put in order, such as songbook name, abbreviation and song number. Each tag carries its own punctuation, so an empty tag takes its brackets or "#" away with it. People pick a ready-made style or arrange the tags themselves, by dragging or with buttons, and see the result as they go. A church can set a default, each person can set their own, and one export can be different.

**Words used here**
- **Tag:** a stand-in for a detail of the song, such as its number.
- **Part:** one item in the row: a tag with its punctuation, or a piece of fixed text.
- **Church default:** the choice an organisation's administrator sets for its members.
- **Usual choice:** what one person has saved for themselves.
- **Just this time:** a choice used for one export and then forgotten.

## 1. What is there today
- The tick is `albumSongbook` in the browser's saved ProPresenter options (`ihymns_pp7_options`, `manage/editor/pp7-looks.js`). The panel is `js/modules/pp7-options.js`, used by the song, songbook and set-list menus and the Song Editor. The exporter reads the saved value itself (`withSavedOptions()` in `propresenter-export.js`), and `albumText()` builds the fixed "name, no. number".
- None of this is on alpha, beta or main yet, so nobody has a saved tick to protect. A tick on a test device is read as "on" with the standard style.
- **Fault to fix on the way:** in the Song Editor, `v2/export.js` has no songbook name to hand and uses the abbreviation instead, so the box would say "MP, no. 1008".
- No Apple or Android code makes ProPresenter files.

## 2. Settled from the owner's words and principles (our reading; easy to change)
1. **Blank for everyone until switched on.** Only a person, or their church's administrator, turns it on.
2. **A church default covers on/off as well as the wording.** The answer says "this" should be configurable as an organisation default. A member can always change it or turn it off. There is no lock, because the answer asks for a default.
3. **Order:** just this time, then the person's usual choice, then the church default, then blank.
4. **Two churches with different defaults:** we do not guess. The box stays blank and the panel asks which church to follow.
5. **Standard style:** the owner's first example, `Mission Praise (MP) #1008`.
6. **"Release album" is not offered until we hold album titles** (section 4, #2487). A tag that is always empty would look broken.

## 3. How the text is made
A saved choice is a list of parts, never a sentence with codes in it, so nothing has to be taken apart again later.

| Field | Meaning | Example |
|---|---|---|
| `k` | the tag, or `text` for fixed text | `songbook.abbr` |
| `join` | goes between this part and whatever was written before it | a space |
| `before`, `after` | wrapped round the value | `(` and `)` |
| `v` | the words, for a `text` part only | `Hymnal` |

Rules, in order:
1. Look up the tag's value, turn line breaks and tabs into spaces and trim it.
2. **An empty value drops the whole part**: its join, before and after go with it. No stray brackets, "#", "No." or comma.
3. The join is written only if something has already been written, so the text never starts with a separator.
4. If the choice has at least one tag and every tag is empty, the box is left blank, even if there is fixed text. A choice of fixed text alone is written as it stands.
5. A number of 0 or none counts as empty.
6. The result is cut at 255 characters, never through the middle of a character. ProPresenter's own limit is not known (NOT CHECKED; hand test).

Example, standard style: `songbook.name`; `songbook.abbr` with join " ", before "(", after ")"; `song.number` with join " ", before "#".

| Song | Result |
|---|---|
| Mission Praise, MP, 1008 | `Mission Praise (MP) #1008` |
| No number (the unnumbered collection) | `Mission Praise (MP)` |
| No songbook name | `(MP) #1008` |
| Nothing known | blank |

When the abbreviation is the same as the songbook's name and the chosen style also shows the name, the abbreviation counts as empty (as `ihymns_songbook_show_abbr()` already does on the site).

**Ready-made styles**
1. `Mission Praise (MP) #1008` (standard)
2. `Mission Praise (MP) No. 1008`
3. `Mission Praise, no. 1008` (today's wording)
4. `Mission Praise #1008`
5. `MP #1008`
6. `#1008 Mission Praise`
7. `Mission Praise`

**Limits:** 12 parts; `join`, `before` and `after` up to 12 characters each; fixed text up to 60; no control characters; 4 KiB in all, which is the server's limit for one personal setting. The builder says so in words when a limit is reached.

## 4. Tags and where each value comes from

| Tag | Shown as | Source | Ready? |
|---|---|---|---|
| `songbook.name` | Songbook name | `songbookName` | Yes; missing in the Song Editor (step 2) |
| `songbook.abbr` | Songbook abbreviation | the display abbreviation (`tblSongbooks.DisplayAbbr`), else the short code | Short code yes; display one must be added (step 2) |
| `song.number` | Song number | `number` | Yes; none for unnumbered songs |
| `songbook.publisher` | Songbook publisher | `tblSongbooks.Publisher` | Step 2 |
| `songbook.year` | Songbook year or edition | `tblSongbooks.PublicationYear` (free text) | Step 2 |
| `song.title`, `song.subtitle` | Song title, Subtitle | song | Yes |
| `song.tune`, `song.metre`, `song.key` | Tune, Metre, Key | song | Yes; taken off words-only exports by the server |
| `song.firstPublished` | First published | `firstPublishedYear` | Yes |
| `song.copyrightYears`, `song.copyrightHolder` | Copyright year(s), Copyright holder | song | Yes |
| `song.ccli` | CCLI song number | `ccli` | Yes |
| `song.id` | iHymns reference (`MP-1008`) | `id` | Yes |
| `release.title`, `release.year` | Release album, its year | **not held anywhere** | No: step 9 |

**The song's release album title does not exist in our data.** A song holds only a barcode (`tblSongs.Upc`) and recording or release identifiers (`tblSongExternalIds`). The description of `lyrics_ingest` lists an `album` field, but no code reads it, so a title that is sent in is dropped. Step 9 says what it takes.

A song has one home songbook, and that is the one used. The table for songs in several books exists but nothing reads it yet.

## 5. Three levels: who sets what, and where it is kept

| Level | Who | Kept in | Set where |
|---|---|---|---|
| Just this time | anyone exporting | memory of that page only | the builder's "Use just this time" |
| Usual choice, signed in | the person | their account, through the existing settings sync; copy in the browser | the builder's "Save as my usual", and Settings |
| Usual choice, signed out | anyone | this browser only | the same |
| Church default | the church's own owner or admin, and site admins (`userCanActOnOrg()`, as for its other settings) | `tblOrganisations.ExportDefaultsJson` | `/manage/my-organisations`, and the API |

**A person's saved choice** is one of: nothing saved (follow my church if it has a default, else blank); `off`; `own` with parts; `org` with the number of the church to follow. If they leave that church, or it clears its default, it counts as nothing saved.

- New browser key `ihymns_pp7_album`, named in `js/constants.js`. New registry entry `export.pp7Album` (type `json`, web only, following the account, not in the shared cross-site cookie), schema version 6. A tag key is checked by pattern, not by a fixed list, so an older page does not throw away a choice that has a newer tag; an unknown tag writes nothing and shows as "Not available here".
- It can hold a person's own words and their church, so it joins `PERSONAL_DATA_KEYS` and is set aside at sign-out.
- Where the settings sync is switched off on a site, the choice stays in that browser. The panel does not claim otherwise.
- "Just this time" is used by the next ProPresenter download, then forgotten. If that download fails, it is kept for the retry.

**Church default column:** one JSON column, `ExportDefaultsJson`, holding `{"pp7Album": {"on": true, "parts": [...]}}`. Church defaults for other export choices can go in it later with no further database change.

**Signed out:** everything works except the church default. **Church default cannot be read** (server trouble): the export still goes ahead with the box blank, and the finishing message says so.

## 6. The screens
**Export menu.** Under the tick "ProPresenter: fill in the Album box": the result for this song, where it came from ("Your usual choice", "Set by St Mary's", "Just this time"), and a **Change** button.

**The builder** is a dialog opened from that button. It is not placed inside the menu, which is too narrow and closes too easily.
1. **Preview** at the top, for the song on the page, or an example song elsewhere. Below it, the same for a song with no number, so people see what happens when something is missing.
2. **Styles:** the ready-made list as radio buttons, each showing its real result, then "Make my own". Most people stop here.
3. **Make my own:** the row of parts, and "Add" with the tags grouped as Songbook, Song and Text.
4. Choosing a part opens its options in plain words: "Before it", "After it" and "Between this and the one before". Number offers `#1008`, `No. 1008`, `no. 1008`, `1008` and "Something else".
5. Buttons: **Use just this time**, **Save as my usual**, Cancel. Members of a church with a default also get "Follow St Mary's".

Closing with unsaved changes asks first, using the shared dialog. Settings gets the same builder under a new "Exporting" item, without "just this time". The church page gets it with "Save as our church's default" and "Remove".

**Working without dragging (WCAG 2.2 AA)**
- The parts are an ordered list. Each has real buttons: options, move earlier, move later, remove. Dragging is an extra, so 2.5.7 is met.
- After a move, focus stays on the same button of the same part, or its opposite when that one becomes unavailable. After a removal, focus goes to the next part, else "Add". The arrangement editor's `move()` is the pattern.
- Each change is spoken once through `js/utils/announce.js`: "Song number moved to 2 of 3. Mission Praise #1008". The preview is not a live region as well, or it would be read twice.
- Names say what and where: "Move Song number earlier". Spaces and punctuation are named in words ("a space", "open bracket").
- Buttons at least 44 by 44 pixels on touch screens. The row wraps at 320 pixels and at 400% zoom. Nothing depends on colour. Drag movement respects Reduce motion.
- The dialog traps focus, closes with Escape and returns focus to the Export button. That button is used because the menu holding "Change" has closed.

**What is reused**
- **SortableJS** (already in the site, works by touch): its loader sits inside `card-layout.js`. Move it to `js/utils/sortable-loader.js` and have both use it.
- `announce.js`, `confirm-dialog.js`, `unsaved-changes.js`, and the keyboard pattern from `manage/editor/v2/arrangement-editor.js`.
- No tag builder exists in this project. MeedyaDL's `TemplateBuilder` gives the idea (chips, an add menu, a preview). It is React and works on text with codes in it, so no code is taken. It is MIT-licensed if that ever changes.
- The new `js/modules/tag-builder.js` knows nothing about ProPresenter: it is given the tags, the styles and a preview function. File names could use it later.

**Apple and Android apps:** nothing to build, since neither makes ProPresenter files. The saved choice and the church default are available through the API if one ever does. The Apple copy of the settings list must still be refreshed, because a test compares them.

## 7. Safety
- Tags are looked up in a fixed list. Nothing typed is ever run or used as a name to look up in an object other than that list.
- All text goes to the page with `textContent`, never as HTML, including a church's text shown to its members. In the file it is a plain text field.
- The server checks a church default in full (known tags, limits, no control characters) before saving, returns what it stored, and records the change in the activity log. It checks the person's right to act for that church on every write. Same-origin check as for the other church settings.
- Members receive their own churches' defaults only, through `my_organisations`.
- Tags use only the song as the export check returned it, so a tag can never bring back something the check removed. Release album joins `PD_SCOPE_MUSIC_KEYS`, because it belongs to a recording.
- The new songbook fields are already public on the songbook's page.

## 8. Tests
Each guard is shown to fail before it is trusted (rule #34).
- **`tests/test-pp7-album-text.js`:** every rule in section 3; all seven styles; every combination of empty values for the standard style, checking for stray brackets, "#", joins and double spaces; long text cut between characters (emoji, accents); unknown tags; damaged saved values.
- **`tests/test-pp7-album-levels.js`:** the order of the levels, `off`, two churches the same and different, a church left, signed out, church unreadable, "just this time" used once and kept after a failure.
- **`tests/php/test-pp7-album-validate.php`:** limits and refusals; and that the PHP and JavaScript tag lists, limits and styles match.
- **`tests/php/test-org-export-defaults.php`** (real database): owner and admin may save, a member and another church's admin may not; before the database change it answers "not available yet" instead of failing.
- **`tests/test-tag-builder.js`:** add, move, remove, focus, spoken messages and names, with SortableJS missing.
- **Existing tests to extend:** `test-pp7-rights.js` (each route: song, bundle, songbook, set list, editor), `test-pp7-looks.js`, `test-vendor-sri.js`, `test-card-layout-keyboard-alt.js`, the profile registry tests, `test-sign-out-clearing.js`, `test-manage-action-api-coverage.php`, `test-schema-coverage.php`, `test-migration-registry.php`.
- **By hand, NOT RUN until done:** the text in a real ProPresenter; its longest Album text; VoiceOver, keyboard only and touch in real browsers.

## 9. Build steps
Sonnet builds each step at medium effort, in this order, one commit each, tests with it. An Opus review follows steps 4 and 8. Steps 1 to 3 can go out alone: they give people the styles.

1. **The text maker.** New `manage/editor/pp7-album-text.js`, a plain script like `pp7-looks.js`: `TAGS`, `STYLES`, `LIMITS`, `normalise(value)`, `render(parts, song)`, `resolve({once, saved, churches})`. No page, no storage. First test above.
2. **The song details it needs.** Add `songbookDisplayAbbr`, `songbookPublisher` and `songbookYear` next to `songbookMaxNumber`, in all three places that send it: `exportAttachSongKeys()`, `SongData::getSongById()` and `api2.php` `load_song` (which also gains the songbook name). Check for the `DisplayAbbr` column first, as `_songbookDisplayAbbrSelect()` does. Pass them on in `v2/export.js`, with any tag in section 4 it leaves out. A test asserts that every tag marked "Yes" gets a value on both routes. Update `api-docs.yaml`.
3. **Use it in the export.** `albumText()` calls `render()`. Replace `albumSongbook` with the saved choice (`ihymns_pp7_album`); read an old tick as "on, standard style". In the panel: the tick, the preview and a plain list of the seven styles. Load the new script wherever `pp7-looks.js` is loaded. Update `help.php`, `help/exporting.md`, `WHATS-NEW.md` and section 7 of `propresenter7-fix-2296.md`.
4. **Save it to the account.** Registry entry and schema version 6; Apple snapshot; `PERSONAL_DATA_KEYS`; tell the sync on every write. **First check** that the PHP, JavaScript and Swift readers of the settings list all accept a list inside a `json` entry. None has one today. If Swift does not, fix its reader before raising the version. Update the privacy page if its wording no longer fits.
5. **The shared drag loader.** Move it out of `card-layout.js` with no change in behaviour, and point `test-vendor-sri.js` at the new file.
6. **The builder.** `js/modules/tag-builder.js` and its styles in `app.css`, buttons first, dragging second. Test with dragging missing.
7. **Put it in the dialog and Settings.** "Change" opens it; "Use just this time"; Settings, "Exporting". The styles list from step 3 moves into the dialog.
8. **The church default.** Migration `migrate-org-export-defaults.php`, `schema.sql` and one entry in `migration-registry.php`; `includes/org_export_defaults.php` as the only reader and writer; a card on `/manage/my-organisations`; `export_defaults` in `org_admin_settings_update`; `exportDefaults` in `my_organisations`; "Follow my church" and the "which church?" question in the panel; `api-docs.yaml` and help. Exports wait up to three seconds for the church's answer, then go ahead with the box blank and a message.
9. **Release albums (#2487, separate; needs its own short Opus design first).** Outline: `tblReleases` (title, artist, year, barcode, type) and `tblSongReleases` (song, release, which one is the main one, track number, where it came from), designed once. A find-or-create picker in the Song Editor, never a free-text box (rule #43). `lyrics_ingest` keeps the album it is sent. The main album's title and year go with a song for export. Then the two tags are switched on. Existing songs start with no album; a person or a sender fills them in. Looking titles up from an outside service is a later choice, not part of this.

## 10. Later, not part of this
A set-list name tag; using the builder for file names; a church default for the other ProPresenter choices.
