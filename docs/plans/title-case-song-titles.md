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
   every new song has until someone sets it, is treated as English.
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

**When a song's language changes** and the rule would now give another title, the editor offers the new title. It never changes it silently.

**Database (one card, one batch).** `TitleAsTyped TINYINT(1) NOT NULL DEFAULT 0` on `tblSongs`, `tblSongAlternativeTitles` and
`tblWorks`; and a new `tblTitleCaseChanges` (batch, kind, record id, old title, new title, who, when, undone when) for undo.
Until a site has the card, conversion still works; the tick is hidden and sending it answers 409.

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
