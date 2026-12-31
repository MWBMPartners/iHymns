# Song titles in Title Case (#2544, decisions D-226 and D-227)

**Goal.** Every song title is shown in Title Case (D-226). Titles typed in or imported are converted as they are saved (D-227).

**Recommendation.** Make the *saved* title right, then show it exactly as saved. That means: convert on every save, clean up
the titles already stored (an admin approves the changes), then remove the re-casing the website does today when it shows a title.

**Why not fix it only on display.** The website already does that, and it cannot work well: it does not know the song's
language, it cannot honour an exception, and the apps, exports, print and share pictures never see it.

## 1. What is true today (read from the code, 31 December 2026)

**Shown in Title Case already.** Two copies of one rule, `toTitleCase()` in `includes/SongData.php` and in `js/utils/text.js`.
Used by: song page, songbook, theme tag and musician lists, songs in a work, home, search, number pad, recently viewed, compare,
favourites, share text, most of set lists, and the page title for shared links (`index.php`).

**Shown as stored:**

| Area | Places |
|---|---|
| Website pages | tune page, identifier page, public profile set lists, work headings, "also known as" lines, structured data and breadcrumbs in `index.php` |
| Services | service one-page view, some set-list announcements, `service-mode.js`, `service-run.js`, `service-broadcast.js` |
| Print and PDF | `js/modules/print.js` (the server PDF uses the same renderer) |
| Pictures | `og-image.php`, both the song card and the set-list card |
| Exports | every format in `format-export.js` and `propresenter-export.js`, plus file names |
| Admin | all lists and pickers, the editor sidebar and preview |
| API | every action; clients receive the stored title |
| Apple apps | everything: iPhone, iPad, Mac, TV, Top Shelf, Watch, widgets, Live Activity, Spotlight, Siri. No title casing code exists |
| Android | everything; reads a bundled `songs.json`, not the API |

The sitemap holds no titles.

**Faults in today's rule** (both copies were run):

| Typed | Shown today | Should be |
|---|---|---|
| The LORD is my shepherd | The Lord Is My Shepherd | The LORD Is My Shepherd |
| Psalm XXIII | Psalm Xxiii | Psalm XXIII |
| The 23rd Psalm | The 23Rd Psalm | The 23rd Psalm |
| McDonald's farm | Mcdonald's Farm | McDonald's Farm |
| YHWH reigns | Yhwh Reigns | YHWH Reigns |
| Holy/santo | Holy/santo | Holy/Santo |
| When the Roll Is Called Up Yonder | When the Roll Is Called up Yonder | unchanged |
| Lead On, O King Eternal | Lead on, O King Eternal | unchanged |
| 'Tis So Sweet | 'Tis so Sweet | unchanged |

The two copies also disagree on an accented letter after a hyphen ("Étude-Élan" in PHP, "Étude-élan" in JavaScript).

**How many titles are affected.** The repo's `data/` folder is now empty. The last `data/songs.json` in git history
(commit `f868bdb0`, 13 April 2026) was counted instead: 3,612 songs in five books, all marked English.

| Songbook | Songs | Changed by today's rule |
|---|---|---|
| MP | 1,355 | 1,232 |
| JP | 617 | 578 |
| CP | 243 | 223 |
| SDAH | 695 | 53 |
| CH | 702 | 52 |
| **All** | **3,612** | **2,138 (59%)** |

About 1,200 are plain sentence case ("A great and mighty wonder"). One is all capitals and one all lower case ("still").
**NOT RUN:** the live database. It is larger and has other languages; step 5 counts it before anything changes.

**Where titles are written.** Five places write `tblSongs.Title`:

1. `songInsertNewRow()` in `includes/song_create.php`: new song, first Save of a draft, duplicate, book-import accept.
2. The single-field save (`metadata_field_update` in `manage/editor/api2.php`).
3. The whole-song save, `editorSaveSongCore()`.
4. `_bulkImport_saveSong()` in `includes/song_importers.php`: the one saver behind every import format.
5. The lyrics ingest API, `includes/lyrics_ingest.php`.

A revision restore (`ed2_applySongSnapshot()`) also writes it. There is **no bulk edit of titles** (bulk actions are verify, tag,
move and delete). **The Apple and Android apps do not create songs.** Apple only sends song *requests*.

**What conversion cannot break.** Song ids, permanent links and addresses do not come from the title. The matching title
(`NormalizedTitle`), search, duplicate finding and "skip existing songs" ignore capitals, so re-importing an old export still
matches (D-163, D-188 and D-196 stand). Work addresses are lower case already and are not recalculated.

## 2. The rule

One PHP function in a new `includes/song_title_case.php`: `songTitleCase(string $title, string $language): string`.
No JavaScript, Swift or Kotlin copy: the server answers with the saved title.

1. **Tidy spaces.** Trim; collapse runs of spaces.
2. **All capitals input** ("AMAZING GRACE"): lower it first, then apply the rest. Keep valid Roman numerals of two or more letters
   and a short list (YHWH, "O'" and "D'" names). "O'ER" becomes "O'er". "Mc" names cannot be told apart, so step 5 marks them doubtful.
3. **Any other input: a word with a capital after its first letter is left alone.** This protects LORD, YHWH, XXIII, McDonald, O'Brien
   and isiZulu words such as "uThixo".
4. **Capitalise every other word**, except small words in the middle: a, an, and, as, at, but, by, for, in, nor, of, on, or, the, to.
   "so", "up" and "yet" leave today's list, because hymnals print "'Tis So Sweet" and "Called Up Yonder".
5. **Small words get a capital** when first, last, after `. ! ? :`, a dash, a slash, an opening bracket or quote, or when a comma follows.
6. **"On", "In" and "By" typed with a capital stay capital if every main word in the title is already capitalised.** So "Ride On in Majesty" survives.
   A person can fix this common case just by typing it.
7. **Apostrophes and digits:** the letter after an apostrophe stays small ("Lord's", "I'm"); a leading one is skipped ("'Tis"); "23rd" is untouched.
8. **Hyphens:** each part is capitalised, with small words inside kept small ("Long-Expected", "By-and-By").
9. **Languages:** see section 6. Scripts without capitals (Chinese, Arabic, Hindi and others) never change. Unknown language (`und`), which
   every new song has until someone sets it: every word is capitalised (D-231, which replaced "treated as English").
10. Running the rule twice gives the same answer.

Language tags are read through `includes/media_language.php`, as the shared language policy requires. The small-word lists are plain data in one map.

## 3. Saving, and keeping an exception

| Write path | What happens |
|---|---|
| New song, first Save, book-import accept | `songDraftNormalise()` converts `title`, which also feeds the snapshot's `Title`. Converting only the insert would be undone by the snapshot |
| `create_song` | Converted |
| Title field edited | Converted. The answer carries the saved title; the box shows it |
| Whole-song save | Converted **only if the title differs from the stored one**, so saving an old song for another reason never alters its title |
| Every import format | Converted once, at the top of `_bulkImport_saveSong()`, so previews show the final title. The report counts them and lists "typed, saved" pairs |
| Lyrics ingest API | Converted when it creates a song. It never renames an existing one |
| Duplicate, move, revision restore | **Not converted.** These copy or bring back a title that was already decided |
| Alternative titles and works | Same rule when added or edited |
| Song requests | Kept as the person typed them; converted when the song is created |

**Keeping an exception.** A tick beside the title: **"Keep my capitals exactly as typed"**. After a conversion the editor says
*Saved as "The Giving Song"* with **Keep what I typed**, which sets the tick and puts the typed title back. Needs only `edit_songs`.
The tick is stored, so later saves and the clean-up respect it. The iHymns export carries it and only that format may set it on import.
In the ingest API it is an optional `titleAsTyped`.

**When a song's language changes** and the rule would now give another title, the title is adjusted (D-232). Section 9
replaces the earlier plan to only offer the new title.

**Database (one card, one batch).** `TitleAsTyped TINYINT(1) NOT NULL DEFAULT 0` on `tblSongs`, `tblSongAlternativeTitles` and
`tblWorks`; and a new `tblTitleCaseChanges` (batch, kind, record id, old title, new title, who, when, undone when) for undo.
Until a site has the card, conversion still works (except as section 9.2 says); the tick is hidden and sending it answers 409.

## 4. Titles already stored

D-032 already rules out automatic fixes and asks for one page, `/manage/data-cleanup` (#2295, not built). This becomes its first section.

- Lists every title the rule would change, old beside new, by songbook and language, with counts.
- **Clear** changes can be selected together, one songbook at a time, with type-to-confirm. **Doubtful** ones (all-capitals names, a changed word
  in a non-English title, one-word lower-case titles such as "still") are ticked one by one.
- **Keep as it is** sets the tick, so the title is not listed again.
- Every change is recorded in `tblTitleCaseChanges`. **Undo this batch** restores each title that has not been edited since.
- Writes `Title` and `NormalizedTitle` together. One activity-log entry per batch; no full revision per song, which would add thousands of large copies.
- Gate: `bulk_edit_songs`. With an API twin (rule #48).
- The three sites share one database, so a change shows on all of them. **Running it is live data work: a fresh backup and the owner's go-ahead first.**
- Each changed song gets a new "last updated" time, so caches and offline copies refresh. Hence one book at a time.

**Copies of titles held elsewhere.** Set lists, favourites and history can hold the title from when the song was added. The server replaces it with
the current title when it sends a set list; the website refreshes local copies from the song index. Nothing rewrites a person's saved list.

## 5. Showing titles

After the clean-up, web pages print the stored title and both `toTitleCase()` copies go. The router's one unrelated use, on a page name, gets a
small local replacement. Removing them earlier would show uncleaned titles; leaving them would overrule every exception.
Apple needs no change: titles arrive correct at the next refresh. Android needs its bundled file rebuilt from cleaned titles, or its later move to the API (D-028).
Exported file names change capitals too, so on a Mac a new export may replace an older file of the same name.

**In scope:** song titles, alternative titles, work titles. **Not in scope:** songbook names, section labels, subtitles, tunes, set-list names and service steps.
Including alternative and work titles is our reading of D-226, because people read them as song titles.

## 6. Owner question

**Should Title Case also apply to songs that are not in English?** You said "always". Many languages normally capitalise only the first word and names,
so a native speaker may find Title Case odd. The website already does it to every language, using English small words.

| Option | "cuán grande es él" (Spanish) | "Großer Gott, wir loben dich" (German) | Effect |
|---|---|---|---|
| **A. Every language, with its own small words (recommended)** | Cuán Grande Es Él | left as typed | Lists look alike. German, Turkish and Azerbaijani are left as typed, because capitals or the letter "i" work differently there |
| B. English only | left as typed | left as typed | Most natural to native speakers. Lists look mixed |
| C. Every language, English small words | Cuán Grande Es Él | Großer Gott, Wir Loben Dich | As today. "Pan de Vida" becomes "Pan De Vida" |

**Recommendation: A.** It keeps "always" and avoids the clear mistakes. The tick covers the rest. Starting lists: Spanish, French, Portuguese, Welsh and
Swahili, each checked by someone who reads the language. A language with no list gets a capital on every word.
**Does it block anything?** No. Until answered, titles marked as another language are saved as typed; English and unknown are converted.

Settled from existing decisions, not asked: the exception tick; admin-approved clean-up (D-032); scope; the small-word changes in section 2.

## 7. Steps

Built by Sonnet (medium effort) unless stated.

| # | Step | Check before moving on |
|---|---|---|
| 1 | Rule, small-word map, shared test cases | Table test passes |
| 2 | Database card and `schema.sql` | Schema and migration checks pass |
| 3 | Conversion on every write path in section 3; import report | Real-database tests for each path |
| 4 | Editor: tick, "Saved as", language prompt. `api-docs.yaml` | Browser test |
| 5 | Clean-up section, API twin, undo. First, a read-only count of live titles by book and language | Tested on a copy of the database |
| 6 | Opus review of 1 to 5 (high effort) | No serious finding |
| 7 | **Owner:** backup, approve, run book by book | Counts reach zero, apart from kept titles |
| 8 | Fresh titles in set lists, favourites and history; remove `toTitleCase()`; Opus check | Section 8 display check |
| 9 | Haiku: help pages, What's New (website and Apple), changelog, wiki, #2544, #2295 | |

Step 8 must reach a site only after step 7. Steps 1 to 5 can be released on their own.

## 8. Tests

- **Rule table** (`tests/fixtures/title-case.json`): every example here, plus curly and straight apostrophes, brackets, dashes, all capitals,
  accents, caseless scripts, each language list, and "twice gives the same".
- **Write-path check, derived from the code:** finds every statement writing `tblSongs.Title` and fails unless it goes through the rule or carries a stated
  exemption (duplicate, restore, clean-up). Prove it fails by removing one call.
- **Real database, per path:** converted; tick respected; unchanged title untouched; draft snapshot does not undo it; restore is exact; works without the card.
- **Every import format:** one small file each, sentence-case title, checked in the preview and in the saved song.
- **Re-import:** export, change capitals, import again: skipped as existing.
- **Clean-up:** batch, undo, a title edited after the batch is left alone, kept titles never return.
- **Display check:** after step 8 no `toTitleCase` remains, and a kept title ("still") appears exactly so on the song page, search, set list, print, share picture and API.
- **Apple:** a kept title decodes and shows unchanged, using the isolated test script only.

## 9. When a language is set later (D-231, D-232)

**Goal.** A title with no language set has every word capitalised (D-231). When the language is set or changed, the title is
adjusted to that language's rule (D-232), without losing what was first typed.

**The problem.** Today only the converted title is stored. "Großer Gott, wir loben dich", imported with no language, becomes
"Großer Gott, Wir Loben Dich". When someone then sets German, whose titles stay as typed (D-228), the typed form is gone.
English has a smaller version of it: "Abide In Me" keeps its capital "In", because rule 6 reads it as deliberate.

**The design in three lines.**

1. Keep the typed wording beside the title, in one new column, whenever conversion changed it.
2. One function adjusts titles after a language is written. Every place that writes a song's language calls it.
3. It always starts again from the typed wording, so a wrong language is put right by setting the right one.

### 9.1 The new column

`TitleTyped VARCHAR(500) NULL DEFAULT NULL` on `tblSongs`, and `VARCHAR(255)` on `tblSongAlternativeTitles` and `tblWorks`, after `TitleAsTyped`.
It holds the wording the title was made from. NULL means the title itself is that wording.

It joins the existing "Title Case song titles" card. That card is on none of `alpha`, `beta` or `main` (checked 31 December 2026), so
this is still one batch (rule 20). The card already adds each column only if it is missing, so a test database that ran it can run it again.

| Event | `TitleTyped` becomes |
|---|---|
| A person or an import gives a title, and conversion changes it | The wording given (see "small corrections" below) |
| The same, and conversion changes nothing, or the tick is on | NULL |
| A title is changed automatically (this section, or the clean-up) | Unchanged if it can be trusted; otherwise the title as it was before |
| The tick alone is set or cleared; a clean-up batch is undone | Unchanged |
| Revision restore, duplicate | Copied with the title; NULL if the old copy has none |
| Song moved to another songbook | Unchanged (same row) |

**Can it be trusted?** Only if `ihymns_normalize_title()` gives the same answer for it and for `Title`. Otherwise something changed the title without it, and
it is ignored. That fold treats Turkish "ı" and "i" alike, which a plain lower-case comparison does not (checked).

**Small corrections.** Someone fixing one word edits the converted title, so taking their text whole would lose the typed capitals of every other word.
When the new text, the stored title and the trusted typed wording have the same number of words, each word that is *identical to the stored title's word in that place*
keeps its typed form; a changed word uses the new text. In every other case, or if the typed wording is all capitals or all small letters, the new text is
kept whole. This affects only `TitleTyped`. The title is always made from what the person entered.

The iHymns export does not carry `TitleTyped`; it exports the title as shown. The database backup carries it. No public answer includes it.

### 9.2 Saving a title

`songTitleForSave()` stays for the pure rule. A new function in `song_title_store.php` is what writers call:

`songTitleToSave(\mysqli $db, string $table, string $given, string $language, bool $asTyped, ?array $stored = null): array{title, typed}`

`$stored` is the existing title and typed wording, when there is one. A second function, `songTitleSetTyped()`, writes the column, and does nothing without it.

**Before the card has run** there is nowhere to keep the typed wording. So:

- a title with **no language set is saved as typed**, and the clean-up page lists it once the card has run;
- a title with a known language is converted, as now;
- section 9.3 changes nothing.

This delays D-231 on a site without the card. Converting would destroy the only copy of the typed capitals. The three sites share a database, so one run covers all.

**Titles converted before the column existed** can only be on test databases. They have no typed wording and follow the "nothing to put back" row in 9.3.
Live titles were never converted, so they are still their own typed wording.

### 9.3 Adjusting titles after a language is written

`songTitlesFollowLanguage(\mysqli $db, array $songsBefore, array $altsBefore = [], ?int $userId = null, ?string $batch = null): array{changed, check, clashes}`

It goes in a new `includes/song_title_language.php`. `$songsBefore` is song id => language before the write; `$altsBefore` is the same for alternative titles
whose own language changed. The caller runs it **inside its own transaction, after the language is written**.

**What counts as a change of language:** `songTitleCaseLanguage()` gives a different answer before and after.

| Change | Result |
|---|---|
| Not set, to a language | Adjusted |
| One language to another | Adjusted. The title should always match the song's language |
| Cleared | Every word capitalised (D-231); the typed wording is kept |
| `en` to `en-GB`, `pt-br` to `pt-BR`, `ger` to `de`, empty to `und` | Same rule, nothing happens |
| Language sent again unchanged | Nothing happens, so an old title is not altered by an unrelated save |

**For each title:**

| Situation | New title |
|---|---|
| Ticked "keep my capitals" | Never changed |
| The new language has a rule, or none is set | `songTitleCase()` of the typed wording, or of the title if there is none |
| German, Turkish or Azerbaijani, and the typed wording has both capitals and small letters | The typed wording |
| Same, but nothing to put back, or the typed wording is all capitals or all small letters | Unchanged, and reported in `check` so a person looks at it |

The last row avoids replacing a readable title with "GROSSER GOTT", which D-226 rules out. The typed wording stays stored.

**Which titles follow a song:** its main title, and its alternative titles with no language of their own. An alternative title with its own language follows only that.

**Works** have no language of their own. After a song's language changes, look at each work holding it. Adjust the work's title only when all its songs *with a
known language* now share **one**, and that differs from before (worked out from the same songs using `$songsBefore`). Otherwise leave it:
an English work must not lose its capitals because a German translation was added. Adding or removing songs does not adjust a work; the clean-up page lists any mismatch.

**Each change writes** `Title`, `TitleTyped`, for a song `NormalizedTitle`, and the song's `UpdatedAt`, through `titleCleanupWrite()` (moved to `song_title_store.php`).
Song ids, links and work addresses do not change. Duplicate matching ignores capitals, so it is not affected.
If two alternative titles of a song would become the same (database error 1062), that one is left and named in `clashes`. Any other error rolls everything back.

### 9.4 Every place that writes a song's language

| Place | What to do |
|---|---|
| Editor and API field save (`metadata_field_update`, `language`) | Call it before the revision copy is made, so the copy holds the new title |
| Whole-song save (`save_song_core.php`) | Call it after the upsert, before the revision copy. If the title changed too, it is already right and nothing more happens |
| "Apply language to all songs" (`apply_song_language` in `manage/songbooks.php`) | Put the update in a transaction. Read the songs' languages first with `FOR UPDATE`. Pass a batch id. **Also fix:** "songs with no language" must include `und`. Today it means only NULL or empty, so it skips every new song |
| Language-tag rename (`languageTagRemap()`) | The same, for its `tblSongs` and `tblSongAlternativeTitles` updates, each in its own transaction. Add an optional user id |
| Database card `migrate-backfill-song-language-from-songbook.php` | Call it before the commit, loading the file through `IHYMNS_INCLUDES_DIR` (rule 41). Batch id |
| New song, first Save, book-import accept, every import, lyrics ingest | Nothing: title and language arrive together, and these never change an existing song's language |
| Revision restore, duplicate | Nothing: both copy a title already decided |

### 9.5 What people see

The "For this language the title would be… Use it" offer goes, with `titleSuggestion` in the API. A language save answers instead with:
`title` and `previousTitle` when the title changed; `titleCheck: true` when a person should look; `titleTyped` when there is typed wording that was not used.

- **Changed:** the Title box shows the new title and *Title changed to "…" to match the language.* with **Keep the earlier capitals**, which sets the tick and puts the earlier title back on Save.
- **To check:** *Titles in this language are kept as typed. Please check the capitals.* with **Use what was typed** when `titleTyped` is there.
- If the person has typed something else in the Title box since, leave the box alone. The editor already sends the language before the title.
- "Apply language to all songs" and the tag rename report: "N titles adjusted, M to check". Their confirm text says titles will be adjusted.

A title edited by hand after an automatic change is an ordinary edit: it is what counts from then on. If the language changes again it is adjusted again,
unless the tick is on. The tick is the one way to fix a title for good.

### 9.6 Log and undo

- **One song:** one activity-log entry, `song.title_case.language`, with the old and new titles and languages. The normal song history can restore it.
- **Many songs:** every change also goes in `tblTitleCaseChanges` under one batch, so it appears under "Changes made" on the clean-up page with the existing **Undo**. One log entry holds the counts.
- Undo puts the title back, not the language. No new column is needed for this.

### 9.7 The clean-up page

- It fills `TitleTyped` with the old title when it changes one, unless trusted wording is already there.
- A title with no language set is **not** doubtful for that reason: "Select all clear changes" includes it (D-233). A work whose songs have no language is the same; one whose songs have different languages stays doubtful. The page suggests setting the language first where it is known.

### 9.8 Steps

Sonnet, medium effort, in this order. One commit each, tests first. Step 0 (D-231 in the rule itself) is being built separately and must land first.

| # | Step | Files | Tests |
|---|---|---|---|
| 1 | The column | `migrate-title-case.php` (three columns, three `@migration-adds` lines), `schema.sql` with identical text, the probe in `migration-registry.php` | Schema and registry checks. On a real database: run twice; run over the earlier version of the card |
| 2 | `songTitleToSave()`, `songTitleSetTyped()`, the trust check and the small-correction rule | `song_title_store.php` | Table test: typed kept; NULL when unchanged or ticked; one word corrected; a word added; all capitals; "ışık"; wording that no longer matches is ignored |
| 3 | Every title writer uses them: create, draft, field save, whole-song save, imports, ingest, alternative titles, works. A browser's own `TitleTyped` is dropped from a draft, and the field save refuses it as a field. Restore and duplicate copy it. The case with no card | The files listed in `test-title-case-write-paths.php`, and `ed2_applySongSnapshot()` | Extend `test-title-case-write-paths-db.php`: per path, both columns are right; restore brings both back; an old revision gives NULL; without the card a title with no language is saved as typed |
| 4 | `songTitlesFollowLanguage()` | New `song_title_language.php` | New `test-title-follows-language-db.php`: every row of both tables in 9.3; alternative titles with and without their own language; a work with one language, with two, and with a German song added; a clash; an error rolls back title and language together |
| 5 | Call it from the five places in 9.4, with the `und` fix, log and batch | As listed | One test per place through the real page or API: German import, language set, typed wording back; whole book, then Undo; tag rename. **New guard**, reading every write of a song's `Language` from the code: it must call the function or carry a stated reason. Prove it fails with one call removed |
| 6 | Editor messages; remove the offer; `api-docs.yaml` | `title-case-box.js`, `metadata-tab.js`, `api2.php`, `songbooks.php`, `languages.php` | Change the two existing "offer" tests to expect the adjustment. Screen test: changed, to check, box edited meanwhile, tick on |
| 7 | Clean-up page (9.7) | `title_case_cleanup.php`, `data-cleanup.php` | Typed wording filled and survives Undo; a title with no language is not doubtful (D-233) |
| 8 | Opus check, high effort. Then help pages, changelog, What's New, `DEV_NOTES.md` and #2544 | | No serious finding |

**Release order:** run the card straight after the release that carries it. Nothing here changes a stored title until someone sets a language or approves a clean-up.

**Settled from recorded decisions, not asked.** A changed or cleared language counts as well as a first one (D-226, D-231). The tick wins (D-227). All-capitals wording is not put
back (D-226). Without the card, a title with no language waits (never lose the only good copy). **No question for the owner.**
