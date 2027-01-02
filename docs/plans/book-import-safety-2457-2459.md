# Book import safety: page pictures and the three-site check (#2457, #2459)

**Date:** 2 January 2027. Expands item 9 of `docs/plans/queue-2027-01.md` and changes it where the code says otherwise.
**Builder:** Sonnet, medium effort. **Review:** Opus, then Codex.
**Status:** not built. None of `includes/site_ready.php`, a pictures copy or a three-site check exists yet.

## What the code does today

- **Every stored page picture comes from the Internet Archive.** `importFileStore()` has one caller,
  `importPagePicture`'s Archive code in `includes/import_inbox_archive.php`. No page or API action lets a person upload a
  page picture, PDF or sheet music. So there is nothing yet that only we hold.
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

### 2b. Build with the first upload route (PDF, photos or the helper), not before

Recommended; see the question below. The design, so it need not be worked out again:

- **New `includes/import_inbox_copies.php`** (that name puts it under the inbox guard; add it to the guard's lists) and a card on
  `manage/book-import.php`. Actions go through POST with `validateCsrfRequest()`. Map them in
  `test-manage-action-api-coverage.php` as `web_only`, with the same reason as the database backup.
- **Who:** `import_scanned_books` **and** `run_db_backup` to download; `import_scanned_books` **and** `run_db_restore` to put
  back. Both are written to the activity log.
- **Download, one book at a time,** in parts of at most 200 MB so a part fits the 256 MB upload limit. Each zip holds the files
  the database lists for that book which cannot be fetched again (source kind is not `ia`, or the page has no `RemoteRef`), plus
  `list.json`: path, size, fingerprint, page number, and the Archive pages left out. Never include `uploads/imports/reading/`.
  A listed file that is missing on disk is named on the page and in `list.json`; it is not skipped in silence.
- **Encryption follows the backup switch:** `ihymnsBackupEncryptionNow()`, then `ihymnsBackupEncryptFile()`. If it is on
  but cannot be done, make nothing. If it is off, the page says the zip is not encrypted. Name:
  `ihymns-page-pictures-<book>-<date>-part<N>.zip`, plus `.enc`. It must not match `ihymnsBackupNameValid()`, so a zip can
  never be offered as a database to restore. Build it in a private temporary file, and delete it in `finally`.
- **Put back:** prove an encrypted file in full first. For each entry, use it only when the database has a `tblImportFiles` row with
  exactly that `StoragePath`, the contents match that row's `Sha256` and size, and the file is missing. Write with
  `_importWriteFile()`. Never replace a file, never trust a path from the zip, and check sizes before unpacking. Because a row is
  required, pictures removed on purpose with "Remove its words and pictures" cannot come back.
- **Tests:** round trip, plain and encrypted; one changed byte, a `../` path, an unknown path, an oversized entry and a file that is
  already there are each refused or left alone; a removed book's files do not return; temporary files are gone after success
  and failure; each permission is refused when missing.

**#2457:** after 2a, record the finding on the issue and keep it open, tied to the first upload route.

## Files

`includes/site_ready.php` (new), `includes/import_inbox_store.php`, `manage/includes/admin-nav.php`, `manage/book-import.php`,
`manage/setup-database.php` (one sentence), `manage/help.php`, `api-docs.yaml`, CHANGELOG, the tests above.

Two commits: part 1, then part 2a. Run the import, songbook and guard tests before each, then the full PHP and JavaScript runs.

## Question for the owner (does not hold up parts 1 and 2a)

**Should the "download the page pictures" button be built now, or with the first upload feature?** Today the only page pictures on
the site are ones it fetched from the Internet Archive, and it fetches them again if they are lost. The database backup already
holds the words and everyone's decisions.

| Option | What it means |
|---|---|
| **A. With the first upload feature (recommended)** | Nothing to press now. A test stops uploads being added without it. If the Archive withdraws a book and our copy is also lost, its pictures are gone, but the words stay |
| B. Now, for uploaded pictures only | A button that has nothing to download until uploads exist |
| C. Now, including Archive pictures | Protects against the Archive withdrawing a book. The downloads are large, and somebody must remember to make them |

**Recommendation: A,** because there is nothing of ours to lose yet. Until you answer, A is followed.
