# Book import safety: page pictures and the three-site check (#2457, #2459)

> **Status, 2 January 2027:** part 1 and part 2a are built (f4a351c4, 76f1a191). Part 2b is designed but **waits for the upload feature (D-267, which replaces D-265)**.

**Date:** 2 January 2027. Expands item 9 of `docs/plans/queue-2027-01.md` and changes it where the code says otherwise.
**Builder:** Sonnet, medium effort. **Review:** Opus, then Codex.
**Status:** not built. None of `includes/site_ready.php`, a pictures copy or a three-site check exists yet.

## What the code does today

- **Every stored page picture comes from the Internet Archive.** `importFileStore()` has one caller,
  `importPagePicture`'s Archive code in `includes/import_inbox_archive.php`. No page or API action lets a person upload a
  page picture, PDF or sheet music. So there is nothing yet that only we hold. (The owner still wants copies now: D-265, part 2b.)
- **A missing Archive picture mends itself.** The same code fetches it again when somebody opens that page, if the file is gone,
  the book is still checked and the Archive still offers it openly. The words, edits and decisions are in the database, so they
  are in its backup.
- **The rule "an unfinished imported book cannot be switched on"** is `importInboxBookMayOpen()`, called by
  `songbookSetDisabled()` in `includes/songbook_visibility.php`. It works only on a site that has this code.
- **No site has it.** `origin/alpha`, `origin/beta` and `origin/main` hold no import inbox files. Alpha's own code
  switches a book on with a plain `UPDATE`. All three share one database.
- Backup encryption (#2521) is built on this branch (`.sql/lib/backup-crypto.php`), so the queue's "if it is in the code by
  then" is settled: use it.

## Part 1. Three-site check (#2459): build now

**Rule:** no reading of a book may start until each of the three sites has recorded that it has the switch-on rule.

### New file `includes/site_ready.php`

| Function | Does |
|---|---|
| `siteReadyDeployed(?string $webRoot = null): bool` | True when this copy was put on a server by the deploy: `.env-channel` is in the web folder (the deploy always writes it; it is never in the repo), or `ihymns_environment()` is `alpha` or `beta` |
| `siteReadyStamp(\mysqli $db, string $what, ?string $webRoot = null, ?string $channel = null): void` | On a deployed copy, writes `site_ready_<what>_<channel>` with the UTC time, only if it is not there. Never throws: log and carry on |
| `siteReadyMissing(\mysqli $db, string $what, ?string $webRoot = null): array` | The sites not recorded, in the order alpha, beta, production. Empty when this copy is not deployed **and** no stamp for `$what` exists (a developer's or test copy) |

- `$what` comes from one constant list (`['import_guard']`), so a mistyped name throws in tests instead of never matching.
- Read with `getAppSettingStrict()`, write with `setAppSetting()` (it needs `secret_crypto.php` loaded first).
  A failed read **throws**; the caller refuses. Never treat "could not read" as "all ready".

### Where it is called

1. **Stamp:** one call in `manage/includes/admin-nav.php`, inside a `try`, for a signed-in person. Not in `auth.php` as the
   queue says: `api.php` and background requests use that too, and the promise is "open any admin page".
2. **Refuse:** in `importRunStart()`, after the details are checked and before the transaction. 409, reason
   `sites_not_ready`, `sites: ["beta", ...]`. Message, for one site: "The beta site does not have this yet. Update it, then
   open any admin page there once." For more: "The alpha and beta sites do not have this yet. Update them, then open any admin
   page on each once." Call production "main". A failed read is 500 `check_failed`, and nothing is started.
3. **Tell people first:** `manage/book-import.php` shows the same sentence as a warning above "4. Read the book". The Read button
   stays; the server is what decides. If the check fails, show "We could not check the other sites."
   `message()` in `book-import-state.js` already shows the server's sentence for an unknown reason, so no script change.

Finding, adding, checking and linking a book still work. No words are stored by them.

### Limits to write in the file's notes

- A stamp means the code **was** there. Putting older code back on a site does not remove it. Do not do that while an
  imported book is hidden.
- Restoring an older backup can remove the stamps. Reading then stops until an admin page is opened on each site again. That
  is the safe way round.
- Book import cannot be tried on the alpha site until beta and main are updated too. Use a test copy for trials.

### Steps, failing tests first

1. `tests/php/test-site-ready-db.php` (uses `fixtures/import_db.php`; run on MySQL and MariaDB). Show it failing, then build:
   - not deployed, no stamps: nothing missing, and stamping writes nothing;
   - a temporary web folder with `.env-channel`: all three missing; stamp each in turn; the list shrinks to none;
   - a second stamp leaves the first time unchanged;
   - not deployed but one stamp exists: the other two are missing;
   - an unknown `$what` throws; a failed read throws; a failed stamp does not.
2. In `test-import-store-db.php`: with only the alpha stamp, `importRunStart()` gives 409 `sites_not_ready`, names beta and
   production, and adds no row; with all three it starts. Existing tests must pass **unchanged**.
3. New `tests/php/test-site-ready-guard.php`, comments stripped, file lists read from the tree:
   - `importRunStart()` calls the check and uses the answer before its `INSERT`;
   - it is the only code that inserts into `tblImportRuns`;
   - `admin-nav.php` has the stamp call;
   - `songbookSetDisabled()` calls `importInboxBookMayOpen()`, and no other web code sets `IsDisabled` to 0. Otherwise the stamp
     would promise a rule the site does not have. Reuse `test-import-book-open-db.php`'s or
     `test-import-inbox-guard.php`'s check if one already covers this; do not write it twice.
   - Break each one, see it fail, put it back.
4. Build the file, the three calls and the page warning.
5. `api-docs.yaml`: the 409 on `admin_import_read_start`. `manage/help.php`, "Import a book": one sentence on updating all
   three sites first. CHANGELOG. No What's New entry: administrators only, and not usable yet.

**Close #2459** only when the code is on all three sites and all three stamps are seen. Until then it stays open with the commit named.

## Part 2. Page pictures (#2457)

### 2a. Build now (small)

1. **Failing test first,** in `test-import-inbox-guard.php`: `importFileStore()` is called only from
   `import_inbox_archive.php`, and nothing else inserts into `tblImportFiles`. The failure message says: "A new way to store
   page files needs the copy in docs/plans/book-import-safety-2457-2459.md part 2b first." This is what stops uploads being
   added without a copy. Prove it by adding a call elsewhere.
2. **Failing test first,** in `test-import-archive-db.php`, unless it is there already: store a picture, delete the file, ask for
   the page again; it is fetched again and the same row is used.
3. One sentence in `manage/help.php`, both under "Import a book" and beside the backup card on `/manage/setup-database`:
   "Pictures of book pages are not in the database backup. They are fetched again from the Internet Archive when needed."

### 2b. Download and put back page pictures: build now (D-265)

**What it holds.** The pictures this site has for a book, from the Archive or (later) uploaded. The site fetches an Archive
picture only when somebody opens that page, so the card says "We hold pictures of 212 of 480 pages." It does not fetch the rest.

**What it cannot do.** The Archive rule (D-166) stays. If the Archive later locks or removes a book, its pictures are not
shown, downloaded or put back here, even from a copy made earlier. Say so on the card.

#### New files

- `includes/import_inbox_copies.php`: everything below except the page. This name puts it under the inbox guard.
- `manage/import-pictures.php`: POST only, two actions, `download` and `put_back`. Same checks as other admin pages, then
  `validateCsrfRequest()`. Close the PHP session before the long work, so other tabs are not held up.
- `js/modules/book-pictures.js`: sends the chosen files one at a time and shows a line for each.
- A card, "5. Copies of the page pictures", on one book's page in `manage/book-import.php`.

**Who:** `import_scanned_books` and `run_db_backup` to download; `import_scanned_books` and `run_db_restore` to put back. The
card shows only what the person may do. Map both actions in `test-manage-action-api-coverage.php` as `web_only`, with the
database backup's reason. Both are written to the activity log: book, part, counts, never file contents.

#### May this book be copied? One function, `importCopiesRefusal()`

Asked at the start of every download and every put-back, never remembered from drawing the page:
1. For an Archive book, `iaMayShowSaved($db, $key, 0)` must be null. That asks the Archive **now**. Borrow-only, locked, removed
   and "could not be asked" all refuse, with its sentence (409 `source_closed`). Ask before opening a transaction.
2. `importSourceIsOpen()` inside a transaction. A book whose check was taken back refuses (409 `not_checked`).

#### Download, in parts

- **The list:** `tblImportFiles` rows for the book, kind `page_picture`, ordered by lowest page number then Id. Rows are the only
  source; never list the folder. So `reading/` and left-over files cannot get in.
- **Part size:** 40 MB, or 80% of `phpUploadLimitBytes()` if that is smaller, so a part can be sent back to the same
  server. This also keeps each request short and under the 100 MB limit of common web proxies. Add up `SizeBytes`; a picture
  bigger than a part goes alone.
- **Nothing shifts between clicks:** the card carries a fingerprint of the whole list and the part size. If either has changed:
  409 `changed_elsewhere`, "This book has changed since you looked. Reload the page."
- **Making a part:** refuse with 507 unless the temporary folder has three times the part's size free. Build the zip without
  compression (`ZipArchive::CM_STORE`; pictures are already compressed) in a new private temporary folder (0700), from paths
  checked with `realpath()` as `importFileServeRow()` does. Check each file's fingerprint; a missing or damaged one is left
  out and listed.
- **`list.json` in each part:** format 1, source kind, key and part label, part number of how many, and for each file its path,
  size, fingerprint and page numbers, plus the files left out and why. No names of people.
- **Encryption follows the backup switch:** `ihymnsBackupEncryptionNow()` then `ihymnsBackupEncryptFile()`. If it is on but cannot
  be done, send nothing. If it is off, the card says "These files are not encrypted."
- **Name:** `ihymns-page-pictures-<source id>-<date>-part-01-of-08.zip`, plus `.enc`. It must fail `ihymnsBackupNameValid()`, so it
  can never be offered as a database to restore.
- Send with `Content-Length`, `no-store` and `nosniff`. Remove the temporary folder in `finally` **and** in a shutdown function,
  because a closed browser ends the script early.

The card lists one button a part. No "download all": browsers block many downloads at once, and one long request is what
shared hosting stops.

#### Put back

1. Say "too large" plainly when PHP threw the upload away (`phpDiscardedOversizedPost()`). Accept one file a request.
2. Turn the upload into a plain zip in a private temporary folder through `ihymnsDumpChunks()` with `IhymnsBackupKeys`. It
   proves the whole encrypted file. Stop if the unpacked size passes the upload limit plus 5%. An optional "recovery key for this
   file" box is used once, never stored or logged; it is needed if the server and its key were lost.
3. Read `list.json` (at most 2 MB). Another book's kind, key or part label: 422 `wrong_book`, nothing written.
4. Match zip entries to **rows**, not to names. For each row of this book with no good file on disk, look up the entry with exactly
   its `StoragePath`. Skip it unless the entry's declared size equals the row's `SizeBytes`; read at most that many bytes; the
   fingerprint must equal the row's `Sha256`. Never unpack the zip to a folder.
5. For each file, one transaction: `importSourceIsOpen()` again, read the row again, then `_importWriteFile()`. This holds the
   same lock as "Remove its words and pictures", so the two cannot cross.
6. Never replace a good file. A file on disk whose contents do **not** match its row may be replaced: it is damaged.
7. Answer with counts: put back, already here, not in this site's list, damaged in the copy. Sending the same part twice is safe.
   Stop after 20 seconds of writing with `more: true`; the script sends the same file again and it carries on.

**Removed pictures stay removed:** removing deletes the row, and without a row nothing is written. If the **database** is restored
to a day before the removal, the rows come back too. Then the removal must be done again; say this in the help.

If the database backup is older than the picture copy, some pictures have no row. They are counted as "not in this site's list",
and the site fetches Archive ones again.

#### Steps, failing tests first (Sonnet, three commits)

1. **The core.** `tests/php/test-import-copies-db.php`, on MySQL and MariaDB, with a small part size passed as an option:
   - parts cover every row once, in page order; an oversized picture goes alone; a changed list is refused;
   - round trip, plain and encrypted: delete the files, put back, contents identical; a second run changes nothing;
   - Archive answers of borrow-only, locked, missing and unreachable each refuse **both** ways and write nothing, including when an
     allowed answer from a minute ago is saved;
   - a book whose check was taken back refuses both ways;
   - after "Remove its words and pictures", put-back writes nothing. When another book holds the same picture, that book's file stays;
   - a `../` name, an unknown name, a wrong size, one changed byte, a very large declared size, another book's part, a zip with no
     list, a cut-short encrypted file and a wrong key: nothing wrong is written;
   - a good file is not touched; a damaged one is mended;
   - encryption on with no key: no file is made; temporary folders are gone after success and after failure.
2. **The page and card.** Tests: each permission refused alone; GET and a missing token refused; names fail
   `ihymnsBackupNameValid()`; `importCopiesRefusal()` is called, and its answer used, in both actions. Add the new files to
   `test-import-inbox-guard.php`'s lists, and the coverage map. A JavaScript test of `book-pictures.js`: one file at a time,
   `more` repeats, a refusal stops with the server's sentence, and an attempt limit.
3. **Words.** Replace the 2a help sentence with: "Pictures of book pages are not in the database backup. Download them from the
   book's own page." Add put-back steps (database first, then pictures) and the two limits above to the help and the backup
   card. CHANGELOG. No What's New entry: administrators only.

Break each guard once, see it fail, put it back. Do not start until the builder of parts 1 and 2a has committed: both change
`manage/book-import.php`, `manage/help.php` and the guard test.

**NOT RUN until release:** the live server's real upload limit, time limit and free temporary space. Try one part of a real book there.

**#2457** closes when 2b is released and one part has been downloaded and put back on a test copy.

## Files

Parts 1 and 2a: `includes/site_ready.php` (new), `includes/import_inbox_store.php`, `manage/includes/admin-nav.php`,
`manage/book-import.php`, `manage/setup-database.php` (one sentence), `manage/help.php`, `api-docs.yaml`, CHANGELOG, their tests.
Part 2b: the three new files above, the same page, help and setup files, and its tests.

Commits: part 1, part 2a, then 2b's three. Run the import, songbook, backup and guard tests before each, then the full PHP and
JavaScript runs. Opus then Codex review 2b: it takes files from outside.

## Owner's answer, and one correction

D-265: build the download now, Archive pictures included. The question put to the owner said this "protects against the Archive
withdrawing a book". **That was wrong:** for a withdrawn book the site refuses to show or put back its pictures (D-166). For
Archive books the copy saves fetching them again, and covers the Archive changing its scans. Its full value comes with uploads.
