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
| Chords | D-237 as built, and S names no key or both name the same key | EXACT, S names a key and D names another or none; or S has no chords and every chorded line is a TWIN | S has any chords (mixing could mix keys) |
| Key, tempo | Blank in S. Exception in next column | Key when S already has chords | S has a value |
| Time signature | S has no `tblSongKeys` row: move the row | S says 4/4 (the default, so cannot tell) and D differs | S says anything else |
| CCLI | As today (`duplicateMergeCcli`) | none | S has one |
| First published year, tune, ISWC, origin city, copyright wording and years; D's own title as another title | `linkedDetailsPlan()` says `fill` or `add` with `tick` true | `fill` or `add` offered, `tick` false | S has a value, or nothing offered |
| Song language | EXACT and S is `und`. Use the editor's language path so the title rule (D-232) runs | S is `und`, not EXACT | S has one |
| Genre | S blank | none | S has one |
| Subtitle | none | S blank | S has one |
| Licence needed for the words, and for the music (two details) | none | S blank, and the key is a live licence type | S has a different one, or the key is no longer a licence type |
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

## 5. Steps

### Commit 1: the merge never deletes

1. **`inc/song_soft_delete.php`**
   - Add reason `merged` ("Merged into another song").
   - Split out `songSoftDeleteApply()`, which opens no transaction. `songSoftDelete()` wraps it and refuses `merged` with 422, so only a merge can use that reason.
2. **Guards in `duplicateSongMergeExecute()`:** return 409 `not_migrated` if `songSoftDeleteReady()` or the redirects table is missing. Without the latter the old link could not work.
3. **Before any write:** save a `before-merge` history copy of both songs with `ed2_touchRevision(..., true, true)`.
4. **Replace every DELETE** in `duplicate_song_admin.php` and `duplicate_merge_*.php`:
   - Generic tables: keep `UPDATE IGNORE`, drop the DELETE. Leftovers stay on D. Credits and home entry as in findings 4 and 5; revisions go to `DUPLICATE_SONG_MERGE_LEFT`.
   - External ids, royalties, holders, Bible references, themes, cues: same. Keep filling blanks and `notKept`. Exception: when "Copyright" is listed as staying on D (S has copyright of its own that differs: wording, years or holder), D's holder rows stay too: no move, no blank-filling, no write to S's `CopyrightHolder` or `CopyrightHolderId`.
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

### Commit 2b: fixes from the independent check (before commit 3)

Build: Sonnet, medium. Review: Opus. Nothing here needs an owner decision.

**The two faults, both in `lyricsIngest_resolveSong()`**

- **B1:** a code stored only in `tblSongExternalIds` moves to S, so D is no longer found by that code. A re-send of D's words then overwrites S's different words.
- **B2:** D's words never change. After one accepted correction of S they differ, so every later correction is refused, even when both copies were the same at the merge.

**Record the answer at merge time, in `tblSongRedirects.Note` on D's own row.** The column exists, nothing reads it for merges, and it is written in the merge's transaction. So no database change is needed (rules 19 and 20 do not come into play). Do not use the activity log: it is best effort.

- Value: JSON `{"words":["applemusic-ttml"]}`. It lists, in lower case, each `Source` where S held words before the merge and D's were not the same. D having none from that source counts as not the same.
- Not listed: the same words on both, or S had none (D's version then moves to S).
- No such source: `{"words":[]}`. If the JSON passes 255 characters: `{"words":"*"}`, meaning every source.
- An empty or unreadable note means `*`. This covers merges made by b3bfc6c2 to 720469cd (unreleased, test sites only): differing words are refused, never overwritten. No backfill.

**Functions**

1. `inc/duplicate_merge_words.php`, new `duplicateMergeWordsNote(\mysqli $db, string $survivor, string $duplicate): string`. Compare `lyricsIngest_sourceWords()` of both songs for each of S's sources (load `lyrics_ingest.php` inside the function).
2. `duplicateSongMergeExecute()`: call it just before `duplicateMergeWordsApply()`. Pass the result as the last argument of the `songRedirectWrite($db, $duplicate, ...)` call. The public-id row needs no note.
3. `inc/song_redirects.php`, two new functions:
   - `songRedirectWordsDiffer(\mysqli $db, string $from, string $source): bool` follows the chain from `$from` and returns true if any hop lists the source or `*`. Hops with reason `move` or `rename` are the same song and count as no difference. A `delete` hop counts as `*`. Stop at 16 hops, or on a loop, with true.
   - `songRedirectMergedCopies(\mysqli $db, string $kept): list<string>` walks `NewSongId` backwards from `$kept` (keep a list of ids already seen). It returns the ids that are songs with `IsDeleted = 1` and `DeletedReason = 'merged'`.
4. `lyricsIngest_followMerge()`: return null only if S's words from this source are not empty, differ from the words sent, **and** `songRedirectWordsDiffer()` is true.
5. `lyricsIngest_mergedCopyClash()`: drop the `$mergedIds` argument and use `songRedirectMergedCopies($kept)` (fixes B1). Return true if a copy holds words from this source **and** `songRedirectWordsDiffer()` is true for it. Remove the `$theirs !== $mine` test (fixes B2). Keep the early "S has none, or the same words were sent" return.
6. The refusal message names the kept song's id. Status stays 422.
7. `songPurge()`: before `songRedirectRepoint()`, set `Note = ''` on the `merge` rows that point at the purged song. Their chain loses a step, so it becomes "not known".

**Restore:** nothing to add. `songRestore()` already removes D's row, and a new merge writes a fresh note. **Chains:** each merge notes its own step and every step is checked, so A into B (same) into C (different) is refused for A and B.

**Accepted limit (add an issue):** if D has no words from a source, S has some, and a code that came from D is used for D's first send from that source, S's words are replaced. Once moved, the code does not say which song it came from. Refusing here would bring B2 back.

**Smaller fixes**

- **Wrong key:** `duplicateMergeKeysClash()` uses `LEFT JOIN` for D. It is true when S names a key and D's is different or blank. Those chords stay and are listed, with the reason "the song you keep says key A".
- **Copied chords not reported:** in `duplicateMergeDetailsPlan()`, when `$words['chordsOnto']` is not empty, call `$say('copy', 'Chords', count(...))`.
- **Licence keys:** in `inc/song_editor_core.php` (already on the allow-list of `test-gating-pipeline-structure.php`; do not widen that list) add `ed2_songRightsFacts(\mysqli $db, array $songIds): array`. It returns `[id => ['lyrics' => ?string, 'music' => ?string]]`, and nulls where `ed2_rightsColsPresent()` says a column is missing. The merge uses only those two short names. If D has a key and S's differs or is blank, list "Licence needed for the words: KEY" or "Licence needed for the music: KEY" as staying.

**Tests**

- **Fix the gap in `test-duplicate-merge-hide-db.php`:** it sets `tblSongs.Isrc` directly, so the merge blanks S's code and the "kept first" cases never reach the clash check. Set codes with a helper that also calls `songExternalIdMirrorIsrc()`, and assert S still has the code after the merge. Then make `lyricsIngest_mergedCopyClash()` return false and see the test fail; say so in the commit.
- **Add there, each with both id orders, writing through `lyricsIngest_writeToDb()` and checking S's stored words:**
  - B1: D's second code only in the store; D's words sent unchanged, then corrected. Both refused, S unchanged.
  - B2: same words on both; three corrections in a row, each sent twice. All accepted.
  - S had no words from the source; D's moved; two corrections by code and two by D's id. All accepted.
  - Different words: S's own words accepted, a correction by code refused, a correction by S's id accepted.
  - Chains: same then same accepted; same then different, and different then same, refused for A.
  - Restore D, make the words the same, merge again: corrections accepted.
  - Blank note: refused. Purge the middle song of a chain: refused for the first.
  - Note too long: stored as `*`, within 255 characters.
- **`test-duplicate-merge-details-db.php`:** S names a key and D has chords but no key: chords stay and are listed. Chords copied: "Chords" is in `detailsCopied`. Licence keys: D only, both the same, both different, and columns missing.
- **`test-duplicate-merge-chords.php`:** change any case that expects chords to move under S's key when D names none.

### Commit 2c: the warning is kept with the kept song (D-243, before commit 3)

Build: Sonnet, medium. Review: Opus, this commit only. No database change. It replaces these parts of 2b: the note on D's row, `songRedirectWordsDiffer()`, `songRedirectMergedCopies()`, and the "Restore" and "Chains" paragraphs.

**Why:** 2b keeps the warning under D's song number. Renaming a songbook changes that number (`manage/songbooks.php`, `songIdPrefixProbeAndFixup()`, `migrate-songid-prefix-fixup.php`) and purging D removes it. S's different words could then be overwritten. Do not patch those three places.

**The mark:** one extra `tblSongRedirects` row per merge, written in the merge's transaction.

| Column | Value |
|---|---|
| `OldSongId` | `mw:` + D's `PublicId`. Never an address. |
| `NewSongId` | S. The database already updates it when S's number changes. |
| `Reason` | `merge-words` |
| `Note` | `{"id":"<D's number at the merge>","words":[...],"none":[...]}`, sources in lower case |

- `words`: both songs held words from that source and they differed, **plus** everything in `words` on the marks already pointing at D.
- `none`: S held words from that source and D held none.
- Over 255 characters: both lists become `"*"` (every source). Keep `id`. An unreadable note also means `"*"` for both.
- **Length:** `OldSongId` holds 20 characters. `PublicId` is 10 today and at most 16, so the key is at most 19. Throw if it is ever over 20, so the merge rolls back; never cut it.

**New functions, all in `inc/song_redirects.php`**

1. `songMergeMarkKey(\mysqli $db, string $songId): ?string` reads the song's `PublicId`; null when it has none.
2. `songMergeMarkHas(string $note, string $list, string $source): bool`, pure.
3. `songMergeMarkWrite(\mysqli $db, string $duplicate, string $survivor, array $words, array $none, ?int $userId): void` adds the marks pointing at D, then writes through `songRedirectWrite()`. Throw if that returns false.
4. `songMergeClash(\mysqli $db, string $kept, string $source): bool` is true when any `merge-words` row with `NewSongId = $kept` lists the source in `words`. It must not ask whether the copy still exists.
5. `songMergeKept(\mysqli $db, string $songId, string $source): array{kept: ?string, differ: bool}` starts at a hidden merged song and repeats while the song reached is itself hidden with reason `merged` (at most 16 steps, and stop on a loop: `kept` null, `differ` true). `differ` is true if any step's own mark lists the source in `words` or `none`.

**Changes**

1. `duplicateMergeWordsNote()` becomes `duplicateMergeWordsDiffer(): array{words: list<string>, none: list<string>}`. Call it where it is called now, before the words move.
2. `duplicateSongMergeExecute()`:
   - Refuse with the existing 409 `not_migrated` if `songPublicId_columnReady()` is false.
   - If D has no `PublicId`, create one the way `save_song_core.php` does (`songPublicId_mintUnique()`), inside the transaction and before the redirect writes.
   - Write the two address rows as now, with no note, then the mark.
3. `songMergedInto()` (one step) looks in this order: the mark, then D's public-id row with reason `merge`, then D's song-number row with reason `merge`. Use the next only when the row is **missing**; a row whose `NewSongId` is null means "no kept song". Purge, restore and `manage/deleted-songs.php` then work after a rename without changes.
4. `lyricsIngest_followMerge()` uses `songMergeKept()`. Return null only if S's words from this source are not empty, differ from those sent, and `differ` is true. If there is no kept song, return the song itself, as now.
5. `lyricsIngest_mergedCopyClash()` keeps its first test, then returns `songMergeClash()`. Both refusal messages take the song number from `songMergeKept()`, not `songRedirectResolve()`.
6. `songPurge()`:
   - Leave the purged song's own mark alone, whichever address choice was made.
   - Replace the `Note = ''` update. When there is a target, and before `songRedirectRepoint()`, rewrite each mark pointing at the purged song. If the target is the song it was merged into, add its own `words` and `none` to theirs. For any other target, which was never merged with those copies, set `words` to `[]` and `none` to `"*"`: `words: "*"` would refuse that song's own corrections by recording code for ever, while `none: "*"` still refuses words sent for a hidden copy.
7. `songRestore()` of a merged song, in the same transaction:
   - Read the mark first, then delete it with the two address rows.
   - If `id` in the mark is not the song's present number, the old number's row still opens S. Point it at the restored song with reason `rename`, but only if it has reason `merge`, still leads to the kept song, and no song has that number now.
8. `songRelocate()`: after its `move` row, if the song is hidden with reason `merged` and has a kept song, also write new number to kept song with reason `merge`. The old address then reaches S through both rows.
9. Delete `songRedirectWordsDiffer()` and `songRedirectMergedCopies()`.

**Merges already made by b3bfc6c2 to bd66b558** have no mark. They are on no released site. No backfill.

- `songMergeKept()`: a hidden merged song with no mark counts as `differ` true.
- `songMergeClash()` and `songMergeMarkWrite()`: also count as `"*"` any copy that is hidden with reason `merged`, has a public-id row with reason `merge` pointing at the song, and has no mark.
- **Do not** treat every old `merge` row without a mark this way. Merges made before b3bfc6c2 deleted the copy and are on live sites; they must go on accepting corrections.
- To clear such a refusal, restore the copy and merge again.

**Code that reads, lists or counts these rows** (checked; no screen lists or counts them)

- Address lookups (`songRedirectLookup()`) and "is this number taken" (`songRelocateIdTaken()`) ask for one exact `OldSongId`, so a mark never matches.
- `songRedirectRepoint()` moves marks with the rest. That is wanted.
- The merge must still leave rows pointing at D where they are.
- `account_export.php` covers the table already. Update the `tblSongRedirects` wording in `duplicate_song_admin.php`, and the `OldSongId` and `Reason` comments in `song_redirects.php`. Leave `schema.sql` alone: its comments must match the migration.
- `test-song-soft-delete.php` counts the purge's writes with a stand-in database. Expect no extra `INSERT` there.

**Accepted limit (add to #2573):** restoring D removes the warning, but a recording code that moved to S stays there. Words sent by that code after the restore can replace S's words from that source.

**Tests** in `test-duplicate-merge-hide-db.php`, writing through `$deliver` and checking S's stored words. Run the first group with different words (refused, S unchanged) and with the same words (two corrections, both accepted), by code each time:

- D's songbook renamed with the page's SQL, and by `songIdPrefixProbeAndFixup()` alone; S's songbook renamed; D moved with `songRelocate()`; D purged with no choice, and to the "removed" page.
- After a rename or a move, words sent to D's **new** number: refused or written to S as above, never written to D.
- After a rename: `songMergedInto()` names S; purge with no choice leads the new number to S; restore makes the old number, new number and public id all open D.
- After a move: D's old address opens S.
- Chains A into B into C: every 2b case; B purged with no choice (same and same: accepted; either different: refused); B purged to another song: refused for A. A different from B, B the same as C, sent by A's code: refused.
- D has no words from the source: by D's number refused, by code accepted (#2573).
- No mark and the copy hidden: refused. An old `merge` row whose copy no longer exists: accepted.
- D with no `PublicId`: one is made and the mark exists. A 16-character `PublicId` works. Too many sources: `"*"`, within 255 characters.
- Change the 2b tests that read or blank the note on D's row, and the purged-middle case (same words are now accepted).
- Make `songMergeClash()` return false and see the tests fail; say so in the commit.

Then run the full PHP suite with a test database from a git checkout. Three tests fail in a plain copy because they use `git ls-files`.

### Commit 3: ask, with bulk accept

Two questions need more than "copy it". "Copy all" answers both (D-238; D-239 excludes only different words and copyright):

- **Chords when S names a key.** Show both keys.
  - D names another key: a yes copies the chords **and** sets S's key to D's in the same step. The question says so: "sets the key to G (now A)". Never copy only the chords.
  - D names no key: the question says "the copy does not say its key; they will be shown as key A". A yes copies the chords and leaves the key.
  - D-236's arriving list already counts them as if accepted.
- **Licence keys.** One question each for words and for music, only when S is blank and the key is in `licenceTypeKeys()`. The question says a yes adds a licence requirement to the kept song, which has no effect until that rule is switched on.
  - Write with a new `ed2_songRightsFactApply(\mysqli $db, string $songId, string $part, string $key)` in `song_editor_core.php`, with one fixed statement each for `lyrics` and `music`. `ed2_songSharedFieldApply()` does not accept these fields.
  - Check the key again inside the merge, and log `admin.song.rights_set` after the commit.
  - Different keys: S's stays and D's is listed.
- **Tests for these:** yes and no for each; chords and key change together or not at all; a retired licence key is listed, not asked; the containment test still passes unchanged.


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

- Checked at bd66b558: renaming a songbook does re-key a hidden merged song, and its forwarding row stays under the old number. Fixed by commit 2c.
- Checked at bd66b558: the bulk songbook importer only adds songs. It skips a hidden or kept song and changes none of its words.
- How each app shows a favourite for a merged-away song.
