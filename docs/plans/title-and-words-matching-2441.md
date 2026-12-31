# A shared title is a question, not an answer (#2441)

**Status:** steps 1 to 9 are built, and both choices in step 10 (D-189; ade41521 for sent lyrics). Step 11 is done too (help, `wiki/Find-Duplicates.md`; `api-docs.yaml` and the changelog were updated with each step). Section 9: the first item is issue #2462, the second stays with the linked-details work. Designed 30 December 2026. Every song in this file is invented.
**Who does what:** Sonnet builds at medium effort, one step at a time. Opus reviews at high effort, then Codex.
**Rests on:** D-188 (same title is not the same song), D-187 (nothing arrives ticked), D-183 (no reliance on scores until tested on real data), D-163, D-034, D-157, D-185. Project rules 17, 22, 25, 34, 35, 51.

## 1. The rule

When two titles match, compare the words. Then use the people and the tune to explain and order the result. They never outweigh the words.

| What is found | Answer | How it is treated |
|---|---|---|
| Same words, or partly the same (a shared code ISWC, CCLI or ISRC supports a partial match) | `agree` | May be the same song |
| Shared code but the words could not be compared | `check` | Cannot tell; a person looks |
| Same title, but one copy has no words, too few words, or an unclear overlap | `check` | Cannot tell; a person looks |
| Shared code but different words; or a recorded translation | `check` | Cannot tell; a person looks |
| Different words and no shared code | `differ` | Kept apart, even with the same title, writer and tune |
| None of these | `none` | Not shown |

- **Missing words are never "the same" and never "different".** The label says which copy has none.
- **No answer acts.** It decides where a pair is shown and what is written beside it. A person links, merges or accepts.
- **Scores are not changed.** They only order a list. `agree`, `check` and `differ` come from facts (the exception is noted in step 1).

## 2. What happens today

Read from the code. Not run against a database.

1. **Find Duplicates** joins every song with the same title into one group. The words are looked at afterwards, and only add a badge.
2. Joining runs in chains. If A matches B and B matches C, then A and C share a group even when their words differ.
3. The match rebuild **skips pairs inside one songbook**, and skips a title used by more than 60 songs. Those pairs have no words answer.
4. The shared scorer reads writers and composers only. Arrangers, translators and adaptors are ignored.
5. **The editor** lists suggestions of 0.80 or more. It never shows the reasons, and its heading says "similar titles".
6. **Book import** proposes a **correction** when the title matches and the text is not identical. A different hymn with the same title is therefore offered as a correction to the wrong song. It also remembers only the first song with each title.
7. **Linked-song details** (`includes/linked_details.php`) already ignores titles and scores. It must stay that way.

## 3. How each place will behave

### Find Duplicates

Three lists, 25 cards a page:

| List | Holds | Buttons |
|---|---|---|
| **Words agree** | Songs whose words are the same, or partly the same | Link, Merge, Dismiss |
| **Cannot tell** | Same title, words not comparable. Songs whose words agree sit together as one block inside the card. | Link, Merge, Dismiss |
| **Same title, different words** | One block for each set of words. Not counted as duplicates. | Dismiss only |

Example: "Morning Light" is in five books. Three copies share words, one has other words, and one has no words. The first list shows the three. The second shows those three as one block, the other hymn as another, and the copy with no words. The third list does not repeat the title, because it is already on a card.

Each song has one line comparing it with the first copy on its card:

- "Same words. Same writer (Ann Example)."
- "Same title, same writer and tune, **different words**."
- "Same title. This copy has no words, so they could not be compared."

Within one songbook the same lists apply, with the note "Both are in this songbook". An official book keeps the type-to-confirm step before a merge.

### Editor

The panel shows the reasons in words, not only a percentage. Suggestions stay first, with Link and Dismiss. Below them, "Same title in other songbooks" lists up to five `check` or `differ` songs, with **Open** and **Dismiss** but no Link button. The curator can still link by searching.

### Linked-song details

No change. A title, a shared person or a score never pre-ticks a detail.

### Book import

Each piece is compared with every song in the target book that shares its title, first line or number.

| Finding | Suggestion | Extra flag |
|---|---|---|
| Identical text | `already_there` | |
| Words the same, or altered with the same title or number | `correction` | |
| The piece, or the stored copy, holds only part of the other | `unsure` | `match_is_partial` |
| Same title, different words | `unsure` | `same_title_different_words` |
| Same title, the stored song has no words | `unsure` | `match_has_no_words` |
| Same title, words not comparable for another reason | `unsure` | |
| No title, first-line or words match | as today: `new_song` or `unsure` | |

"Different words" is not turned into `new_song`, because a bad scan can look like a different hymn (section 5). The accept step keeps its planned `409 same_title` check.

## 4. Steps

Rules for every step: write the failing test first; break the new code once to prove the test goes red, then restore it; backtick names in new SQL; bind every value; read words only through `lyric_lines_read.php` or `songMatchLoad()`. Database tests use `IHYMNS_TEST_DSN`. If it is not set, report them as NOT RUN.

**Before starting:** the uncommitted answer-table work (plan step 9b: `linked_details.php` and its migration) must be committed by its own builder. No step here needs a new table or column.

### Step 1. Shared scorer: people, reasons and the answer

File: `includes/song_similarity.php`.

1. `ihymns_sim_compare()` also accepts `arrangers`, `adaptors` and `translators`, and drops placeholder names from them too. Add these to its result; keep every existing key:
   - `sameTitle` (bool) and `identifier` (bool);
   - `wordsWhy`: `compared`, `partial`, `no_lyrics`, `too_short` or `unclear`. `partial` is the scorer's internal `part`, which is currently reported as `same` or `altered`;
   - `people`: a list of `{role, name}`, one for each role where both songs name the same person.
2. Add a reason for each shared role. **Only writers and composers may affect the score, exactly as now.** Never write "different writer": initials and full names score too alike to prove that.
3. Add the pure function `ihymns_sim_kind(string $words, bool $identifier, bool $sameTitle, float $score): string`. First match wins:
   1. words `different`: `check` with an identifier, otherwise `differ`;
   2. `translation`: `check`;
   3. words `same`: `agree` (a shared code with words that were not compared is `check`);
   4. `altered`: `agree` with a shared code or when the score is above `SONG_SIM_WORDS_ONLY_SCORE`, otherwise `none`. This is the one use of a score. That constant marks "nothing else agrees"; it is not a likelihood;
   5. words `unknown`: `check` when `sameTitle`, or when the score is 0.80 or more; otherwise `none`.

Tests, in `tests/php/test-song-similarity-compare.php`: every row of `ihymns_sim_kind()`; same title, writer and tune with different words gives `differ`; one copy without words gives `check` and `no_lyrics`; a chorus-only copy gives `partial`; a shared arranger or translator adds a reason but leaves the score unchanged; "Traditional" is never a shared person. Freeze the scores of the existing test pairs before the change and compare them after.
Mutation: let a shared writer turn `differ` into `agree`.

### Step 2. Match rebuild: same-book pairs and common titles

File: `includes/song_match_index.php`.

1. `songMatchLoad()` also loads the three extra roles, one query per role per batch.
2. `songMatchStorePairs()` stops skipping pairs in the same songbook. It still skips linked and dismissed pairs.
3. Add `SONG_MATCH_TITLE_LIMIT = 200` for title keys only. Other keys keep 60. The rebuild returns `titlesTooCommon`, the number of titles over the limit.
4. Raise `SONG_MATCH_RULES_VERSION` to 2, so each song is read again once.
5. **In the same commit,** find every reader of `tblSongLinkSuggestions` with grep. Any that offers a cross-book link must leave out same-book pairs. The editor query is one.

Tests, in `test-song-match-index.php`: a same-book, same-title pair is stored with `WordsMatch`; 61 songs sharing a title are compared; 201 are not, and are counted; a refresh after a save updates a same-book pair. Add a check in `test-editor-api2-contract.php` that the editor query excludes same-book pairs.
Mutation: put the same-book skip back.

### Step 3. Grouping without chains

New file: `includes/duplicate_song_groups.php`. Pure functions, no database.

`duplicateSongGroups(array $pairs, array $linkedSets, array $dismissed): array` returns `agree`, `check` and `differ` cards. Each card is a list of blocks, and each block is a list of song IDs.

1. Start with each already-linked set as one block.
2. Take `agree` pairs in order: highest score first, then song IDs, so the result never depends on database order. Join two blocks **only when every song in one is `agree` with every song in the other** and none is dismissed against any.
3. An `agree` pair that could not be joined becomes a `check` pair.
4. Blocks connected by `check` pairs share a `check` card, but are never joined.
5. A `differ` pair makes a `differ` card only if both songs have the same exact title (`ihymns_normalize_title()`). Leave the title out if its blocks already share a `check` card.
6. Drop a card when all its songs are already linked together, or when every pair across its blocks is dismissed. For a card with one block, drop it when every pair in it is dismissed.
7. A same-title pair with no stored answer is `check`, never `agree`.

Tests, in a new `test-duplicate-song-groups.php`: the "Morning Light" example; A agrees with B and C while B differs from C (B and C never share a block, whatever the input order); a dismissed pair is not rejoined through a third song; two hymns, each in two books, give two blocks; a missing answer gives `check`. Shuffle the input 50 times and expect one result.
Mutation: remove the check in point 2.

### Step 4. The Find Duplicates page

Files: `manage/duplicate-songs.php`, `includes/duplicate_song_admin.php`.

1. Replace the page's own joining code with step 3. Feed it stored pairs plus title, code and shared-link pairs that have no stored answer. A shared web link counts as `check`, or `differ` when the words differ.
2. Show the three lists through `?list=agree|check|differ&page=N`. Unknown values use `agree` and page 1. Show 25 cards; a card with more than 12 blocks shows 12 and says how many are left.
3. For the shown page only, load the songs with `songMatchLoad()` in batches of 500 or fewer and compare each with the first copy on its card. This fresh result writes the label. If it disagrees with the stored answer, say "Words changed since the last rebuild".
4. If the stored rules version is old, or the index is empty, say so and point to **Rebuild**. Show how many titles were too common to compare.
5. Nothing is ticked, in any list (D-187). The `differ` list has no tick boxes and no Link or Merge.
6. Dismiss on a card with several blocks writes only the pairs **between** blocks, so songs whose words agree are not dismissed. On a card with one block it writes every pair, as now.
7. Lists are links with `aria-current`, not colour alone. Words carry the meaning, not badges.

Tests: extend `test-duplicate-songs-page.php` with one case for each list, a same-book pair, paging limits and the old-index notice. Extend `tests/test-duplicate-songs-picks.js` so no list can contain a `checked` box. Add a check that the page has no joining code of its own.
Mutation: tick one box; add a title join to the page.

### Step 5. A last check before a merge

`duplicateSongMergeExecute()` compares the two songs' words just before merging. If they are `different`, it refuses with 409 and the reason word `words_differ`, unless `confirmDifferent` is true. This is separate from `force`. The page then asks once more, naming both songs. Return the same reason and accept the same field in `admin_song_merge`. If the comparison itself fails, refuse and change nothing.

Tests, in a new `test-duplicate-merge-words.php`: refused; accepted with the field; `force` alone is not enough; a song without words still merges as today.
Mutation: let `force` pass the check.

### Step 6. "Auto-link by shared ID"

File: `includes/tools/auto-link-hard-id-counterparts.php`, the page button and `admin_song_auto_link`.

Today one confirmation links every group without showing it. D-188 and "a person decides" settle the change:

1. The first press only lists the groups, with titles, books and words answers. A second press links the groups the person ticked. Nothing arrives ticked.
2. A group containing any `differ` or different-words pair is listed but cannot be linked here.
3. The API call without `groups` returns the list and links nothing. This changes its behaviour, so record it in `api-docs.yaml` and the changelog.
4. On the second press, work the groups out again. Refuse with 409 and `groups_changed` if one no longer matches.

Tests, in `test-auto-link-hard-id.php`: a list call writes no rows; a group with different words is refused; a changed group is refused.
Mutation: link on the first call.

### Step 7. Editor panel

Files: `manage/editor/api2.php` (`song_link_suggestions`), `manage/editor/v2/counterparts-panel.js`, `api-docs.yaml`.

1. Add `words`, `music`, `reasons` and `kind` to each suggestion. Keep the existing fields and the limit of five. Leave `differ` out of this list.
2. Add a second list, `sameTitle`: up to five `check` or `differ` songs in other books, excluding any already suggested, linked or dismissed. Show `check` first.
3. Change the heading to "Possible matches in other songbooks". Show reasons as text nodes, never as HTML.
4. Choose behaviour from `kind`, never by reading a reason sentence.

Tests: `test-editor-api2-contract.php` for the fields and exclusions, and a new `tests/test-counterparts-panel.js` proving that `sameTitle` rows have no Link button and that reasons are escaped.
Mutation: add Link to a `differ` row.

### Step 8. Book import suggestions

Files: `includes/import_inbox_store.php`, `includes/import_draft.php`.

1. Add the pure function `importMatchOutcome(array $draft, array $existingSongs): array` to `import_draft.php`. It uses `ihymns_sim_compare()` and `importDraftTextKey()` and follows the table in section 3. When several songs match, choose in this order: identical text, words the same, altered, partial, no words, different words; then same number; then song ID.
2. `_importPropose()` collects **all** songs sharing the exact title, the first line or the number, up to 20 for each piece, exact titles first. It loads them once for the whole run in batches of 500 or fewer. No query per piece.
3. Pass writers and tunes only if the draft holds real credits. Raw credit lines ("Words by Ann Example") stay hints and are not compared.
4. Save up to five compared songs in `MetaJson` as `matches`: song ID, words, why and people. Do not change `MachineJson`.
5. Add the three flags to `IMPORT_CHECK_FLAGS`. Also split `looks_repeated`: same text keeps that flag, and same title with other text gets `title_repeated`.
6. Leave `iaRecScoreCandidates()` alone, because the songbook comparison page uses it. On that page, change the shown word "exact" to "Same title or first line". Stored values stay the same.

Tests, in `test-import-draft.php` (each table row; two songs named "Morning Light" in one book, where the second has the matching words) and `test-import-store-db.php` (the query count is the same for 10 and 100 pieces; a different hymn is never `correction`; a partial piece is never `correction`).
Mutation: keep only the first song per title.

### Step 9. Keep linked details clear of titles and scores

No product change. Add to `test-linked-details-answers.php`: two linked songs with the same title and writer, one without words, give `unknown`; with different words, never `same`. Add a source check that `linked_details.php` calls no `ihymns_sim_score`, `ihymns_sim_compare` or `ihymns_sim_kind`, and reads no title. Step 9c of the linked-details plan must pass it too.
Mutation: treat a matching title as `same`.

### Step 10. Owner choices

Build only what is chosen in section 7.

- **Choice 1**, `_bulkImport_saveSong()`: compare the words of each same-title song in that book. Return a reason with each skip, and show the count and songs in the import report, including the preview. Extend `test-import-skip-same-title.php`.
- **Choice 2**, `lyricsIngest_resolveSong()`: song number and ISRC matching stay as they are. In the title step, attach only when exactly one same-title song has words that are `same`. Otherwise follow the chosen option. Test that a second hymn with the same title leaves the first hymn's lines unchanged.

### Step 11. Documents

Update `help/`, `api-docs.yaml`, `CHANGELOG.md` and the wiki page for Find Duplicates. This is administrator-only, so leave it out of `WHATS-NEW.md`. In the book-import plan, point its suggestion rules here. In the linked-details plan, the line that ticks rows of 0.90 or more is replaced by D-187.

**Order:** 1, 2, 3, 4, 5, then 6 to 9 in any order, then 10 and 11. Steps 1 to 4 reach a site together: step 2 without step 4 would add same-book pairs to the old page.

## 5. Speed and accuracy

Measured on this Mac with PHP 8.6.1 and invented text:

| What | Result |
|---|---|
| Comparing two 180-word songs | 0.10 ms |
| Listing 45,000 pairs in memory for 16,000 songs | 4 ms, 6 MB |
| Reading a scan with 5% of words wrong | 59% "same", 41% "altered" |
| 10% wrong | 96% "altered" |
| 20% wrong | about half "altered", half "cannot tell" |
| 30% wrong | about a third wrongly look "different" |

That last line is why import says `unsure`, not `new_song`.

Worked out, not measured: 200 songs with one title make 19,900 pairs, about 2 seconds during a rebuild. A page of 25 cards needs only a few hundred comparisons, about 0.03 seconds. Database time is extra in both cases.

**Limits.** The rebuild stays in the background. The page never reads the whole collection's words. If the page takes more than 2 seconds on a 16,000-song test database, lower the cards per page before adding any cache.

## 6. NOT RUN, and what waits

- Nothing was tested against a database or real songs. Real group sizes, page time and wrong answers are unknown.
- The limits 200, 20, 12 and 25 are starting points.
- D-183 still applies: no change to scores or thresholds until the real-data test.

## 7. Choices for the owner

Both can wait. Steps 1 to 9 do not depend on them.

### Choice 1. "Skip songs already there" when importing a file

In D-163 you decided that a song counts as already there when its title matches one in the same songbook. So if a book has two different hymns called "Morning Light", importing with skip on leaves the second one out. D-188 now says a title is not enough.

| Option | What happens |
|---|---|
| **A. Compare the words too (recommended)** | Matching words: skipped. Different words: brought in. No words to compare: skipped, and named in the report. |
| B. Keep D-163, but report it | Every same-title song is still skipped. The report lists those with different words so you can add them by hand. |
| C. Keep D-163 as it is | Different hymns with a shared title are left out without a reason being given. |

**Why A:** it stops hymns going missing, and still avoids duplicates. It would replace D-163.

### Choice 2. Lyrics sent in automatically by another program

A connected program can send lyrics with only a title. If one song has that title, the lyrics are attached to it and nobody checks. If that song already has lyrics from the same program, **they are replaced**. A different hymn with the same title could therefore overwrite them.

Lyrics will be attached only if the words match, as D-188 and "never lose the only good copy" require. The choice is what to do when they do not match, or the existing song has no words.

| Option | What happens |
|---|---|
| **A. Always make a separate song (recommended)** | It goes into the Misc songbook, marked not verified, and appears on Find Duplicates for a person to decide. There will be more songs to review. |
| B. Attach if the song has no words and the artist matches | Less to review, but an artist may have two songs with one title, so some lyrics may go to the wrong one. |

**Why A:** nothing is joined without a person, and nothing is overwritten.

## 8. Settled here, not asked

My reading of recorded decisions, not new decisions:

- Different words outweigh a shared writer and tune (D-188).
- Missing words mean "cannot tell" (when unsure, change nothing and report).
- "Auto-link by shared ID" shows its list first (D-187, D-188).
- A merge of songs with different words needs a second, specific yes.
- A poor scan with a known title is `unsure`, never a correction (D-034).

## 9. Needs its own issue

- Playlist import matches an item to the first song with the same title when the file has no words. If several songs share the title, it should leave the item unmatched and say so.
- Songs already linked but with different words are not looked for. That belongs to the "Linked" list in step 8 of the linked-details plan.
