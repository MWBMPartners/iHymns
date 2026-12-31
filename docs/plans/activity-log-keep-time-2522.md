# How long the activity log is kept (#2522, decision D-215)

**Built (31 December 2026):** steps 1 to 5; not yet independently reviewed. Readings made while building: nothing at all is deleted
during the 24-hour wait; the stored setting also keeps the previous choice, for Undo; only a shorter period asks for confirmation;
kept only-copy lines also lose account numbers held inside their details; `cleanup.php` does not wait for the hourly turn and works
for up to a minute; a restore done by hand, outside `restore.php`, is not noticed; the privacy page gives the period in days.

**Goal.** A global administrator chooses how long activity-log lines are kept. Until someone chooses, nothing is deleted. After
that, the site removes older lines by itself, with no scheduled job on the server.

**Today.** `.sql/cleanup.php` already reads a setting, `activity_log_retention_days`, and deletes older lines in one large
statement. No screen sets it. The separate 90-day tool that blanks account details and shortens addresses
(`includes/activity_log_retention.php`, D-116 and D-117) is built but not switched on; **this plan does not change it.**

## Design

**The setting** (a card on `/manage/configuration`): keep for ever (default), 90 days, 6 months, 1 year, 2 years, 7 years, or
your own number of days (30 to 3650).
- Only a global administrator may see the control or save it. Check the role itself as well as `manage_configuration`, because
  that permission can be given to other roles.
- Before saving, the card shows how many lines would go and the oldest date kept, and asks for confirmation.
- A shorter period starts 24 hours after saving, so a mistake can be undone. A longer period, or "for ever", applies at once.
- Stored together in one row (`activity_log_keep`, JSON: days, who, when, start time). A leftover
  `activity_log_retention_days` value is **not** treated as a choice; the card shows it as a suggestion. `cleanup.php` moves to
  the new row, so there is one rule.
- Every change is logged. That line follows the same period.

**The clean-up** (`includes/activity_log_keep.php`).
- Runs after the page has been sent, from `_requestLogWrite()` (`includes/request_log_start.php`).
- One site at a time takes a turn by changing a settings row only if it still holds the old value (as
  `accountDeletionFallbackRun()` does), using the database's clock. Once an hour; every minute while a backlog remains.
- Deletes at most 1000 lines per statement, oldest first by `CreatedAt`, for at most 2 seconds. Where the server cannot send the
  page first, one batch of 200. Any error stops that turn and is written to the PHP error log; the page is never affected.
- Each turn that removed something adds a row to `tblActivityLogRetentionRuns` (new kind `keep_time_delete`; no schema change).
  The activity-log page shows the setting, the last clean-up and the number removed.
- A line is judged by `CreatedAt`. A merged line (`HitCount` above 1) is judged by `LastAt` where present, so a line still being
  counted is never removed.

**Never touched:** licence-usage records, sign-in and account tables, and the run history.

**Lines that hold information found nowhere else** (`lyrics.enrichment_orphaned`, `song.merge_not_kept`; added after the independent check, read from "never lose the only record": `import.language_unrecognised`, `migration.song_language_backfill`): owner question (answered for the first two by D-219).
Built as one short list in the code; recommended treatment is to keep them, with account, address, browser and request details
emptied at the chosen age.

**Privacy page.** `includes/pages/privacy.php` reads the live setting: "kept until we choose a period", or "removed after N
days". If the setting cannot be read it says the period could not be shown, never a guess. Replace "kept for accountability"
with wording that agrees. The page is shared-cached with an ETag made from its text, so a change appears at the next check; it
holds nothing personal, so it may stay cached. State the recovery-line exception if it is chosen. Say that backups hold older
lines until those backups are removed.

## Every state

| State | What happens |
|---|---|
| Never chosen, or "for ever" | Nothing deleted |
| Chosen, inside the 24 hours | Nothing deleted yet; the card says when it starts and offers "Undo" |
| Running with a backlog | Small batches; the card shows how many remain |
| Setting unreadable or damaged | Nothing deleted; the card says so |
| Restore running or site paused | Nothing deleted (`cleanup.php` deletes nothing at all, also while any site is in maintenance) |
| Older backup restored | Old lines and the old setting return. If a period is set, clean-up waits 24 hours after the restore; no change or Undo starts it sooner. If the wait cannot be set, the restore note stays and nothing is removed |
| Another site on old code | It deletes nothing itself, but its privacy page is out of date. So release to all three sites before choosing |
| Very quiet site | Clean-up runs at the next visit; the privacy page says "soon after", not "exactly" |
| Pending lines written late | They keep their original time and go at the next turn if too old |
| Run-history table missing | Nothing deleted until its card is run |

## Steps

1. **Sonnet.** `includes/activity_log_keep.php`: read and check the setting, count, take a turn, delete in batches, record.
2. **Sonnet.** Hook after the response; move `cleanup.php` to the same functions.
3. **Sonnet.** The card, with its role check, count, confirmation and undo; the status on the activity-log page; the
   `web_only` entry in the manage-action guard.
4. **Sonnet.** Privacy page and its guard.
5. **Haiku.** Help, CHANGELOG, wiki note.
6. **Opus** review, then the second tool (Codex). Up to three rounds.
7. After release to all three sites, a global administrator chooses the period.

## Tests (each shown to fail first; real MySQL and MariaDB)

- No choice, "for ever", a damaged value and a leftover old value: nothing is deleted.
- 24-hour wait; undo; longer period at once; exact edge of the period; server and database clocks that differ.
- Two sites at the same moment: one turn only. Batch and time limits respected with 100,000 lines.
- A signed-in person who has `manage_configuration` but is not a global administrator is refused (403).
- Usage records and run history unchanged; recovery lines follow the owner's answer.
- Paused site, missing table, failed delete: the page still answers normally.
- Privacy wording for each state, in `test-privacy-page-promises`.
- Tree-wide check: nothing else deletes from `tblActivityLog`.

## Settled from the owner's principles

The 24-hour wait and the confirmation (never lose the only copy); the 30-day minimum (the log is needed to look into problems);
ignoring a leftover value (nothing is deleted until chosen).

**NOT RUN:** (written before the build.) Whether the live server already runs `cleanup.php` on a schedule, or already
holds a leftover value, has not been checked; check both before release.
