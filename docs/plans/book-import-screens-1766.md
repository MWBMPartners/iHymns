# Book import: finding, reading and reviewing a book (#1766, steps 4 and 5)

**Date:** 31 December 2026. **Status:** ready to build. **Planned by:** Opus. **Built by:** Sonnet, medium effort. **Reviewed by:** Opus at high effort, then Codex.

Step 3 (`docs/plans/book-import-inbox-1766.md`) built the inbox: tables, storing, deciding, corrections. Nothing on screen uses it. This plan adds the screens and the few functions they still need.

**Decisions followed, not reopened:** D-034, D-166, D-172, D-185, D-186, D-195, D-198, D-226 to D-228 (Title Case comes from the shared song save; add no title code here). Project rules 19, 20, 29, 31, 33, 35, 41, 43, 48, 57, 58, 59.

**No database change.** Every column needed already exists.

**Never:** read, fetch, store or show anything from a book the Archive only lends. Never read `_temp/`.

## 1. The commits

Both steps are too big for one commit. Build in this order; each part is useful by itself.

| Commit | What it gives | Useful alone because |
|---|---|---|
| **4a** | Functions and API: search, look at a book, add it, tick, read the whole book | A real book can be read into the inbox through the API and the result checked before any screen is drawn |
| **4b** | The page "Import a book" | A person can do all of 4a |
| **5a** | Review screen: page picture beside the words, edit, accept, turn down and the other answers | New songs can be accepted |
| **5b** | Split, join, corrections, and the page "Proposed corrections" | Completes the decisions |
| **5c** | Remove a withdrawn book's stored words and pictures | Step 3's plan gave this to step 5 |

After each: full tests, commit, push, comment on #1766, update `docs/HANDOFF.md` and the changelog.

## 2. Measured facts this rests on (31 December 2026)

Two openly downloadable books, from this Mac. Nothing was tried on the web host.

- **The Archive's speed varies a lot.** One 13 MB word-position file took 2 s; a 7 MB one took 55 s. Today's one-go download stops at 60 s, so a big book on a slow day would fail. The Archive answers part requests (`Range`, status 206) with identical bytes. So the file is fetched **in parts**.
- **The rest is cheap.** 422 pages and 149,075 words: reading every page took 0.1 s; `iaLayoutSegment()` took 0.8 s and 41 MB of memory, and found 628 pieces.
- **"Below 60 is doubtful" is wrong for older scans.** In a book read by newer software, correct words score 80 to 97 and 29% of words are below 60. In the older one, correctly read words score 9 to 69 and 95% are below 60, so nearly every song would be flagged. Fixed in 4a.
- **Page names match pictures.** The word file's page `X_0050.djvu` is picture `X_jp2.zip/X_jp2/X_0050.jp2` (sizes agree on seven pages, words checked on one). Do **not** count pictures: that book has 424 pictures and 422 pages of words.
- **A page picture** at half size is about 200 KB and took 3 s, straight from the item's own server with no redirect. The `archive.org/download/...` address does redirect, and we never follow redirects, so do not use it.
- The plain text file of that book has no page breaks at all.

## 3. Rules for all five commits

- **One set of actions.** The pages have no POST handling. Their scripts call `/api?action=` (the pattern of `/manage/linked-songs`), as a native app would. So `tests/php/test-manage-action-api-coverage.php` needs **no** new entries. If it asks for one, a page action crept in: remove the action.
- **`api.php` stays small.** Two case groups only, each copied from `case 'admin_linked_details'` (method, sign-in, permission, same-origin check, `sendJson`, `server_error` in the catch). Each calls one function in the new `includes/import_inbox_api.php`: `importApi($db, $action, $query, $body, $userId): array` or `importQueueApi(...)` with the same arguments. These check the types of what was sent (422 `bad_request`) and call the functions below, all of which return `['status' => int, 'body' => array]`. Refusal bodies carry `reason` and `error`; scripts branch on status and `reason`, never on the sentence.
- **Permission:** `import_scanned_books` for every `admin_import_*` action; `review_lyrics_queue` for every `admin_lyrics_queue*` action. Both exist already and are locked to admins.
- **New files are named `includes/import_inbox_*.php`**, so the guard finds them by itself.
- **Standards:** B07 full-form PHP in new files (no `? :`, `??` or `match`); follow the surrounding style in edited ones. New SQL: prepared, names in backticks. In a `catch` inside a transaction, first rethrow when `songRelocateIsTransactionFatal($e)`. No network call while a transaction is open.
- **Staff song reads** carry the `@pd-scope-exempt` / `@disabled-visible` / `@deleted-visible` markers, copied from `import_inbox_decide.php`.
- **Scripts:** a screen module plus a `-state.js` module of pure decisions that Node can test. Values go on the page as text, never HTML. `apiFetch`, `confirmDialog`, `timeElement`, `announce`; no native `alert` or `confirm`.
- **Is the book still open?** Fetching the word file or a picture, and showing an item, may use an answer from the Archive **up to 10 minutes old**; storing the songs, accepting and sending a correction always ask live (the last two already do). This is our reading of D-166: asking live costs 1 to 7 seconds each time, too slow for every page turn.

### Shared files that will be touched

Two other pieces of work are in this checkout (Title Case in `api.php`, `api2.php`, `api-docs.yaml` and song saves; the restore pause in admin pages and Setup). Pull first, keep these edits small, and commit only your own lines.

| File | Commits |
|---|---|
| `api.php`, `api-docs.yaml` | 4a (also two lines in `admin_songbook_create`), 5a, 5b, 5c |
| `manage/includes/admin-links.php`, `manage/help.php` | 4b, 5b |
| `manage/entitlements.php` (one description) | 4b |
| `includes/import_inbox*.php`, `includes/ia_client.php`, `includes/ia_layout.php` | not shared with that work |

## 4. Commit 4a: functions and API for finding and reading

### 4.1 `includes/ia_client.php` (add)

| Function | What it does |
|---|---|
| `_iaHttpGet($url, $timeout, $max, ?string $range = null)` and `_iaCurlGet(...)` | Optional `Range` header. The test hook is called as `$transport($url, $range)`; existing one-argument hooks keep working |
| `iaSearchTexts(string $words, int $page): ?array{total:int,books:list}` | `/advancedsearch.php` through `_iaResolveUrl`, `mediatype:texts`, title words only (letters and digits kept, all else becomes a space), 20 rows, 15 s, 1 MB. Fields: identifier, title, creator, publisher, date, collection, imagecount. Each may be missing, a string or a list. `null` = no answer |
| `iaPickWordBoxFile($id, $metadata): ?array{fileName,size,md5,urls}` | The choosing part of `iaFetchWordBoxes()`, moved out; that function now calls it. No behaviour change |
| `iaFetchPart($id, $picked, int $from, int $length): ?string` | One part. Status must be 206 and the length exact; status 200 only when the whole file was asked for. Refuses when `iaAccessRefusal` says so |
| `iaFetchPagePicture($id, $metadata, string $remoteRef): ?string` | `/BookReader/BookReaderImages.php?zip={dir}/{zip}&file={inner}&id={id}&scale=2&rotate=0` on the item's `server`, then `d1`, `d2`, checked as `_iaDatanodeUrl()` does. `remoteRef` must match `~^([^/]+_jp2\.zip)/([^/]+_jp2/[^/]+\.jp2)$~`. 12 MB, 30 s |
| `iaCachedMetadata(..., ?int $maxAge = null)`, `iaMayShowSaved($db, $id, int $reuseSeconds = 0)` | 0 keeps today's behaviour: always live. Const `IA_OPEN_CHECK_REUSE = 600` |

Search results in `inlibrary`, `printdisabled` or `internetarchivebooks` get `lendingOnly: true`: shown, not selectable. That is only a hint. The real test is the live metadata when a book is looked at, added and read.

### 4.2 `includes/ia_layout.php` (add)

- `iaLayoutPages(string $path): \Generator`: streams the file with `XMLReader` (`LIBXML_NONET`), one page at a time: `page` (counting every `<OBJECT>` from 1, as the splitter does), `name` (the PAGE value), `text` (one line per LINE), `words` (`[word, left, top, width, height, sureness]`, positions in ten-thousandths of the OBJECT's width and height, held within 0 to 10000). `coords` are left, bottom, right, top. Same limits as `_iaLayoutReadRows()`. A damaged file throws.
- `iaLayoutSurenessUsable(int $words, int $low): bool`: false when more than half the words that carry a figure are below `IA_LAYOUT_DOUBT_BELOW`. The figures then are not a percentage.
- `iaLayoutSegment()` uses it for the whole book: when false, every `doubtful` is `null` ("not given"). Keep the label `layout-2`: nothing else changes, and saved Scan Import comparisons must keep matching.

### 4.3 `includes/import_inbox.php` and `import_inbox_store.php` (add)

- `importSourceUpdate($db, $sourceId, $version, ['partLabel','language'], $userId)`: 409 `changed_elsewhere`, 422 `bad_language`, 404 `no_source`. Language goes through `mediaLanguageTagForStorage()`; empty is NULL. Raises `Version`.
- `importRunEnd($db, $runId, 'failed'|'cancelled', string $why, $userId)`: ends a queued or running reading; 409 `run_closed` when finished. It must work after a check is withdrawn (an abandoned reading stops the songbook being switched on), so it goes in the guard's `$notWords` with that reason.
- `importItemsStore()` takes `options.splitter` and saves it on the run.
- `_importItemDraft()` (`import_inbox_decide.php`) uses the source's `Language` instead of `und` for an item nobody has edited; pass it in from `_importOnItem()`. NULL stays `und`.

### 4.4 `includes/import_inbox_archive.php` (new)

- `importArchiveSearch($db, $words, $page)`: 200 `{total, page, books:[{item, title, creator, publisher, date, pages, lendingOnly, sourceId}]}`. `sourceId` is set when the book is already in the inbox. 422 `bad_request`, 429 `slow_down` with `retryAfter`, 502 `archive_unreachable`.
- `importArchiveLook($db, $linkOrId)`: `ihymns_canonical_ia_identifier()`, then live metadata. 200 `{item, title, creator, publisher, date, pages, copyright, licenseUrl, language, hasWordPositions, hasPictures, sourceId}`. 422 `not_an_archive_item`, 422 `borrow_only`, plus the last two above. Language through `mediaLanguageReadExternal()` (`eng` gives `en`; "English" gives null).
- `importArchiveAdd($db, $linkOrId, $partLabel, $userId)`: live metadata, `importSourceCreate()` (which refuses borrow-only again), then `importSourceUpdate()` for a new one only. 200 `{sourceId, created}`.
- `importArchiveCheck($db, $sourceId, $kind, $ticked, $reason, $userId)`: for `checked`, builds the facts from metadata **fetched by the server**, never from the browser; then `importCheckRecord()`. `withdrawn` asks nobody: it must work when the Archive cannot be reached.

**Reading** is a chain of short requests the browser repeats until `done`. Closing the page loses nothing.

`importReadStart($db, $sourceId, $clientRef, $userId)`: live open check, `importRunStart()` with route `archive`, engine = the item's `ocr` field. Another reading of this source queued or running: 409 `already_reading` with its `runId`. Files in `reading/` older than 24 hours are removed here.

`importReadNext($db, $runId, $userId)`: does the next piece of work for at most about 10 s and answers 200 `{runId, stage, done, total}`.

| Stage | Known by | Work |
|---|---|---|
| `download` | Working file incomplete | `appWeb/uploads/imports/reading/<runId>.part`, folder from `importFilesRoot()`, mode 0700. Parts of 2 MiB, 25 s each at most, repeated until 10 s have gone. At the end compare size and `md5` with the metadata; if wrong, delete it and start again; after a second failure the reading ends (502 `damaged_download`), so the file is not fetched for ever. Then rename to `<runId>.xml`. `done`/`total` are bytes |
| `pages` | File complete; pages stored for this run < pages in the file | `iaLayoutPages()`, skip those stored, `importPageStore()` 20 at a time. `sureness` and `confidence` are null when the figures are not usable. `remoteRef` built from the page name only if the metadata lists that `_jp2.zip`; otherwise null |
| `songs` | All pages stored | **Live** open check. `set_time_limit(300)`. `phpEnsureMemoryFor(3 × file size + 32 MB)`; if refused, end the run as failed and answer 413 `too_large_here`. `iaLayoutSegment($xml, $dropped)`, or `iaRecSegmentOcr(..., [], $dropped)` on `iaCachedFulltext()` when that finds nothing. `importItemsStore($db, $runId, $pieces, ['dropped' => $dropped, 'splitter' => ...])`. Delete the working file |
| `done` | Run finished | Adds `items`, `replaced`, `notReadAgain` |

- No word-position file: skip `download`; store pages only if the text has form feeds; otherwise go straight to `songs`.
- Two tabs on one run: `GET_LOCK('ihymns_import_read_' . $runId, 0)`; not got: 409 `busy`, and the browser waits 3 s.
- The working file is not there (another server folder, or tidied): start `download` again. Pages already stored answer `alreadyHad`.
- 429 and 502 leave the run open, so "Carry on" works. Withdrawn check: 409 `not_checked`. Now borrow-only: 422 `borrow_only`, run ended as failed.
- `importReadStop($db, $runId, $userId)`: `importRunEnd('cancelled')`, delete the working file. Pages already stored stay.

### 4.5 `includes/import_inbox_read.php` (new, reads only)

- `importSourcesList($db)`: `{sources:[{sourceId, title, partLabel, creator, songbook:{id,abbr,name,hidden}|null, checked, reading, counts:{state:n}, updatedAt}]}`, newest first, 200 at most.
- `importSourceView($db, $sourceId)`: `{source, songbook, check:{kind, madeBy, madeAt, evidenceText, publishedYear, reason}|null, runs:[{runId, status, pagesDone, startedBy, startedAt, finishedAt, errorText, splitter, dropped}], counts, toCheck, version, wordsVisibleToEveryone}`. Counts come from `State`. `wordsVisibleToEveryone` is true unless `content_gating_enabled` is `'1'`.

### 4.6 API actions

| Method and action | Sends | Calls |
|---|---|---|
| GET `admin_import_search` | `q`, `page` | `importArchiveSearch` |
| GET `admin_import_look` | `item` | `importArchiveLook` |
| GET `admin_import_sources` | | `importSourcesList` |
| GET `admin_import_source` | `id` | `importSourceView` |
| POST `admin_import_source_add` | `{item, partLabel}` | `importArchiveAdd` |
| POST `admin_import_source_update` | `{sourceId, version, partLabel, language}` | `importSourceUpdate` |
| POST `admin_import_source_book` | `{sourceId, songbookId}` | `importSourceSetTarget` |
| POST `admin_import_check` | `{sourceId, kind, ticked, reason}` | `importArchiveCheck` |
| POST `admin_import_read_start` | `{sourceId, clientRef}` | `importReadStart` |
| POST `admin_import_read_next` | `{runId}` | `importReadNext` |
| POST `admin_import_read_stop` | `{runId}` | `importReadStop` |

Also `admin_songbook_create`: accept `is_disabled` (true only when exactly `true`), pass `isDisabled` on, and catch `SongbookAdminHiddenUnavailableException` as 409 `hidden_unavailable`.

Each action gets a path in `api-docs.yaml` under a new tag "Admin — Book import": fields, statuses and reason words.

### 4.7 Tests for 4a

- `tests/php/test-import-archive-db.php` (new; copy the start of `test-ia-persist-run-db.php`, use `fixtures/import_db.php`). `$GLOBALS['ia_test_transport']` serves an **invented** three-page book, honouring `$range`. Cover: the whole chain; stopping and carrying on in each stage; working file deleted half way; a wrong md5; 429; a book that becomes lending-only between pages and songs (no items stored, run failed); `dropped` saved on the run; two calls at once (`busy`); no word file; text without page breaks; stop, then `importInboxBookMayOpen()` no longer says "being read".
- `tests/php/test-ia-layout-splitter.php` (add): positions; the page numbers of `iaLayoutPages()` equal the splitter's `pageGuess`; both kinds of sureness.
- `tests/php/test-import-api.php` (new, `lib/live_http_harness.php`, as `test-linked-details-api.php`): every action in turn, signed out 401, editor 403, wrong method 405, cookie with no same-origin header 403. **Read the list of actions from `api.php`**, so one added later is covered.

### 4.8 Guards to change in 4a

- `test-import-inbox-guard.php`: `$notWords` gains `importRunEnd`; `$mayCall` gains `'public_html/api.php' => ['importApi']`.
- `test-ia-reconcile-guards.php` section 5: allow `includes/import_inbox_archive.php` to require both Archive files. It must not write any song table.
- `test-ia-open-only.php`: every new function that fetches a file or picture asks `iaAccessRefusal` first. Only `importReadNext`, the picture action and the item reads may pass a reuse time to `iaMayShowSaved`; accept and send never do.
- `fixtures/orphan-allowlist.php`: one line per action, removed again in 4b, 5a and 5b as the screens call them.

Break each new guard once, see it go red, put it back.

## 5. Commit 4b: the page "Import a book"

**Files:** `manage/book-import.php` (gate, headings, empty containers), `js/modules/book-import.js`, `js/modules/book-import-state.js`. Menu, under Song Library, just before Scan Import: `['book-import', '/manage/book-import', 'bi-journal-arrow-down', 'Import a book', 'import_scanned_books', 'Song Library']`. Rename the menu text, heading and help title "Scan Import" to **"Compare a scan"** (it imports nothing), and the permission's description to match. Addresses, ids and log names stay.

**Address:** nothing = find and list; `?source=ID` = one book. 5a adds `&item=ID` and `&show=`.

**Find:** one box, "Paste an Internet Archive link or ID, or type part of the title". A link or ID (contains `archive.org/`, or has no spaces and looks up successfully) goes to `look`, else to `search`. Lending-only rows have no button and say "The Archive only lends this book, so it cannot be imported." Below: "Books in the inbox", a responsive, sortable table (rule 13).

**One book**, four numbered parts. A later part says what it waits for.

1. **About the book.** What the Archive lists, a link to it, "Volume or part" and "Language of new songs" (`ietf-language-picker.js`). Saved with Save (rule 58, `edit-form-guard.js`).
2. **Songbook.** Pick one, or "Make a new songbook, hidden until you are done" (name, abbreviation, "This is a published songbook" ticked): `admin_songbook_create` with `is_disabled: true`, then `admin_import_source_book`. Shown only with `manage_songbooks`. Say plainly: "Choose the exact edition. Songs you accept go into this songbook."
3. **Checked.** The known year and copyright words, or "The Archive gives no year or copyright information." Then the tick:
   - "I have checked that we may publish the words in this book on this website."
   - When `wordsVisibleToEveryone`: "Everyone who visits the website will be able to read the songs you accept, once the songbook is switched on. A church's song licence does not necessarily cover publishing words on a website."
   - Any year is accepted, with no extra question (D-186). Shows who ticked and when (rule 59). "Take back this check" needs a reason and then says how many songs were already accepted.
4. **Read the book.** "Read this book" with a progress bar (`role="progressbar"`, announced at each stage, not each step). "You can close this page and carry on later." An open reading shows "Carry on" and "Stop". Wait 5 s after `archive_unreachable`, `retryAfter` after `slow_down`, and give up asking after 5 failures in a row. Afterwards: counts by state, and from `dropped`: "12 short pieces and 11 pages (97, 138, ...) were not turned into songs. Check them in the book." No page positions: "This scan does not say which page each song is on, so pictures cannot be shown."

`clientRef` is `crypto.randomUUID()`, kept in memory until the start is answered.

**Tests:** `tests/php/test-book-import-page.php` (as `test-linked-songs-page.php`), `tests/test-book-import-state.js`, `tests/test-book-import-screen.js` (as `test-linked-songs-copy.js`: ticking is required, loop until `done`, `busy` waits, a failure stops). Guard: `$mayCall` gains `manage/book-import.php => ['importInboxReady']`. `test-admin-gate-parity.php`, `test-unsaved-guard-coverage.js`, `test-no-native-dialogs.js`, `test-native-feel.js` must pass. Help topic in `manage/help.php`.

## 6. Commit 5a: reviewing songs

### 6.1 Reads, added to `includes/import_inbox_read.php`

- `importItemsList($db, $sourceId, ['show','after'])`: `show` is `waiting` (default), `look` (waiting and flagged), any state name, or `all`. In book order, 100 at a time: `{items:[{itemId, version, number, title, firstLine, pageStart, pageEnd, state, check, flags, proposed, matchSongId}], next, counts}`.
- `importItemView($db, $itemId)`: `{item:{itemId, version, state, printedNumber, pageStart, pageEnd, machineTitle, draft, edited, hints, flags, leftOut, doubtful, note, decidedBy, decidedAt, songId}, source:{sourceId, title, open}, songbook, match:{songId, title, number, sections:[{id,type,number,lines}]}|null, pages:[{page, fileId, canFetch, boxes}], previous, next, before, after}`. `draft` is `_importItemDraft()`. `boxes` are the positions of words below 60 on that page, 300 at most. `before` and `after` are `{itemId, version, title}` for joining.
- Both check the Archive book is open (10-minute reuse): 409 `source_closed` with the sentence, and no words sent.
- 404 `no_source`, `no_item`.

### 6.2 Pictures

- `importPagePicture($db, $sourceId, int $page, $userId)` in `import_inbox_archive.php`: a stored file that is still on disk is returned; otherwise fetch one picture (`iaFetchPagePicture`), write it to a temporary file, `importFileStore(..., ['pageNumber' => $page])`. 200 `{fileId}`; 404 `no_picture`; 409 `source_closed`; 429; 502; 507 `storage_full`.
- `manage/import-file.php`: GET `?id=`. Same gate as the page, but answers 403 with no body. Reads the row through `importFileServeRow($db, $id)` (`import_inbox_files.php`): path under `importFilesRoot()` (`realpath` checked), type from the row and in `IMPORT_PICTURE_TYPES`, book still open. Headers: that type, `nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, `Cache-Control: private, max-age=600`, `Content-Disposition: inline`. Missing: 404, no body. Pages use the address without `.php`.

### 6.3 API actions

GET `admin_import_items` (`source`, `show`, `after`), GET `admin_import_item` (`id`), POST `admin_import_page_picture` `{sourceId, page}`, and one POST per answer, each sending `itemId` and `version`:

| Action | Also sends | Calls |
|---|---|---|
| `admin_import_item_edit` | `draft` | `importItemEdit` |
| `admin_import_item_accept` | `confirmDifferent` | `importItemAccept` |
| `admin_import_item_reject` | `note` (needed) | `importItemReject` |
| `admin_import_item_set_aside` | `note` | `importItemSetAside` |
| `admin_import_item_already_there` | `songId` | `importItemAlreadyThere` |
| `admin_import_item_reopen` | | `importItemReopen` |

### 6.4 The screen (`js/modules/book-review.js`, `book-review-state.js`, on `book-import.php`)

`?source=ID&show=` is the list; `&item=ID` is one song. On a wide screen the page picture is on the left and the words on the right; on a phone, picture above words, with "Page 41 of 41 to 42" and a zoom button. The picture's text alternative is "Page 41 of the book".

- Title, number, language and sections (type, number, lines), each editable. "As read: …" beside the title whenever the machine's title differs.
- **Why to look:** each flag as one plain sentence, from one list in `book-review-state.js`. A test compares its keys with `IMPORT_CHECK_FLAGS` (which holds them all).
- **Doubtful words** (D-034): boxes over the picture, each with a border as well as a colour, and a button per word that selects it in the text. When `doubtful` is null: "This scan does not say which words it was unsure of."
- **Left out of the words:** the `leftOut` lines with "Put back", which adds the line to the end of a section the person picks.
- **Names read from the page:** writers and tune as hints, in the shared search boxes (`place-search.js` on `/manage/editor/api2?action=tune_search` and `?action=credit_search`, as the song editor uses them), each saved only when "This name is right" is ticked.
- If a song matches: its words beside these, and "This song is already there".
- **Buttons:** Save; Accept as a new song; Already there; Set aside; Turn down (asks why); Open again; Previous and Next. Every edit waits for Save; moving on with unsaved changes asks first (`unsaved-changes.js`, `local-draft.js`). "Accept" with unsaved changes says "Save and accept" and does the two calls in turn.
- `same_title` shows the other song and asks "Is this a different hymn with the same title?"; yes resends with `confirmDifferent: true`. `number_taken` links to that song. `changed_elsewhere` offers "Load the newer version" and keeps the typed text in the device draft. After an answer, go to the next waiting song.
- No "accept all" button: a person accepts every song (D-034).

**Tests:** `tests/php/test-import-read-db.php` (list pages, counts, view, unedited draft uses the source's language, closed book sends no words); in `test-import-api.php`, the picture address: signed out, editor, missing file, path outside the folder, headers; `tests/test-book-review-state.js`, `tests/test-book-review-screen.js`. Guard: `$mayCall` gains `manage/import-file.php => ['importFileServeRow']`. `test-admin-signed-out-response.php` gains `manage/import-file.php`, with the reason that it answers a picture request.

## 7. Commit 5b: split, join, corrections

**Actions:** POST `admin_import_item_split` `{itemId, version, section, line}`; `admin_import_item_join` `{itemId, version, otherId, otherVersion}`; `admin_import_item_correct` `{itemId, version, songId}`. Under the second permission: GET `admin_lyrics_queue`; GET `admin_lyrics_queue_entry` (`id`); POST `admin_lyrics_queue_decide` `{queueId, decision, note, proposalSha, confirmDrop}`. All call existing functions.

**On the review screen**

- "A new song starts at this line" on each line; "Join with the one before / after". Both need the item saved first. Joining says "The second title will be kept as left out" (D-195).
- "Send as a correction": the person pairs each section with a section of the existing song, or "new section". Pairs are suggested by type and number; the script writes the section `id` into the draft and saves before sending. `unknown_section` and `repeated_section` point at the row; `no_change` offers "Already there"; `not_migrated` shows its sentence.

**Page "Proposed corrections"** (`manage/lyrics-review.php`, `js/modules/lyrics-review.js`, `lyrics-review-state.js`; menu row `['lyrics-review', '/manage/lyrics-review', 'bi-chat-square-text', 'Proposed corrections', 'review_lyrics_queue', 'Songs']`):

- The list: song, who sent it, when, and whether **you** may approve it. If not, why, and who else can (D-185; the answer already carries `mayApprove`, `reason`, `otherApprovers`).
- One entry (`?entry=ID`): current and proposed words side by side, changed lines marked with a word as well as a colour.
- Approve, Turn down (note), Needs changes (note), Leave for later.
- Song confirmed public domain: a warning before approving that it stays confirmed, with a link to check it (D-198).
- `would_drop_details`: list what would be lost with its counts, then ask; only a yes to **that** list sends `confirmDrop: true`. Never send it first (#2490).
- `newSectionsNotInRunningOrder`: say so after approving, with a link to the editor.
- `song_changed`, `changed_elsewhere`: load again.

**Tests:** extend `test-import-api.php` for both permissions; `tests/php/test-lyrics-review-page.php`; `tests/test-lyrics-review-state.js`, `tests/test-lyrics-review-screen.js`. Guard: `api.php => ['importApi', 'importQueueApi']`.

## 8. Commit 5c: remove a withdrawn book's words and pictures

`includes/import_inbox_remove.php`: `importSourceClearPreview($db, $sourceId)` gives counts of pictures and megabytes, pages of words, undecided songs, decided songs, corrections, and a `fingerprint` of them. `importSourceClear($db, $sourceId, $fingerprint, $userId)`.

- Only when the newest check is `withdrawn`: else 409 `still_checked`. A correction still waiting: 409 `answer_in_queue`. A reading under way: 409 `reading`. Counts changed since the preview: 409 `changed_elsewhere`.
- One transaction: delete page words, picture rows, and items with their events when undecided or replaced (clear `FromItemId` links first). Items that became or corrected a song keep their row, state, song and dates, with the machine text, machine JSON, draft and earlier drafts emptied. The proposed words of this book's corrections (`tblLyricsSourceDocuments`) are deleted; their review-list entries, answers and `tblLyrics` rows stay. Sources, checks, runs and pages stay. Picture files are removed after the commit; a failure is logged and the next clear removes it.
- Songs already accepted are **not** touched, and the screen says so.
- GET `admin_import_clear_preview` (`source`), POST `admin_import_clear` `{sourceId, fingerprint}`. A button in part 3 of the book page, with `confirmDialog` showing the counts. Logged as `import.source.clear` with counts only.
- The guard's `$notWords` gains it: it removes words, and must work after a check is withdrawn.
- `tests/php/test-import-clear-db.php`: each refusal, exactly what is left, and the accepted song unchanged.

## 9. Documents, each commit

`CHANGELOG.md` (Unreleased), `DEV_NOTES.md` (reading in stages, the sureness rule, picture addresses), `docs/HANDOFF.md`, `manage/help.php`, #1766. `WHATS-NEW.md`: admin-only, so left out; say so in the commit message. `SECURITY.md`: one line for `/manage/import-file`. After 5a, #1803: the owner's click-through on alpha.

Step 3's caution still applies: three site copies share one database, so do not switch an imported songbook on until this code is on all three.

## 10. Left out (tracker issues; file any that does not exist)

- Real test books as automatic tests (D-034). Step 3's rule is that test words are invented, so this needs its own small design.
- `iaFetchWordBoxes()` in "Compare a scan" still downloads in one go and can fail on a slow day. It could use `iaFetchPart`.
- Page pictures are on disk only and are not in the database backup. They can be fetched again.
- Existing: #2475, #2476, #2478, #2489, #2490 (its `confirmDrop` point is handled in 5b on screen, not in the function).

## 11. Questions for the owner

**None block the work.** Two choices were made from the recorded decisions and are easy to change:

1. The words beside the tick (section 5, part 3). D-186 fixes that there is a tick and what it must warn about, not the exact words.
2. Renaming "Scan Import" to "Compare a scan", so two menu entries do not both sound like importing.
