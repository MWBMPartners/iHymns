# Build plan: a merge keeps the other copy and copies details across (#2508)

Decision: D-238 (`docs/decisions/`). Also read D-188, D-236 and D-237, and rules 51, 57 and 58 in `.claude/CLAUDE.md`.

Written by an Opus planning pass against `chore/llm-rules-v3.8.0` at 0da89019. Nothing was changed or run while planning. Build with Sonnet; review with Opus.

- No database change is needed.
- `inc/` below means `appWeb/public_html/includes/`.
- **S** = kept song, **D** = other copy.

## 1. Findings that shape the design

1. `songSoftDelete()` opens its own transaction. Calling it inside the merge would silently commit the merge half-way, so it needs an inner function that opens none.
2. Once D is hidden, the database no longer clears links to D's lines, sections and versions. Anything moved to S that still points at D's line becomes a wrong link that looks fine. This affects people's markers, Bible references, cues, themes, conflicts and import items.
3. `tblLyrics` is unique on (SongId, Source), and named running orders on (SongId, Name). A swap therefore needs a temporary name in the middle step.
4. The credit tables have no unique key, so today a merge gives S the same writer twice. Fix: leave D's row where S already has that exact name.
5. `tblSongbookEntries`: moving D's `IsHome=1` row gives S two home rows, and `songRelocateRewriteEntries()` updates every home row at once. Leave D's home row on D; move the others.
6. `tblSongRevisions` rows currently move to S. They describe D, so they should now stay with D.
7. `inc/linked_details.php` already decides when year, tune, ISWC, origin city and copyright are safe to copy (`linkedDetailsPlan()`, `tick`). Reuse it; do not write a second rule.
8. Redirects are followed through chains (`songRedirectFollow()`), so older notes need no re-pointing.

## 2. Matching lines (the only definition of "the same line")

New file `inc/duplicate_merge_pairs.php`, pure functions. It compares versions with the same `Source`: `ihymns` with `ihymns`, and so on.

- **EXACT:** `duplicateMergeShape()` is equal for both versions, every kept line is inside a section of S, and no line is blank-only. Lines and sections then pair one to one. This is D-237's existing test.
- **TWIN** (only when not EXACT): a non-blank line whose stored text is byte-identical and occurs exactly once in each version. A section twin is the same test on its whole list of lines.
- **NONE:** everything else.

Never use position, line counts, `duplicateMergeNorm()`, `lyricLinesSimilarity()` or `lyricLinesDiff()` for this. The last one pairs similar lines.

General rule: **EXACT and S lacks it = copy. TWIN and S lacks it = ask. NONE, or S has its own value = stays on D.**

## 3. Rule for each kind of detail

"Move" means the row is re-pointed and keeps its id. "Copy" means a column value is written to S and D keeps its own.

| Detail | High confidence: do it | Unsure: ask | Stays on hidden copy |
|---|---|---|---|
| A whole lyrics version S lacks, or holds only empty | Move (as today) | none | S has content for that source |
| Line timings (start, end, line `MetaJson` where null) | EXACT; S version has no timing at all; S has no audio of its own; ISRCs do not conflict | EXACT, but S has its own audio or a different ISRC (may be another recording) | Not EXACT, or S has any timing |
| Word and syllable timings | Same as line timings, and S has no word rows. Move word rows; syllables follow. Set the `Has*Timing` flags | Same as above | Same as above |
| Presenter notes | EXACT, S's line has no note | TWIN, S's line has no note | Otherwise |
| Annotations | EXACT, S has no same body on that line. Move and remap both end lines | TWIN, single-line only | Multi-line without EXACT; S already has it |
| Line translations | EXACT, S's line has none for that language and kind | TWIN, same condition | Otherwise |
| Singing parts, phrase spans, word parts, rounds and voices (one bundle, never split) | EXACT; S version has no parts and no rounds; word parts only if their words move too. Move all; remap every line column, including coda and voice lines | TWIN for every line touched, no rounds and no word parts | Otherwise |
| Section name | EXACT, S blank, same section type | Section TWIN, or the types differ | S has a name |
| Section or line language | EXACT, S blank, both songs' languages equal | TWIN, or the song languages differ | S has one |
| Section source work | EXACT, S blank | Section TWIN | S has one |
| Named running orders | EXACT, same number of sections, S has no order of that name. Move; clear `IsDefault` if S has any order | none (numbers mean nothing on other sections) | Otherwise |
| Main running order (`ArrangementJson`) | never automatic | EXACT, S has none (it changes what people see) | Otherwise |
| Chords | D-237 as built, and the two `OriginalKey` values do not conflict | EXACT with conflicting keys; or S has no chords and every chorded line is a TWIN | S has any chords (mixing could mix keys) |
| Key, tempo | Blank in S. Exception in next column | Key when S already has chords | S has a value |
| Time signature | S has no `tblSongKeys` row: move the row | S says 4/4 (the default, so cannot tell) and D differs | S says anything else |
| CCLI | As today (`duplicateMergeCcli`) | none | S has one |
| First published year, tune, ISWC, origin city, copyright wording and years; D's own title as another title | `linkedDetailsPlan()` says `fill` or `add` with `tick` true | `fill` or `add` offered, `tick` false | S has a value, or nothing offered |
| Song language | EXACT and S is `und`. Use the editor's language path so the title rule (D-232) runs | S is `und`, not EXACT | S has one |
| Genre | S blank | none | S has one |
| Subtitle, rights licence keys | none | S blank | S has one |
| UPC | S has no UPC and no ISRC | none | Otherwise |
| Number, main title slot, disambiguation, public ids, availability, explicit flag, public-domain flags and confirmations | never | never | Always (they identify D, or only a person may set them) |
| Source documents | EXACT, S version has none | none | Otherwise |
| Slide overrides, format fidelity | EXACT, S's section has none; remap section, version, line and word | none | Otherwise |

**Exception for confirmed words:** if S's words are confirmed as public domain and D's are not, translations and annotations always become "ask". The question says copying removes the confirmation. Copying then clears it through `pdUnconfirm()`.

## 4. API and screen

**Request** (page and `admin_song_merge` alike): two lists, `detailsShown` (every question key shown) and `detailsCopy` (those accepted).

- Bulk accept = the two lists are equal. "No" = `detailsCopy` is empty.
- If a current question is not in `detailsShown`: 409, `reason: details_ask`, with `details`, and nothing changed. This covers both "never asked" and "changed since".
- `confirmWordsLost` and `confirmChordsLost` are still accepted and ignored. `words_lost` and `chords_lost` are never returned.

**Preview and result** both gain `details: {copy:[{kind,label}], ask:[{key,kind,label,why}], stay:[{kind,label}]}`.

- One question per kind per song, for example "Presenter notes on 3 lines: …".
- Key = `kind:` plus 12 characters of a hash over D's values and S's target ids. No commas.
- `arriving` (D-236) is worked out as if every chord question were accepted. The server already accepts a larger shown list than it needs.

**Screen** (`manage/duplicate-songs.php`):

1. On Merge, preview every ticked song first.
2. If there are questions, show **one** `iHymnsConfirm.choose()` for the whole run, grouped by song. Buttons: *Copy all*, *Decide song by song* (only with two or more songs), *Copy none*, *Do not merge*. It also lists what stays on the hidden copies.
3. Add one page checkbox, unticked: "Copy unsure details without asking, for merges until I leave this page". It sends the shown keys as accepted and lists afterwards what was copied. This covers consecutive merges on different cards.
4. On 409 `details_ask` during a run, ask again for that song only.
5. D-236 and "different words" keep their own questions.

## 5. Steps, in three commits

### Commit 1: the merge never deletes

1. **`inc/song_soft_delete.php`**
   - Add reason `merged` ("Merged into another song").
   - Split out `songSoftDeleteApply()`, which opens no transaction. `songSoftDelete()` wraps it and refuses `merged` with 422, so only a merge can use that reason.
2. **Guards in `duplicateSongMergeExecute()`:** return 409 `not_migrated` if `songSoftDeleteReady()` or the redirects table is missing. Without the latter the old link could not work.
3. **Before any write:** save a `before-merge` history copy of both songs with `ed2_touchRevision(..., true, true)`.
4. **Replace every DELETE** in `duplicate_song_admin.php` and `duplicate_merge_*.php`:
   - Generic tables: keep `UPDATE IGNORE`, drop the DELETE. Leftovers stay on D. Credits and home entry as in findings 4 and 5; revisions go to `DUPLICATE_SONG_MERGE_LEFT`.
   - External ids, royalties, holders, Bible references, themes, cues: same. Keep filling blanks and `notKept`.
   - Translation link between S and D: do not re-point it.
   - Suggestion and dismissed pairs: work out the sorted pair first; update only if it is free and not S with S. This replaces `duplicateMergeResortPairs()`.
5. **Swap in `duplicateMergeWordsApply()`:**
   - Version: S's to a temporary `Source`, move D's in, then S's old one to D under its real name. Queue and suggestion rows follow their version.
   - S's sections holding no line of a version S still owns go to D.
   - Same-named running orders swap through a temporary name. Main order, `LyricsText` and `LyricsTextFolded` swap values.
   - Clear D's words and music confirmations if anything was swapped onto it. S's rule stays as built.
6. **Links to lines and sections:**
   - `tblUserSongMarkup`: remap for EXACT or TWIN, otherwise clear both line columns and keep the old ids in `MetaJson.mergedFrom`. Never show these notes to curators.
   - Bible references on an unmatched line stay on D.
   - Cues: remap or clear the section link, and log the old one.
   - Themes tied to an unmatched section or running order stay on D.
   - Conflicts, and import items in state `correction_sent`, move only if their lyrics version moved.
   - This step needs the pairing file from section 2.
7. **Forwarding:** drop `songRedirectRepoint()` from the merge. Keep the two `songRedirectWrite()` calls. Then call `songSoftDeleteApply($db, $D, $userId, 'merged', "Merged into $S")` where the DELETE was.
8. **Log** `song.merged_away` on D with `into` and counts of what moved. After commit, send the `song.deleted` webhook.
9. **`songRestore()`:** read `DeletedReason`. If `merged`, remove only D's own `Reason='merge'` notes (song id and public id) in the same transaction. Return `mergedInto` and `stayedOnKept` from that log entry, or "cannot be listed". `manage/deleted-songs.php` shows "Merged into X" and says this before and after restoring. It must stop promising "exactly as it was" for these.
10. **`songPurge()`:** `null` = use the merged-into song; `''` = the "removed" page. Prefill the page's field, and pass `''` through from page and API instead of turning it into `null`.
11. **`inc/lyrics_ingest.php`:** add `lyricsIngest_followMerge()`: a hidden song with reason `merged` resolves through its redirect to the kept song. Use it for explicit id, ISRC and title matches. De-duplicate `$same` after mapping. Give `lyricsIngest_earlierSentSong()` the original ids and map its answer.
12. **Favourites:** if a person had both, join D's tags into S's row. Leave D's row out of the favourites reads in `api.php`, and check the sync client does not add it back.
13. Remove the two "would delete" questions from the page. Report what stays instead. Update the "cannot be undone" wording.

**Tests**

- **New `tests/php/test-duplicate-merge-nothing-lost-db.php`** (`IHYMNS_TEST_DSN`):
  - Derive from `schema.sql` every table reachable from `tblSongs`, plus the soft references. Fill each for D and S, with and without clashes.
  - Every primary key must still exist after the merge.
  - Every line, section, version and running-order link must belong to the same song as its row.
  - A table it cannot fill fails the test.
- **New `test-duplicate-merge-no-delete.php`:** no `DELETE`, `REPLACE INTO` or `TRUNCATE` in code tokens of `duplicate_merge_*.php` or `duplicateSongMergeExecute()`.
- **New `test-duplicate-merge-hide-db.php`:** refusal when columns are missing; a failure after the hide rolls everything back; old link and public id resolve; A into B into C resolves, and restoring B makes A open B; restore; purge default and `''`; re-sent lyrics by all three routes; cleared confirmations; markers.
- **Update** the other `test-duplicate-merge-*.php` files (their `$there` must mean "visible"), `test-song-soft-delete.php`, `test-duplicate-songs-picks.js`.

### Commit 2: copy what is certain

1. Add `inc/duplicate_merge_details.php` with `duplicateMergeDetailsPlan()` (returns `copy`, `ask`, `stay`) and `duplicateMergeDetailsApply()`. Plan before anything moves; apply after the words step and before the hide.
2. Widen `duplicateMergeChordsApply()` into one write through `lyricLinesWriteComponents()` for chords, notes, languages, section name and source work. Send every section id, and only the keys that change.
3. Move rows with plain `UPDATE`, never `IGNORE`, so a surprise stops the merge.
4. Use `linkedDetailsCompare()`, `linkedDetailsPlan()` and `linkedDetailsWrite()` for the shared fields. Check first that the last one opens no transaction.
5. Until commit 3, treat `ask` as `stay` and report it.

**Tests:** new `test-duplicate-merge-details-db.php`, with one EXACT, one TWIN, one NONE and one "S has its own" case per table row. Add traps: a repeated chorus line, reordered verses, one changed comma, and two sections sharing a type and number. Re-run the nothing-lost test.

### Commit 3: ask, with bulk accept

1. Server lists and 409 as in section 4, for page and API. Apply accepted questions.
2. Screen as in section 4.
3. Update `api-docs.yaml` (drop "irreversible" and the deletion text), `manage/help.php`, `wiki/API-Reference.md`, `CHANGELOG.md`, and the constant notes in `duplicate_song_admin.php`.

**Tests:** new `test-duplicate-merge-ask-db.php`: no answer gives 409 and no change; all, some and none; a stale key; two merges in a run where the first fills what the second offered; confirmed words with a translation. Extend `test-duplicate-songs-picks.js`: one dialog for three songs, song by song, the page checkbox, and "Do not merge" sends nothing.

Run the full PHP suite (with a test database) and Node suite before each commit, and try the screen in a browser before commit 3.

## 6. Open question for the owner

**Should "Copy all" also answer the two other merge questions?** They are "these songs have different words, merge anyway?" and "are these files out of copyright too?".

Planner's recommendation: **no**. "Copy all" covers details only. The first guards against merging two different hymns; the second is a statement about copyright. The plan is built this way, so work need not wait.

## 7. Settled from "never lose the only good copy; when unsure change nothing or keep both"

- D keeps its own history and its home songbook entry.
- A merge is refused if the old link could not be kept.
- Existing chords, timings or singing parts on S are never mixed with D's.
- A running order that would change what people see is asked about.
- Restoring D does not pull back what moved to S; the screen says what stayed there.
- A personal note whose line has no exact match becomes a whole-song note.
- No notice to administrators for each merged song (a bulk run would flood them); the log and webhook record it.
- Re-sent words matching only the hidden copy go to the kept song as a separate version.

## 8. Not checked

- Whether the bulk songbook importer (`inc/song_importers.php`, near line 1501) can write into a hidden merged song. It matches hidden songs on purpose today.
- How each app shows a favourite for a merged-away song.
