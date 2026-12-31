# Usage records outlive a deleted song (#2523, decision D-216)

**Goal.** When a song is deleted for good, alone or with its whole songbook, its licence-usage records stay and past
CCLI reports still count them, with the song's title and CCLI number.

**Today.** `tblSongUsageEvents.SongId` is required and its link to `tblSongs` deletes the records with the song. Three places
delete songs for good: `songPurge()` (`includes/song_soft_delete.php`), `delete_cascade` in `manage/songbooks.php`, and
`admin_songbook_delete_cascade` in `api.php`. Merging already moves the records first (#2520).

## Design

**Database (one new card, one batch).**
- `SongId` may be empty. `fk_Usage_Song` keeps its name and ON UPDATE CASCADE (renaming a song depends on it) and becomes
  ON DELETE SET NULL.
- New columns, all optional: `KeptSongId` VARCHAR(20), `KeptTitle` VARCHAR(500), `KeptCcli` VARCHAR(50),
  `KeptSongbookAbbr` VARCHAR(10), `KeptNumber` INT UNSIGNED, `KeptCopyright` VARCHAR(500). Sizes match `tblSongs`.
- `KeptSongId` is a plain copy, never a link: a deleted id can be given to a new song later, and the old records must not
  attach to it. No index is needed; reports already filter by date and church.
- The card fills the new columns for existing rows, in batches.

**Code.** One shared file, `includes/usage_records.php`:
- `usageRecordsShapeReady()`: the columns exist, `SongId` may be empty, and the link has the new delete rule.
- `usageRecordsKeepDetails($db, songIds)`: refreshes the kept details from the live song, inside the caller's transaction. All
  three delete places call it just before their DELETE. If it fails, nothing is deleted.
- `_usageEventInsert()` in `print_usage.php` also fills them when it writes a record, as a safety net. It stays the only writer.

**Reports** (`includes/ccli_report.php`; screens and CSV use the same functions).
- While the song exists, use the live song, as now. Once it is gone, use the kept details.
- Church report: the inner join becomes a left join. Group by the live id, or by `KeptSongId` when `SongId` is empty, and keep
  the two apart so a reused id never mixes. The church filter still refuses an empty list.
- Whole-system report: add deleted songs that have usage in the chosen period. Their "views" show 0: views are not licence usage
  and still go with the song.
- "Only songs with a CCLI number" uses the kept number for deleted songs. Screens add the words "Song deleted". CSV columns and
  their order do not change.

**Copyright holders and royalty ids: nothing needed.** No report reads `tblSongCopyrightHolders` or `tblSongRoyaltyIds`. The
copyright line is kept because the CCLI report prints it.

**Personal data.** Export finds the new columns by itself (none matches its secret-column rules). Erasing an account still
only empties the person on the record. The new columns hold nothing about a person.

## Every state

| State | What happens |
|---|---|
| New code, card run | Records kept, reports complete |
| New code, card not run | Reports work as today. Deleting a song or book that **has** usage records is refused (409): "Run the usage-records update on Set-up first." Others delete as today |
| Old code, card not run | As today: records go with the song |
| Old code on another site, card run | Records are kept, but that site's reports leave out deleted songs. A record both written **and** deleted by old code has no title; show "Title not recorded" with its count, never drop it |
| Card stops half-way | The probe still says "to do"; running it again finishes it. While the link is missing, `usageRecordsShapeReady()` is false, so deletes of songs with records are refused |
| Song edited after use, then deleted | The details at deletion are kept |
| Deleted id given to a new song | Two separate rows in reports |
| Older backup restored | The old table shape returns, the card shows as "to do", and deletes are refused until it is run |
| Records already lost | Come back only from a backup |

**Order on the sites:** the three sites share one database, so release the code to all three first, then run the card once.

## Steps

1. **Sonnet.** `migrate-usage-events-keep.php`, the `schema.sql` mirror (identical text, and correct the comment that describes
   the old delete rule) and one registry entry. The probe checks columns, empty-allowed, delete rule and a missing link. Drop the
   link and change the column first, add the new link after; every part skips itself when done. Backtick every name. Shared
   includes through `IHYMNS_INCLUDES_DIR`. (Changed after review: the columns are added and
   filled BEFORE the link is changed, and the card is `manual`, so "Apply all pending" leaves it alone.) `migrate-usage-events.php` must create the old shape without undoing the new one.
2. **Sonnet.** `includes/usage_records.php`, the writer, and the three delete places, including the 409.
3. **Sonnet.** The two report functions, the results partial, and CSV.
4. **Haiku.** Delete-screen wording ("Usage records are kept"), `songPurge()` notes, `api-docs.yaml` (409), help, CHANGELOG, What's
   New if the wording is visible to users.
5. **Opus** review, then the second tool (Codex). Up to three rounds.
6. After release to all three sites, a person runs the card and checks one report before and after.

## Tests (each shown to fail first; real MySQL and MariaDB)

- Delete one song, and a whole book by both routes: record count and report totals are the same before and after.
- Failure while keeping details rolls the delete back.
- Reused id; edited title; blank details; empty church list; another church's records never shown.
- Card: fresh, second run, stopped after each part; a fresh install equals an updated one.
- Card not run: 409 with records, normal delete without.
- Tree-wide check: every `DELETE FROM tblSongs` outside the merge calls `usageRecordsKeepDetails()`.
- Extend `test-ccli-report-org-scope`, `test-print-usage-ccli-gate`, `test-duplicate-merge-song-keys` (list `KeptSongId` as a
  copy, not a link), `test-song-relocate-cascade-verdict`, `test-account-export-coverage`, `test-account-lifecycle`.

## Settled from the owner's principles

Refusing a delete before the card is run (never lose the only copy); keeping songbook, number and copyright line too, because
the report prints them; not keeping views.

**NOT RUN:** nothing here has been built or tested.
