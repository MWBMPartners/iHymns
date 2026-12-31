# Plan: backups that really restore (#2375)

Written 2026-12-30 by an Opus planning agent, from the code and from tests on throwaway databases. Status: **steps 1 to 6 built on `chore/llm-rules-v3.8.0` (steps 1 and 2: b04bd0fd, 607a8dd3, a42d35a8, live on the three sites; 3: f5b561c5; 4: bdbf9667; 5: afbec9c8; section 10: 77f28ef0), 3 onwards not released; step 7 (reviews) and the wiki Database page not done.** Approved to be actioned: D-167. Related: #2370 (its step 1 is this plan), #2260.
Tiers: Sonnet, medium effort, builds. Haiku does documents. Opus, high effort, reviews; Codex gives the second-tool review.

**Words used.** *Old file*: a backup made by today's `backup.php` or earlier. *Database-filled column*: a column the database works out itself (today only `tblLiveFollowJoinCodes.ActiveCode`). *Link*: a rule that a row must point at a row that exists in another table. *Snapshot*: the backup that a restore takes first.

## 1. The short answer
- **Correction, 2026-12-30: on main, alpha and beta, Restore does not empty the database by default.** It stops with "Cannot redeclare function output()" while taking the snapshot, before it changes anything. **It does lose data if `&skip_snapshot=1` is added to the address:** the load then fails and leaves the tables empty. Both were reproduced with main's `restore.php` and `backup.php` through a web request on a small throwaway database.
- The restore itself (the part after the snapshot) also fails and leaves every table empty. The database-filled column is only the third fault it would meet. The first two stop it earlier.
- **The old files are good.** The faults that stop a restore are in `restore.php`. A trial version of the new restore put two old-format files back with every row identical, on MariaDB 11.4 and MySQL 8.4.
- **Until the repair is on a site: do not press Restore there.** Keep taking and downloading backups. Section 7 has the emergency route.

## 2. What was tested
`schema.sql` was loaded (191 tables, 8 views, 321 links), three made-up rows were put in each table with every link valid, and the real `backup.php` and `restore.php` were run. All results below were the same on MariaDB 11.4 and MySQL 8.4 unless noted.

The results below are for the loading step, reached by skipping the snapshot (see the correction in section 1).

| # | Fault | Result |
|---|---|---|
| F1 | The file's last line switches link checking back on. `restore.php` runs every non-`INSERT` line first, so checking is on **before** any row goes in | **Restore fails** at the first linked table. 595 rows before, **0 after** |
| F2 | The code that cuts the file into statements mishandles a value ending in a backslash | **Restore fails part way**, and the cuts after it are wrong. Serious: fix in the first step |
| F3 | A value is supplied for the database-filled column (this issue) | With F1 worked around, **restore fails**, 0 rows after |
| F4 | A failed restore says "restore the snapshot", which fails the same way. The page still shows a green "Complete" and the activity log says success | No way back from the page |
| F5 | If the snapshot fails, the restore carries on | From the code |
| F6 | Tables made after the backup stay, with their rows. The restored tables hand out the same id numbers again, so **a left-over row can later belong to a different person** | Left-over row confirmed |
| F7 | A name that was a table then and is a view now, or the reverse | Fails: "already exists" |
| F8 | A plain `.sql` file cut short is accepted | Fails part way, tables emptied. A cut `.gz` is refused today, but **PHP's streaming reader accepts it silently**, so the new reader needs its own check |
| F9 | Views name the database account that made them | Another account cannot restore them |
| F10 | Dates are saved in server local time | In the autumn clock-change hour, a time came back **one hour early** |
| F11 | A row numbered 0 | Came back with a new number |
| F12 | Song-count triggers are not in the backup and vanish with their table; their card still shows as done | Lost. The web code still recounts, so counts are mostly right |
| F13 | Columns marked hidden are left out | Value lost. None exist today |
| F14 | `FLOAT` columns are rounded to about 6 digits | Seen. Only two theme columns use it |
| F15 | Results of writing the file are not checked, so a full disk can leave a short file reported as good | From the code |
| F16 | Tables are read one after another while the site is in use, so they may not agree with each other | From the code |
| F17 | "Keep the last 7" counts every snapshot. Retrying a failed restore takes copies of an **empty** database, which push out the good ones | From the code |
| F18 | The summary counts one row per statement, never shows the backup's date, and the whole file is held in memory (103 MB for a 43 MB file) | Measured |

Not a fault: the backup covers the database only. Large song files kept on disk are outside it; the page should say so.
**NOT RUN:** a copy of the live database, MariaDB 10.6 and 12.3, MySQL 8.0, a genuinely full disk, and the real page in a browser.

## 3. Design
One new file, `appWeb/.sql/lib/db-dump.php`, holds plain functions. `backup.php` and `restore.php` become thin callers and keep their names, addresses, permissions and options. It loads nothing from `public_html` (rule #41). Backtick every name in SQL.

### The backup file (still ordinary SQL)
- **Columns:** name every column from `INFORMATION_SCHEMA.COLUMNS`, hidden ones included, leaving out those where `GENERATION_EXPRESSION` is not empty (NULL and `''` both mean ordinary). **Do not test the `Extra` text for "GENERATED":** MySQL 8 writes `DEFAULT_GENERATED` there for every ordinary `CreatedAt`.
- **Values:** `BINARY`, `VARBINARY` and `BLOB` types as `_binary'…'` (300 of 300 random values came back exact, 3% larger; hex would double them and could pass the size limit). `FLOAT` as `` `col` + 0E0 ``. Others as today.
- **Session:** `sql_mode='NO_AUTO_VALUE_ON_ZERO'` and `time_zone='+00:00'` while reading, and the same two `SET` lines in the file header. Read everything inside `START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY`.
- **Views:** remove the `DEFINER=…` part, keep `SQL SECURITY`.
- **Header and footer:** a `-- Format: 2` line; at the end one `-- Rows: <table> <count>` line per table, then `-- End of backup`.
- **Writing:** check every write and the close. Write to `<name>.part`, read it back to the end marker, then rename. Never overwrite an existing file.
- **Failure:** throw, so the page shows an error; on the command line exit with 1.

### Reading a file
- A streaming reader that gives back one statement at a time. Inside `'` or `"`, a backslash always takes the next character with it. Test it with every possible 1 MB chunk edge by letting the chunk size be a parameter.
- **Accept only the shapes our own backups write:** `SET NAMES`, `SET FOREIGN_KEY_CHECKS`, `SET time_zone`, `SET sql_mode`, `DROP TABLE/VIEW IF EXISTS`, `CREATE TABLE`, `CREATE … VIEW`, `INSERT INTO … VALUES`. Anything else: refuse the whole file.
- **Complete file:** format 2 must end with `-- End of backup`; an old file must end with `SET FOREIGN_KEY_CHECKS = 1;`.

### The restore, in order
1. **Check the whole file first, changing nothing:** complete, all shapes known, each `INSERT` names a table the file creates, value counts match column counts, and the longest statement fits `max_allowed_packet`. Show real row counts, the backup's date, and which current tables are newer than the backup. Preview and Pre-flight stop here.
2. **Take a snapshot and check it** the same way. If either fails, **stop; nothing has been changed.** Skipping it stays possible on the command line only. A snapshot never removes older backups.
3. **Pause the three sites** with a small file in `data_share/`, not a setting (the settings table is about to be replaced). `includes/maintenance.php` reads it and shows the normal maintenance page. It is ignored after two hours, so a crash cannot close the sites for good.
4. **Clear, then load.** Link checking off, `sql_mode` as above. Drop all views, then all tables, found from the live database (this settles F6 and F7), then run the file in its own order. Skip the file's own "checking on" line. Remove `DEFINER`. Leave database-filled columns out of each `INSERT`.
5. **Check the result:** row count per table against the file, and no link pointing at a missing row (report broken links; do not fail for them, since an old file read from a busy site may hold a few).
6. **If anything failed in 4 or 5's counts: put the snapshot back by the same code**, and say so. If that fails too, keep the sites paused and name the snapshot file.
7. **Afterwards:** move waiting account deletions back 30 days (as today), reinstall the song-count triggers through `lib/songcount-triggers.php` (a host that refuses them is a note), recount, list pending database cards, remove the pause file.

A failed restore throws, even when the snapshot went back, so the page shows an error and the activity log says so.

### Keeping backups
Keep the 7 newest **and** the newest one from each of the last 7 days that have one. Pruning runs only after a successful manual or pre-update backup, never during a restore. `$_keepBackup` stays.

## 4. Backups already taken
Do not convert or delete them. The new restore reads three kinds:

| File | Handling |
|---|---|
| Format 2 | As written |
| Since 11 August 2026 (views written as views) | Values for database-filled columns are removed while reading. Proved: every row identical |
| Before that (views written as if they were tables, one row per `INSERT`) | Same, and rows aimed at a name the file never creates **and** has an empty `CREATE` for are skipped and listed, because a view holds no data. The pending database cards rebuild the views. **NOT RUN:** build a sample from the code before `4acac767` |

What an old file cannot give back: the right time inside one autumn hour, triggers (reinstalled instead), and the last digits of the two `FLOAT` columns. The page says so for an old file.

## 5. Build steps
Commit and push after each, marked "not yet reviewed". Write the failing test first. Two attempts at a failing step, then stop and report.

| Step | Work | Tier |
|---|---|---|
| 1 | Reader, shape list, completeness check, column remover (all in `lib/db-dump.php`) with `test-db-dump-reader.php`, no database needed | Sonnet |
| 2 | `restore.php` on the new reader: restore steps 1, 2, 4, 5, 6. `test-backup-restore-roundtrip-db.php` with an old-format file goes green | Sonnet |
| 3 | `backup.php`: format 2, checked writing, retention. Round trip with the new format | Sonnet |
| 4 | Pause file, step 7 of the restore, true success or failure on `/manage/setup-database` | Sonnet |
| 5 | Old single-row format, failure tests, MySQL 8.4 run | Sonnet |
| 6 | Page text ("Keeps the last 7…", what is not included), wiki Database page, `api-docs.yaml` if touched, changelog, #2370 plan step 1 marked done | Haiku |
| 7 | Opus review, Codex review (three rounds at most, serious faults only) | Opus, Codex |

Steps 1 and 2 make a restore work again and can ship alone. #2260 (typed file name checked by the server, sent as a POST) edits the same form: do it straight after step 4. **Built:** restore is a posted form; the server checks the typed word (`RESTORE`, or `DELETE` for a delete), not the file name.

## 6. Tests
**`tests/php/test-backup-restore-roundtrip-db.php`** (real database through `IHYMNS_TEST_DSN`; prints NOT RUN without one, and must run in the CI job that has MariaDB). It runs the **real** scripts from a temporary folder shaped like the site, with its own credentials file and database, and removes both afterwards.

1. Load `schema.sql`. Read tables, columns and links from the database, never from a typed list.
2. Put at least 3 rows in **every** table. A linked column takes the value its parent row has. Text holds quotes, `;`, `--`, `/*`, a new line, an emoji and **a final backslash**; binary holds every byte and ends in a backslash. Add a row numbered 0, NULLs, a time in the autumn hour with the server on London time, and one join code with status `current`. Fail if any table could not be filled.
3. Fingerprint every table and view (rows in UTC), back up, damage the database (delete rows, add a newer linked table, swap a view for a table), restore, fingerprint again. All must match, and the newer table must be gone. Only `tblUsers.DeletionDueAt` and `DeletionReminderSentAt` may differ.
4. Repeat with an **old-format file**. Keep a small copy of the old writer inside the test for this; do not store a database dump in the repository.
5. Table definitions before and after must match, ignoring `AUTO_INCREMENT`.

**Failure cases:** a file cut short (`.sql` and `.gz`), an unknown statement, a wrong value count, a statement over the size limit, a failed snapshot: each must leave every fingerprint **unchanged**. A failure half way through loading must put the snapshot back. An ordinary database account must be able to restore views made by another.
**`tests/php/test-db-dump-reader.php`:** splitting at every chunk size from 1 byte up over awkward text; removing first, middle and last columns.
**Existing guards** `test-backup-streaming.php` and `test-backup-keeps-restore-source.php` read the source text: point them at the new file, do not weaken them.
**Prove each test can fail:** put back F1, F2, F3, the MySQL `Extra` mistake, and the missing end check, one at a time.

## 7. If a restore is needed before this is built
Someone with server access loads the file with the database's own program, into an **empty** database: `gunzip -c FILE | mariadb --default-character-set=utf8mb4 --force DATABASE`. Tried on an old file: everything came back except the live-service join codes, which are short-lived. Read the errors it prints; any other table named there is a real problem. Then follow the deletion note in `docs/HANDOFF.md`.

**An encrypted file (`.sql.gz.enc`, #2521)** is turned back into plain SQL first, on any computer with PHP (with sodium and zlib) and this repository, using only the recovery key. Put the key in a text file, then:

`php appWeb/.sql/decrypt-backup.php FILE.sql.gz.enc --key-file=KEY.txt --out=FILE.sql`

Load `FILE.sql` as above (`mariadb … DATABASE < FILE.sql`), then delete `FILE.sql` and `KEY.txt`: the first is the whole database, unencrypted. A wrong key or a damaged file writes nothing.

## 8. Settled from the project's principles, not by the owner
- No snapshot, no restore.
- Tables newer than the backup are removed, not kept: kept rows could attach to the wrong person. Their rows are in the snapshot, and their database cards show as pending again.
- A failed restore puts the snapshot back by itself.
- Loading into a second set of tables and swapping was rejected: link names must be unique in a database and links follow a renamed table, so it is far more code to get wrong.

## 9. Questions for the owner (neither blocks steps 1 to 3)
**1. Should the repair go to the live, beta and alpha sites as its own small change, without waiting for the working branch?** Restore does not work on any site with today's code, and adding `&skip_snapshot=1` to the address empties the database, which they share.
- **A. Yes, once steps 1 and 2 are reviewed (recommended).** The same route as D-159 and D-161: one small pull request for each site. **Answered: yes (D-200).**
- **B. Wait for the normal promotion.** Less work, but Restore stays dangerous until then.

**2. After a restore, should everybody be signed out?** A restore brings back the passwords and sign-ins of that day, so a device somebody signed out since, perhaps a lost phone, would be signed in again.
- **A. Yes, everybody signs in again once (recommended; chosen, D-201).** A lost device stays out. Built as an extra part of restore step 7, through the one function that ends sign-ins.
- **B. No, only show a note.** Nobody is disturbed, but a signed-out device may work again. This is what is built until there is an answer.

## 10. Needs its own issue
**An account erased after the backup comes back with a restore.** Privacy law expects it to stay erased. Built (#2491, 77f28ef0): `data_share/erased-accounts.txt` holds each erased account's number and creation time, and a restore erases them again (`includes/account_erasure_record.php`). Until that is released, whoever restores must do it by hand.

## 11. Found by the independent check, 2026-12-31 (built)
- One restore at a time (a named lock in the database).
- After a load, the database is tried three times; if it stays unreachable the restore fails, says what was not done and keeps the sites paused.
- If waiting deletions cannot be moved back, the restore reports failure and leaves the `tblRestoreInProgress` note. The daily deletion run does nothing while the note is there; "Move all waiting deletions back by 30 days" or a later restore removes it. The note was chosen over a longer pause because the pause ends by itself after two hours (section 3).
- Putting the snapshot back also erases again the accounts erased since it. Unreadable lines in `erased-accounts.txt` are counted and reported.
- Which backups are kept is decided by the date in the file name, except that a file changed in the last 7 days is never removed (the re-check found that a just-uploaded old backup could be removed).
- The re-check also added: a database error while looking for the deletion columns is a failure; a note that cannot be removed is reported, and the Configuration card says when one is holding the daily run; the button says when the hold was not lifted; the lock is checked again just before loading.

