# One Work for one song's ISWC and CCLI number

**Goal.** Entering an ISWC and a CCLI number on a song gives **one Work with both numbers**, unless a Work already holds one of
them; then that Work is used and its missing number is filled in.

**Status (2 January 2027):** built on branch `chore/llm-rules-v3.8.0` (#2604: steps 1 to 6, and section 8). Not released.
Related: #1860 (Work identity), #1872 (the full backfill, not started). The two questions in section 7 were answered (D-258,
D-259).

**Words used.** A *Work* is the record that groups versions of one hymn. *ISWC* is the international code for a musical work.
A *CCLI number* is a song's number in CCLI's SongSelect catalogue. A *child* Work is one filed under another as a version of it.

## 1. Why two Works are made

It is deliberate code, not a slip. `workLinkPlan()` in `includes/work_admin.php` never lets one Work it makes hold both numbers:
the ISWC always goes on a parent and the CCLI number always on a child. Its reason was that the result should not depend on which
number was typed first.

**The reason does not hold up.**

- **It goes further than the written request.** #1860 says a *different* CCLI number under the same ISWC becomes a child. The
  design changed that to "always a child" (`.claude/ilyrics-internal-ids-work-model-plan.md` section 5, item 4). That item is a
  recommended default. Only items 1 to 3 there are marked as signed off by the owner.
- **Typing order is not a problem for one song.** Filling in the empty number gives the same single Work either way.
- **It assumes ISWC means "the composition" and CCLI means "an arrangement of it".** The ISWC agency says arrangements, adapted
  lyrics and translations "must receive their own unique ISWC numbers" (<https://iswc.org/fr/node/13>). So a song's ISWC and CCLI
  number normally describe the same version, not a parent and a child.
- The Works page already allows both numbers on one Work, and the code already accepts such a Work.

**Not verified:** CCLI's own rule for when a version gets a new number. Its help says similar versions and arrangements are
listed separately; no official definition was found.

## 2. What happens today (reproduced)

Run through the real editor requests on a throwaway MariaDB database with this branch's code.

| Case | Result today |
|---|---|
| New song, both numbers | Two Works. The parent (ISWC) has **no songs**; the child (CCLI) has the song |
| Existing song, both in one Save | The same pair |
| ISWC in one Save, CCLI in the next | The same pair; the song is moved off the first Work |
| A Work has only the ISWC | A child is made for the CCLI number |
| A Work has only the CCLI number | An empty parent is made above it for the ISWC |
| Each number is on a different Work | The CCLI Work is put under the ISWC Work |
| One Work has both | Correct: that Work is used |
| Same ISWC, another CCLI number | Child under the existing Work |
| Same CCLI number, but the Work has a **different** ISWC | **Fault:** that Work, with its own ISWC, is put under a new empty Work. No warning |
| CCLI number mistyped, then corrected | **Fault:** a second child is made and the song is in **both** |
| ISWC mistyped, then corrected | The wrong ISWC stays on the parent, with a warning |
| Song filed by hand in a Work with no numbers, then numbers added | **Fault:** a new pair is made and the song is in two Works |
| Translation with its own ISWC and CCLI number | Its own pair, not connected to the original |

**Where:** every route uses the same function: editor v2, the whole-song save, song imports, duplicating a song, restoring a
revision, copying linked details and merging duplicates. `lyrics_ingest.php` does not link Works.

**Which sites:** alpha, beta and release-candidate have identical decision code. **Main does not have it:** its save makes one
Work from the ISWC and ignores CCLI. All sites share one database, so pairs made elsewhere also show on main. Main finds a Work
by its ISWC, so the new single Works suit it without a change.

## 3. What should happen

**I** is the Work holding the song's ISWC. **C** is the Work holding its CCLI number. "Empty" means NULL or ''.

| # | Situation | Result |
|---|---|---|
| 1 | Neither exists | If the song's only Work has no numbers and no other songs, fill both there. Otherwise make **one** Work with both |
| 2 | Only I exists, its CCLI is empty | Put the CCLI number on I; link the song |
| 3 | Only I exists, its CCLI is empty, but a child of I has a CCLI number (an old pair) | Make another child, as today, until tidied |
| 4 | Only I exists, with a **different** CCLI number | Make a child for the new number; the song belongs to the child only |
| 5 | Only C exists, its ISWC is empty | Put the ISWC on C; link the song. If C's parent has a different ISWC, change nothing and warn |
| 6 | Only C exists, with a **different** ISWC | Change no Work and make none. Link the song to C and warn |
| 7 | I and C are the same Work | Link the song |
| 8 | I and C differ, and C is under I | Link to C, as today |
| 9 | I and C differ and are unrelated | Join nothing and change no parent. Keep the song where it is if it is in either; otherwise link to C. Warn |
| 10 | A number was corrected on the song (question 1), and the Work had the song's previous number | If this song put that number on the Work (section 8, D-263), the song is the Work's only song, the Work has no child or medley links and no other Work holds the new number, the Work's number follows |
| 10a | Any other case where the song's Work has a different number from the song (set by hand, shared, or the new number is on another Work) | Change nothing and warn, naming both Works |
| 10b | The song is already in a Work that has a number (or a number on it was changed), and rows 1 to 9 would file it in another | Change nothing and warn. This overrides rows 4, 8 and 9 |
| 11 | Only one number entered | As today. Use row 1's "only Work" rule and row 10 too |

Linking never deletes a Work and never takes a song out of a Work. Joining or moving is done by a person in Manage works.

- Row 4 keeps #1860's rule. It matters for hymns where one ISWC was copied to several arrangements. A curator can regroup them.
- A translation with its own ISWC gets its own single Work. Filing it under the original **does** make sense, but only a person
  can say so: nothing in the numbers shows it.
- Clearing a number still changes no Work and removes no link.
- Warnings are plain: "This CCLI number belongs to the work 'X', which has a different ISWC. Nothing was changed. Check it in
  Manage works." They never stop the song being saved.

## 4. Build steps (Sonnet, medium effort; review on Opus and by the other tool)

**Step 1. The decision function (`workLinkPlan()`).**
1. Write the failing tests first, in `tests/php/test-work-link-plan.php`: one per row above, replacing the expectations for the
   old rows 5, 8 and 9.
2. Keep it free of database calls. Add to its inputs: for each Work the song is in, its `Iswc`, `Ccli`, parent's `Iswc`, song
   count, and whether it has children or medley links; and for I, whether any child has a CCLI number.
3. New operations: `create_work` with both numbers, and `fill_work` (`workId`, `iswc` and/or `ccli`). `set_parent` is no longer
   planned automatically; remove it and its executor branch.
4. Check row 10 **before** rows 4 and 6. It applies only when the song is already in that Work, no other song is, it has no
   children or medley links, and no other Work holds the new number. **Wait for question 1** for this branch.
5. Replace the order test (T13): for one song, every order, in one or two Saves, ends with the same single Work.

**Step 2. The database part (`_workAdminReadPlanExecute()`, `_workAdminExecutePlan()`).**
1. Read the new facts with bound parameters and every identifier in backticks.
2. `fill_work` updates only while the column is still empty (`… AND (`Ccli` IS NULL OR `Ccli` = '')`) and checks that a row
   changed. Row 10's update requires the old value to be unchanged. If either misses, read and decide once more, using the
   existing one-time retry for duplicate-key clashes.
3. Record each fill or change with `logActivity()`: the Work, the song, old and new numbers.
4. Keep every existing response key (`createdParent` and `rehomed` are now always false) and add `filled`. Update `api-docs.yaml`.

**Step 3. New songs link on the server too.** `create_song_from_draft` makes no Work itself; it relies on a second request from
the browser. Call `ed2_songWorkAutolink()` after its commit. The browser's later request then changes nothing.

**Step 4. Real-database test.** New `tests/php/test-work-from-identifiers-db.php`, built on `tests/php/lib/live_http_harness.php`
(as in `test-title-case-write-paths-db.php`), covering every row of section 2 through the real requests, plus one import and one
linked-details copy. It says NOT RUN without a database. Break the fill and the row 9 rule to prove it can fail.

**Step 5. Tidying old pairs** (section 5; waits for question 2).

**Step 6. Documents.** The header of `work_admin.php`; section 3.3 and section 5 item 4 of the older design (point here); the
wiki's database page; `CHANGELOG.md`; `WHATS-NEW.md` ("Adding an ISWC and a CCLI number to a song now makes one work, not two").
Comment on #1860, and on #1872 that **the backfill must not run until step 2 is live**, or it would make pairs across the library.

Steps 1 to 4 need no database change and can go out on their own.

## 5. Existing data

The live database was not read, so the count is unknown. From the code, expect:

- **Exact pairs:** a parent with an ISWC, no CCLI number and no songs; one child with a CCLI number, no ISWC and the song. The
  same title, and addresses such as `hymn` and `hymn-2`.
- **One ISWC with several CCLI children:** some are real versions, some are left over from corrected typing.
- **Songs in two Works** after a corrected number.
- **Works with an ISWC pushed under an empty parent** (the silent fault in section 2).

**Count first, changing nothing.** This counts likely exact pairs:

```sql
SELECT COUNT(*) FROM `tblWorks` p
JOIN `tblWorks` c ON c.`ParentWorkId` = p.`Id`
WHERE p.`Iswc` IS NOT NULL AND p.`Ccli` IS NULL AND c.`Ccli` IS NOT NULL AND c.`Iswc` IS NULL AND c.`Title` = p.`Title`
  AND NOT EXISTS (SELECT 1 FROM `tblWorkSongs` s WHERE s.`WorkId` = p.`Id`)
  AND (SELECT COUNT(*) FROM `tblWorks` x WHERE x.`ParentWorkId` = p.`Id`) = 1;
```

**Tidy screen: "Works split in two", on Manage works.** Nothing is joined until someone presses a button.

- **Exact pairs** have a **Join** button and, if agreed, **Join all exact pairs**. To qualify, the parent must also have no
  parent, notes, web links, other identifiers, medley or section links, and no details the child lacks. Check again, with the
  rows locked, at the moment of joining.
- **Keep the child.** Songs, medleys and sections already point to it. In one transaction: save a full copy of the parent, take
  the ISWC off the parent, put it on the child, clear the child's parent, and retire the parent.
- **Keep old addresses working.** Works have no redirects today (#1346). Add `tblWorkRedirects` (old address, old permanent id,
  kept Work, full copy of the retired Work, who, when) with its migration, registry entry and `schema.sql` copy. The work page and
  API look there before saying "not found". The saved copy also powers **Undo**, offered while the kept Work is unchanged.
- **Everything else** is listed with a reason and a link to edit it. There is no join button for those.

## 6. Checks before release

- All rows of sections 2 and 3 pass on a real database; the full PHP and JavaScript suites pass.
- In a browser: a new song with both numbers shows one "Part of work" line, and `/iswc/…` and `/ccli/…` lead to the same Work.
- Two people saving the same new numbers at once still get one Work.
- Joining and undoing a pair restores every row; the old address still opens.

## 7. Questions for the owner

**Question 1. You mistype a CCLI number or ISWC, save, then correct it. What should happen to the Work?**
Today a wrong CCLI number leaves a stray Work behind, and a wrong ISWC stays on the Work.

- **A. The Work's number follows the correction, if this is the Work's only song (recommended).** One Work, right number. If other
  songs share it, it is left alone. The old number is kept in the activity log.
- **B. Never change a number already on a Work.** You get a warning and correct it in Manage works. Safer for numbers entered there
  by hand, but every typing mistake is corrected twice.

**Question 2. How should the pairs already made be tidied?**

- **A. A list with a Join button on each, plus "Join all exact pairs" (recommended).** Only pairs with an empty parent and nothing
  to lose can be joined. You see the list first, old links keep working, and it can be undone.
- **B. The list, one pair at a time.** The same safety, but slow if there are many.
- **C. Leave them.** No work, but songs keep showing an empty "parent work", and new songs using those ISWCs join the old pairs.

Neither question holds up the main fix.

**Status (2 January 2027):** built for #2604 on branch `chore/llm-rules-v3.8.0` (owner answers D-258 and D-259). Not released.
The database card "Work address redirects" must be run before pairs can be joined. The wiki database page is not yet updated.

## 8. Remember which numbers came from a song (D-263) — plan of 2 January 2027

**The fault.** Row 10 replaces a Work's number when it equals the song's previous number. A song mistyped onto a Work with a
hand-typed number passes that test, so correcting the song overwrites what the person typed, with no warning. The editor, the
whole-song save and a Work holding only a CCLI number all take the same path.

### The design

**Keep the record on the link between the Work and the song, not on the Work.** Two nullable columns on `tblWorkSongs`:

| Column | Holds |
|---|---|
| `IswcFromSong CHAR(15) NULL` | The ISWC that automatic linking put on this Work from this song |
| `CcliFromSong VARCHAR(50) NULL` | The same for the CCLI number |

**Extra condition for row 10:** every number being *replaced* must be recorded on this song's link, and the recorded value must
be exactly the Work's value now. All of row 10's other conditions stay. Otherwise nothing changes and today's "Nothing was
changed" warning is shown. If both numbers differ and only one came from the song, neither is changed.

**Who writes it**

- **Set** only by `_workAdminExecutePlan()`, when it puts a number on a Work (`create_work` or `fill_work`), and only for the
  numbers written. Linking to a Work that already has the number records nothing.
- **Cleared** whenever a Work is saved by a person, on Manage works or through `admin_work_update`, even if the number is
  unchanged: saving counts as confirming. One function does it: `workClearNumberSource()`, which both call before they
  update `tblWorks`. Everything takes the song links first and the Work second, so two saves cannot deadlock.

**Why on the link**

- Manage works deletes and re-adds a Work's links on every save. That wipes the record **even on sites still running older
  code**, main included. Columns on `tblWorks` would not be wiped.
- It belongs to one song. If that song leaves the Work, the record goes too, so another song's typo can never use it.
- Joining pairs compares and copies whole `tblWorks` rows; new columns there would block joins and undo. These do not.

### How each case is settled

| Case | Result |
|---|---|
| Works that exist now | Both columns empty = unknown = treated as a person's. No backfill and no guessing |
| Fresh install | Columns are in `schema.sql` |
| Card not run yet | Columns are read as empty: nothing is replaced, only warned about. Nothing throws. So **D-258's following starts only after the card is run**, for numbers linked after that |
| Older code making or filling a Work | Records nothing, so the number is treated as a person's |
| Older code changing a Work's number | The recorded value no longer matches, so it is ignored |
| Song ID changed (moved to another songbook) | The link row follows by its existing foreign key, record included |
| Song removed and linked again; link made by hand | New row, empty record |
| Restoring a song revision | Goes through the same linking and the same test |
| Merging duplicate songs | A moved link keeps its record. The kept song must still have had that number itself |
| Joining a pair, or undoing it | The ISWC moved by the person is not recorded, so it is theirs. The child's own CCLI record stays |
| Imports, drafts, duplicated songs, linked-details copies | Same linking code, so numbers they put on a Work are recorded |
| `backfill-works-from-iswc.php` | Records nothing; its numbers are never replaced automatically |

**One gap while older code is live:** through the older `admin_work_update` **API** only, a person re-entering the *same* number
leaves the record in place. A changed number is safe, and the Manage works page is safe. It closes as each site is updated.

### Build steps (Sonnet, medium effort; review on Opus and by the other tool)

1. **Failing tests first, decision** (`tests/php/test-work-link-plan.php`). Give the `m()` helper two optional last arguments,
   `iswcFromSong` and `ccliFromSong` (default null), and pass matching values in the existing row 10 "follows" cases. Add, each
   expecting nothing changed plus a warning: no record; a record of a different value; both numbers differ but one is recorded;
   keys missing altogether. Add: a hand-typed ISWC with a song-filled CCLI number still follows a CCLI correction.
2. **Failing tests first, database** (`tests/php/test-work-from-identifiers-db.php`). Each for one-field and whole-song saves:
   - Hand-made Work with both numbers and no songs; mistype the CCLI onto it; correct it: both numbers stay, warning shown.
   - The same for a Work with a CCLI number only, a Work with an ISWC only, and an ISWC slip.
   - Whole-song save that fills the Work's empty ISWC and has the CCLI slip; then corrected: the hand-typed CCLI stays.
   - A song makes the Work; a person saves it unchanged on Manage works (and, separately, by `admin_work_update`); the song's
     number is then corrected: nothing changes.
   - `admin_work_update` held open during the correction (`whileHolding()`): the person's number survives.
   - Both columns dropped, in a server process started afterwards: linking still works, a correction only warns, no error.
   - The existing "mistyped, then corrected" cases must still pass.
3. **Database card.** `appWeb/.sql/migrate-work-song-number-source.php`, modelled on `migrate-work-redirects.php`: one `ALTER`
   adding whichever of the two columns is missing, a `@migration-adds` line for each, and no change to any row. In the same
   commit: identical columns in `schema.sql` and one `migration-registry.php` entry, `work-song-number-source`, whose probe is
   "`tblWorkSongs` exists and either column is missing". No include from `/public_html/` (rule 41).
4. **Read.** In `_workAdminReadPlanExecute()`, add both columns to the membership query if `_workAdminTableColumnExists()` finds
   both, otherwise `NULL AS` each. Put that check in one helper, `workNumberSourceReady()`.
5. **Decide.** In `workLinkPlan()`, `$corrected` also requires, for each differing number, a non-empty record equal to the
   stored value (trimmed, otherwise exact). Nothing else in the function changes.
6. **Write.** In `_workAdminExecutePlan()`, collect the Work and the numbers written, then after the last op set only those
   columns on this song's link row. Skip if not ready.
7. **Close the race.** When `_workAdminFillWork()` replaces a non-empty number, add to its `WHERE`: `EXISTS (SELECT 1 FROM
   `tblWorkSongs` WHERE `WorkId` = ? AND `SongId` = ? AND `CcliFromSong` = ?)` (or `IswcFromSong`). A miss already means "read
   again with locks and decide once more". Refuse a replacement outright when not ready.
8. **Clear.** `workClearNumberSource()` sets both columns to NULL for that Work if ready. Both update actions call it inside
   their transaction, before the UPDATE of `tblWorks`; automatic linking locks its link row before that UPDATE too.
9. **Prove the tests can fail:** remove step 5's condition, step 7's `EXISTS` and step 8's clear, one at a time.
10. **Documents:** row 10 in section 3; the `work_admin.php` header; `CHANGELOG.md`; the wiki's database page; #2604 with the
    commit. `WHATS-NEW.md`: "Correcting a song's number never replaces a number someone entered on the work." Release note: run
    the card.

**Status (2 January 2027):** steps 1 to 10 built for #2604 on branch `chore/llm-rules-v3.8.0`. Not released. Run the database
card "Which work numbers came from a song" on each site; until then a correction only warns. The save message naming the
Work (below) is not built.

### Known case, not built: a mistyped first number files the song in someone else's Work

- **When typed:** link as now, since a real match looks the same; name the Work in the save message so a slip is noticed.
- **When corrected:** leave the song there, change neither Work, and warn with both names and a link to remove it (D-262: nothing
  moves by itself).
- **If the slip also filled that Work's empty number:** leave it and name it in the warning, so a person can clear it.
