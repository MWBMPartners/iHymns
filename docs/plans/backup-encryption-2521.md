# Encrypted database backups (#2521, decision D-214)

**Goal.** A copied backup file cannot be read without the key. Backups and restores stay as safe as they are now. The privacy
page claims it only once it is true.

Builds on `docs/plans/backup-restore-2375.md` and its streaming reader and writer (`.sql/lib/db-dump.php`).

## Design

**File.** Compress, then encrypt in 64 KB pieces with sodium's "secretstream" (PHP's built-in encryption library, made for
long files). Name: `ihymns-backup-<date>-<time>.sql.gz.enc`. A short header holds a marker, the format number and the key's id
(not the key) and is itself protected against change. The last piece is marked, so a cut-short file is noticed.
- Encrypted files are recognised by their contents, not their name.
- Memory stays small and constant; size grows by well under 1%. A backup and a restore each read the file twice, so they take
  a little longer.
- No sodium on a server: encryption cannot be switched on there. No home-made replacement.

**Key.** Worked out from the existing master key file, `.auth/secrets_master_key.php`, which lives beside the web folder and
cannot be fetched by a browser. No new file to hand round. Each key id in that file gives its own backup key, so replacing the
master key does not lock old backups as long as the old id stays in the file.
- A global administrator can show the **recovery key**: it opens backups but does not reveal the master key. Shown on request
  after re-entering a password, never logged, never emailed.
- The reader for the key file goes in `.sql/lib`, because restore scripts load nothing from the web folder. A test holds it to the
  same rules as `includes/secret_crypto.php`.

**Switch.** Off until a global administrator turns it on. The "on" mark is a small file in the shared backup folder, not a
database setting, because a restore would bring back an old setting. Turning it on needs all of: sodium present; a valid master key; a test
backup encrypted and read back; the typed end of the recovery key, to show it was saved.

**One reader.** Checking, restoring, the pre-restore snapshot and putting it back all go through the same function, which opens
plain, compressed or encrypted files. The key is read once at the start, so a restore cannot fail half-way for want of it.

**Files made elsewhere.** The restore screen (POST only, so after #2260) has a "recovery key for this file" box, used for that
one restore and never stored or logged. On the command line: `--key-file=PATH`, never the key itself as an argument.

**Upload and download.** Download gives the encrypted file. Upload accepts both kinds, within the same 256 MB limit and the
server's own limits; larger files go by SFTP. A plain upload is encrypted on arrival when the switch is on; the plain copy goes
only after the encrypted one has been read back and compared.

**Emergency.** `.sql/decrypt-backup.php FILE --key-file=PATH` turns a file back into plain SQL without the site or database.
It replaces the `gunzip` route in the #2375 plan for encrypted files.

**Not covered,** and the privacy page must not suggest otherwise: the hosting company's own database copies, files already
downloaded, and other files in the shared folder.

## Every state

| State | What happens |
|---|---|
| Switch off | Plain backups as today; the screen says "Not encrypted" |
| Switch on, key good | Encrypted backups and snapshots |
| Switch on, key missing or damaged | Backup refuses with a clear message, never a plain file. Updates and restores that need a backup first also stop, with nothing changed |
| Wrong key, damaged or cut-short file | Found by the full check **before** anything is changed |
| Older plain file | Restores exactly as today, for ever |
| File from another site using a different key | Needs that site's recovery key |
| Master key replaced | New backups use the new key; old ones open while the old id is in the file |
| Server lost, recovery key saved | Any downloaded backup opens. Saved service passwords still need the master key or re-entering |
| Server key **and** recovery key lost | Those backups can never be opened. Say this plainly on the card |
| Another site on old code | It writes plain files and does not list encrypted ones. So switch on only after all three have the code |
| Restore of an older backup | The switch is unaffected |
| Not enough disk space or time | As in #2375: the unfinished `.part` file is never used or listed |

## Steps

Start after #2260 (the restore form as a checked POST).

1. **Sonnet.** `.sql/lib/backup-crypto.php`: key reading, key from id, encrypt and decrypt streams, header, recovery key.
2. **Sonnet.** Reader and writer in `db-dump.php`; tidy-up and naming in `backup.php`; key held through `restore.php`; every
   file-name rule in `setup-database.php` (list, delete, download, upload, refresh) replaced by one shared function.
3. **Sonnet.** The card: state, switch, recovery key, warnings; the one-restore key box; `web_only` guard entries.
4. **Sonnet.** `decrypt-backup.php`, and handling of existing plain files as the owner answers.
5. **Haiku.** Set-up guide, recovery steps, the #2375 plan's emergency section, SECURITY.md, CHANGELOG.
6. **Opus** security review, then the second tool (Codex). Up to three rounds.
7. Release to all three sites; confirm each has the same working key; save the recovery key; make and test-restore an encrypted
   backup **on a spare database**; switch on.
8. **Sonnet.** Put the privacy wording back only when the switch is on for all three and no plain backup remains, and tie it to
   the real state in `test-privacy-page-promises`.

## Tests (each shown to fail first; real MySQL and MariaDB)

- Full round trip, encrypted, plain and compressed; the restored data is identical.
- Change one byte in each part, remove the end, swap pieces, add bytes after the end, wrong key: refused with no change made.
- Failure during a load puts back an encrypted snapshot.
- Memory stays flat with a file of 300 MB or more.
- Key missing with the switch on: no plain file is written anywhere, including `.part`.
- No key in logs, addresses, command history, error text or page source (search for a marker value).
- Tidy-up counts both kinds and never removes the file being restored.
- Tree-wide check: no other code matches backup file names or writes a backup.
- Extend `test-backup-restore-roundtrip-db`, `test-db-dump-reader`, `test-backup-streaming`, `test-backup-keeps-restore-source`,
  `test-setup-first-install`.

## Settled from the owner's principles

A backup stops rather than quietly being plain; off until the recovery key is saved; old plain files stay restorable; no second
key file.

**Where this stands (2026-12-31).** Steps 1 to 5 are built and tested against MariaDB (commits `da3fe136`, `1815e7d2`,
`77085b97` and the documents commit). Added while building, beyond the design above: turning encryption off asks for the
password again; if the master key is replaced, the card asks for the new recovery key to be saved and confirmed. Step 6's
reviews: see #2521. Steps 7 and 8 are not done. **NOT RUN:** MySQL; anything on the live server (sodium, whether a master key
exists, whether the three sites really share one `.auth` and one backup folder). Step 7 depends on all three.
