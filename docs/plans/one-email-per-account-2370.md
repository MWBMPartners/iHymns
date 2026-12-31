# Plan: one email address per account, enforced by the database (#2370)

Written 2026-12-27 by an Opus planning agent from the real code. Status: **design, not built.** Decision: D-067. Related: D-066 and D-068 (`docs/plans/email-or-username-sign-in-2367.md`), D-035.
Tiers: Sonnet, medium effort, builds code. Haiku, medium effort, does documents. Opus, high effort, reviews; Codex gives the second-tool review.

**Words used.** *Rule*: the database's refusal of a second account with the same address. *Generated column*: a column the database fills in by itself from another column. *Card*: one entry on `/manage/setup-database` that runs a database change. *Report only*: a run that changes nothing. *Confirmed*: `EmailVerified = 1`. *Taken*: another account already has the address. *Reason word*: a fixed word in an answer that apps read instead of the sentence.
## 1. What is true today
- `tblUsers.Email` is `NOT NULL DEFAULT ''` with an ordinary index. A plain UNIQUE index would treat every account without an email as a duplicate.
- Sign-up and email change already refuse a taken address. Three routes do not: **admin create through the API**, **Sign in with Apple** and **emailed-code sign-in** (section 4). They can add new shared addresses today.
- Erasing an account sets the address to `''`, so it frees the address. A switched-off account, or one waiting for deletion, keeps its address.
- **Backups would break.** `appWeb/.sql/backup.php` writes every column, including generated ones, and all five servers tried in section 2 refuse a supplied value for such a column, so a restore would stop there. `tblLiveFollowJoinCodes.ActiveCode` already has this fault. It must be fixed before `tblUsers` gets a generated column.
## 2. The database change (final, in one step)
One statement on `tblUsers`, mirrored exactly in `schema.sql`, adds column `EmailKey`, `VARCHAR(255) GENERATED ALWAYS AS (NULLIF(LOWER(TRIM(Email)), '')) STORED` with a comment, and `UNIQUE KEY uq_EmailKey (EmailKey)`. `Email` and `idx_Email` stay as they are. Backtick the names in the migration.

An empty address gives NULL, and a unique index allows any number of NULLs. Capitals and surrounding spaces are removed before comparing. The column uses the table's own comparison rules, the same ones sign-in uses, so the rule and the lookups agree.

| Choice | Verdict |
|---|---|
| **Generated column, STORED** | **Chosen.** Nobody writes to it, so older code on the other two sites sharing this database keeps working. Same pattern as `ActiveCode` (#1621) |
| Make `Email` NULL when there is none | Rejected. Older code still writes `''`, so the second account without an email would be refused |
| Ordinary column filled in by our code; unique index on an expression | Rejected. Older code would not fill the first; MariaDB does not have the second |

**Tried on 2026-12-27** in throwaway databases (MariaDB 10.6, 11.4, 12.3; MySQL 8.0, 8.4), on a small table with a child table linked to it. On all five: many empty addresses were accepted; capital and space variants were refused with error 1062; changing only the capitals of one's own address was accepted; and with a duplicate present the change failed and left the table untouched.
**Trap found:** on MariaDB that failure is reported as error **1834**, "Cannot delete rows from table which is parent in a foreign key constraint", not as a duplicate. The migration must handle both numbers.
## 3. The migration and the report
New `appWeb/.sql/migrate-unique-account-email.php`, plus one registry entry, `unique-account-email`.

- The entry is `manual` and `dryRunnable`: left out of "Apply all", **report only** unless confirmed. The report is the card's normal output, so no new page is needed.
- **Probe** (is it still to do?): true while the column **or** the index is missing.
- Pure database change, no shared include, so rule #41 does not arise. Add `@migration-adds tblUsers.EmailKey`.

Steps, in order:
1. Table missing, or both parts already present: say so and stop.
2. Find shared addresses using the **same expression** as the column. Count switched-off accounts too.
3. **Any found: list them and refuse, even when confirmed.** Nothing is changed. The card then shows as not done.
4. None found: report only says "No shared addresses. Ready to apply." Confirmed runs the one statement, or adds just the index if only the column exists.
5. On error 1062 or 1834, run step 2 again. If a new pair appeared, list it. Otherwise show the real error.

**The list:** grouped by address; for each account its number, username, role, confirmed or not, active or switched off, created, last sign-in, and whether it has a password or a linked Apple ID. Escape every value on the web. Only a global admin can open the page, and they already see addresses on `/manage/users`. Never copy the list into the activity log, an issue or a commit.

**How the owner settles each one:** on `/manage/users`, change or clear the address on the account that should not have it, then run the report again. An account with no password and no Apple ID cannot have its address cleared (existing safety rule); give it a different address. Nothing is merged or edited by the migration.
## 4. Code paths
New `includes/account_email.php`, the only place these two questions are answered:
- `accountEmailInUse(\mysqli $db, string $email, int $exceptId = 0): bool`. Trimmed, capitals ignored, `''` is never in use, switched-off accounts count. It reads `Email`, not `EmailKey`, so it works before the migration.
- `accountEmailIsDuplicateError(\Throwable $e): bool`. True for error 1062 naming `uq_EmailKey`. This catches two requests at the same moment.

Every row answers **409** with `reason: "email_in_use"` (the word already used by email change), and never says whose account it is.

| Place | Today | Change |
|---|---|---|
| `api.php` `auth_register` | Refuses, no reason word; a race gives 500 | Use the helper; add the reason; turn the race into the same 409. Add `username_in_use` to the username 409 so the two can be told apart |
| `accountProfileApply()`, `accountProfileRestoreEmail()` in `includes/account_profile.php` | Refuse under a lock | Use the helper; catch the database refusal. Keep the lock. Covers account settings, `/manage/users` edit, `admin_user_update` and the "This wasn't me" link |
| `createUser()` in `manage/includes/auth.php` | **No check** | Check and catch; throw a refusal carrying the reason word |
| `api.php` `admin_user_create` | Chooses 409 by searching the sentence | Use the reason word. Refuse a badly formed address with 400 `invalid_email` |
| `_completeEmailLoginTxn()` in `manage/includes/auth.php` | **Creates a second account** if the address belongs to a switched-off account, or was taken after the code was sent | Refuse, create nothing. `auth_email_login_verify` answers the 409: "That email address already belongs to an account. Sign in with its username and password, use Forgot password, or ask an administrator." |
| `_authAppleCreateAndLink()` in `api.php` | **Creates a second account** when the address is taken but cannot be linked (not confirmed, shared, or already has another Apple ID) | Refuse, create nothing: "That email address already belongs to an account. Sign in to it, then link Apple in your settings. Forgotten the password? Use Forgot password." See the question in section 10. Return the reason through `_authAppleMapAccount()` |
| `.sql/migrate-users.php` (old SQLite import) | Inserts whatever it finds | Skip and report an account whose address is taken. The source file is untouched |
| `accountErase()`; `manage/users.php` create; `manage/setup.php` | Set `''`; collect no email | None. Erasing is tested |
| `.sql/backup.php` | Writes generated columns | Leave them out, finding them from the database, never from a typed list. Prove with a real restore |
| `accountExportAccountRow()` in `includes/account_export.php` | Exports every safe column | Leave `EmailKey` out: it only repeats the address |

**People's messages.** `email_in_use` on sign-up: "That email address is already used by another account. Sign in instead, or use another address." The website shows the server's sentence for sign-up, code and Apple sign-in, so `auth-window.js` and `apple-signin.js` need no new wording; check that the 409 is shown. The Apple app's sign-up already covers a 409 with "That username or email address is already in use...", and its account screen already knows `email_in_use`. The app has no Sign in with Apple screen yet. **One Swift change:** its emailed-code sign-in would show "Something went wrong (error 409)". Show the emailed-code sentence above for a 409 there, in the sign-in message that #2367 adds to `LoginView.swift`.

**Password reset (`generatePasswordResetToken()`).** It takes the first row matching a username *or* an address. Change it to: exact username first; otherwise the address, and if several active accounts match, send nothing and log `ambiguous`. The person still sees the same "if that account has an email" answer.
**An unconfirmed address stays allowed for a reset.** The link goes only to that mailbox, so only its owner can use it. Refusing would lock out anyone who forgot their password before confirming. It is also how the real owner gets back an address somebody else signed up with. This does not weaken D-066: a reset link proves the mailbox, a typed address does not.

**D-066 stays.** `resolveVerifiedAccountByEmail()` keeps refusing a shared address. It protects sites until the rule is applied, and after an old backup is restored.
Correct the comments that say the address is not unique: `schema.sql`, `api.php` (sign-up, Apple), `account_profile.php`, `auth.php`.
## 5. Tests
Each must be seen to fail with the change shown, then be put back. Database tests use `IHYMNS_TEST_DSN`, their own scratch database and a loud SKIP. Local server: the `ihymns-test-mariadb` container (11.4), which was stopped when this was written. Before review, also run the first two files on MariaDB 10.6 and 12.3 and MySQL 8.0 and 8.4.

| Test | Proves | One change that must turn it red |
|---|---|---|
| **New** `tests/php/test-unique-account-email-migration.php` | With duplicates, a confirmed run refuses, lists every account in each pair (including a switched-off one) and leaves rows and table identical | Skip the duplicate check |
| same | Report only changes nothing. Clean data, confirmed: applies; a second run says "already in place"; a column without its index is finished | Ignore the confirm flag; probe the column only |
| same | `Ann@x.org`, `ann@x.org` and ` ann@x.org ` are listed as one address; empty addresses never are | Group by plain `Email` with a binary comparison; drop the empty test |
| same | A failure reported as 1834 becomes the list, not the raw message (drive that branch directly) | Handle only 1062 |
| **New** `tests/php/test-unique-account-email.php` | On `schema.sql`: many accounts with no email; variants refused; own capitals can change; an erased account frees its address | Replace the expression with plain `Email` |
| same | Every writer in section 4 (emailed code and Apple included) answers `email_in_use` and adds no row, both by the check and by the database refusal | Remove the helper call; remove the catch |
| same | Reset: username first; shared address sends nothing; an unconfirmed address still works | Put `Username = ? OR Email = ?` back |
| **New** `tests/php/test-account-email-guard.php` (reads the tree) | Every `INSERT INTO tblUsers`, and every `UPDATE` that sets `Email` to a value, is in a function using the helper, or on a short list with a reason. Must find at least today's writers | Paste a bare insert into `api.php` |
| **New** `tests/php/test-backup-generated-columns.php` | Back up, restore, compare: `tblUsers` and `tblLiveFollowJoinCodes` rows match | Put the plain column list back |
| Existing, must stay green | `test-schema-coverage`, `test-schema-ddl-parity`, `test-schema-installs`, `test-migration-registry`, `test-setup-wizard`, `test-account-export-*`, `test-account-profile`, `test-auth-rate-limit`, `test-captcha-gate` | |

A test about shared addresses (including the one planned in #2367) builds its table from `schema.sql`, which now has the rule. It must drop `uq_EmailKey` in its own scratch database first.
## 6. Documents (Haiku)
- `api-docs.yaml`: the 409 and reason words on `auth_register`, `auth_email_login_verify`, `auth_apple` and `admin_user_create`.
- `includes/pages/help.php`, `help/troubleshooting.md`: one address, one account; what to do when told it is taken; family members can use an account without an email made by an administrator.
- `wiki/User-Accounts-&-Roles.md`, `wiki/Database-&-Migrations.md`; `SECURITY.md` if it describes shared addresses. Privacy page: no change, because nothing new is collected.
- `CHANGELOG.md`; `WHATS-NEW.md`: "**One email address, one account** — If an address is already in use, we now tell you, instead of making a second account."
- Issue #2370: record the commits; keep it open until the owner has applied the card.
## 7. Build order
| Step | Work | Tier |
|---|---|---|
| 1 | Backup fix and its restore test. Useful alone, so it goes first. **Done** in the #2375 work (b04bd0fd, f5b561c5) | Sonnet |
| 2 | `account_email.php`, all writers, password reset, guard | Sonnet |
| 3 | Migration, registry entry, `schema.sql`, both database tests | Sonnet |
| 4 | Documents | Haiku |
| 5 | Full PHP and Node runs, five-server run, Opus review, Codex review | Opus, Codex |

Write the failing test first. Commit and push after each step, marked "not yet reviewed" until step 5. **Retry limit:** two attempts at a failing step, then stop and report. Reviews: three rounds at most, serious faults only.
Steps 1 to 2 of #2367 edit the same functions. Do one plan's server steps completely before the other's; #2367 first is simplest. The one Swift change (with a test in `AccountFormsTests.swift`; red when the 409 case is removed) goes in step 2, after #2367 step 4 and only when nobody else has uncommitted work in `LoginView.swift`. Touch no other Apple file.
## 8. Going live (owner)
1. Put the code on all three sites. They share one database, so the rule reaches all of them at once.
2. Run the card as report only and settle any pairs, until it says "Ready to apply".
3. Take a **new** backup (the backup fix must be live), then run the card with confirm.

To undo: drop `uq_EmailKey`, then `EmailKey`. No account data is lost.
## 9. Risks
- **Applied before a site has the new code:** that site shows a general error instead of "taken". No bad data. Section 8 avoids it.
- **A backup taken before the fix, but after the card, would not restore.** Hence the order in sections 7 and 8.
- **Restoring an older backup removes the rule.** The card shows as not done again; D-066 still protects sign-in.
- **Someone signs up with another person's address.** It can no longer be worked around with a second account. Forgot password returns it to the mailbox owner; an administrator can also clear it.
- **The change copies the accounts table,** so account changes may wait briefly. Choose a quiet time.
- **Not measured:** how many shared addresses exist on the live database, and the change on the real `tblUsers` with all its links. Step 3's tests cover the second.
## 10. Question for the owner (does not block steps 1 to 4)
**Someone uses Sign in with Apple, and their address already belongs to an account that we cannot safely link (for example, its address was never confirmed). What should happen?** Today they silently get a second account with the same address, which D-067 forbids.

- **A. Refuse and explain (recommended, and what will be built unless you say otherwise).** They are told the address already has an account, and to sign in to it and then link Apple. Nobody ends up with two half-used accounts. It costs them one extra step.
- **B. Make a new account with no email address.** They get in at once, but their saved songs may be in the other account, and we cannot email them.
