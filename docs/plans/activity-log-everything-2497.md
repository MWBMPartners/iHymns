# Plan: record every action and API call in the activity log (#2497, D-203)

**Written:** 2026-12-30 (planning tier). **Status:** steps 1 to 3 and 5 to 8 built on the working branch (2026-12-31), not released. Step 9 (final check, then the second AI tool's review) is open. Question 1 is answered by D-204 and question 2 by D-205. Built differently from below: a failed repeat check is never counted, not even a 429 (D-204). **Building:** Sonnet, medium effort. **Checks:** Opus, high effort.
**Follows, does not reopen:** D-116, D-117, D-126 (how long log data is kept and how it is cleaned), D-114 (counting visitors), D-199 (order of work).

## 1. What exists today
`includes/activity_log.php` already writes one "request line" per page or API call when the request ends (`installRequestActivityLogger()`), marked `success` (2xx/3xx), `failure` (4xx) or `error` (5xx). Detailed lines written by the code itself (`song.edit`, `auth.login`) share the same `RequestId`. So most of D-203 is there. This plan closes the holes; it does not add a call to hundreds of places.

**How this was counted** (code at `788863b1`; nothing was run on a live site):

| Counted | Result | Method |
|---|---|---|
| PHP files a browser can reach that write no request line | 14 | Every `.php` under `public_html` outside `includes/` and `manage/includes/`, searched for the logger or for `manage/includes/auth.php` (which installs it) |
| API actions | 395 names in 373 handlers | `case` labels at the main switch's indent in `api.php` |
| ...with no detailed line of their own | 169 handlers, 182 names | No `logActivity` in the handler. All still get a request line. 59 look like writes; that is an upper limit, as some log inside a shared file |
| Files that call outside services | 11, of which 9 log nothing at all | Search for `curl_exec` / `stream_socket_client` in code lines, then for `logActivity` |

## 2. The gaps
1. **14 files leave no request line:** `avatar`, `org-logo`, `qr`, `robots.txt`, `service-worker.js`, `error`, `opcache-bust`, `webhook-drain`, `account-deletion-run`, `language-registry-refresh`, `.well-known/apple-app-site-association`, and the forwarding pages `manage/credit-people`, `manage/credit-people-bulk-promote`, `manage/song-link-suggestions`. (`opcache-bust` and `account-deletion-run` do write some detailed lines.)
2. **Some failures read as success.**
   - An unhandled error on an admin page, or in the song-file, audio, share-picture or sitemap files, is answered with status 200, so its request line says `success`. Confirmed with a small local test. (`api.php` and `index.php` set the status themselves and are right.)
   - A form that refuses to save usually shows its message on a normal 200 page. 26 admin pages use a top-level `$error`; others use `$err`, `$flashError`, `$saveError`, `$errorMessage` or `$flash`.
   - A few JSON answers say `ok: false` with status 200 (`api.php` has two; `manage/musicians.php` and `manage/activity-log.php` have several).
3. **The action is hard to see.** For the API it is buried in the stored address options. For admin pages it is in the form body and is not stored at all.
4. **Lines that can be lost:** when the database is down; when a request ends inside an unfinished database transaction (the line is undone with it); after 200 lines in one request (the request line itself is then dropped); and when the request dies before the logger is loaded (`api.php` loads it at about line 325).
5. **Calls we make to other services** (email, push, captcha, Apple, places, QR, Internet Archive, IntApps, webhooks, language lists) are mostly unrecorded.
6. **Command-line scripts** in `appWeb/.sql/` leave no line, apart from a few. Runs from the setup page are recorded.
7. **410 answers** made by the web server for the removed editor address never reach our code.

## 3. Design

### 3.1 One recorder, started first
New small file `includes/request_log_start.php`, the **first** `require` of every reachable file (`manage/includes/auth.php` also starts with it, which covers admin pages). It only notes the start time, a source label and a function to run at the end. It opens no database connection and cannot throw. A second call does nothing, so there is never more than one request line. `installRequestActivityLogger()` becomes a thin call to it. `installGlobalActivityLogHandlers()` stays for error details, except on `robots.txt`, `service-worker.js` and `error`, which get the request line only, so their "always answers" promises hold.

At the end of the request:
1. Note the time taken, then re-register itself so it runs **after** every other end-of-request function (tested: PHP allows this). The status is then final, including one set by a crash handler.
2. Where the server offers `fastcgi_finish_request()`, send the answer first, so nobody waits for the log. Where it does not, cost is the same as today. Save the session before this; `auth.php` has an end-of-request function that writes to it, which is why ours must run last.
3. If a transaction is still open, roll it back (the database would do that anyway), then write the line.
4. The request line is exempt from the 200-line limit.

Rejected: PHP's `auto_prepend_file` setting. It would cover new files by itself, but the web folder has a different name on each site, some hosts ignore the setting, and a wrong path would stop the whole site. A guard test (section 6) gives the same safety.

### 3.2 Success or failure
No new column: `Result` keeps its three values.

| `Result` | When |
|---|---|
| `success` | 2xx/3xx and nothing below applies |
| `failure` | 4xx: refused sign-in, not allowed, not found, too many requests (429). Also a refusal sent with status 200 |
| `error` | 5xx, an unhandled exception, a PHP crash, database down (503) |

- New `activityLogOutcome('failure'|'error', $reasonWord)` lets shared code report the outcome. The worst of the HTTP status and any reported outcome wins. `Details.outcome` holds a fixed reason word, never message text.
- Called in **shared places only**: `sendJson()` and the editor and admin JSON helpers (a top-level `ok` or `success` of `false`), the unhandled-exception handler, and the CSRF and permission refusal helpers.
- For admin pages the recorder checks whether one of the known page-error variables is non-empty, using one constant list of names. It stores `page_error`, never the text. The guard derives the names from the tree.
- The `ok: false` answers written with a bare `echo json_encode` move to the shared JSON helper.
- If a detailed line in the request was a failure but the request itself worked, `Details.inner` says so and `Result` stays `success`. A side step failing is not the request failing.
- **Fix with it:** the exception handler sets status 500 (if nothing has been sent) and shows the normal error page or JSON, instead of a blank 200.

### 3.3 What is stored
- `EntityType` stays the source (`api`, `manage`, ...). `EntityId`, empty today and already indexed, holds the action: `song_detail`, `page:home`, `songbooks:create`. It comes from `action` or `page` in the address, or `action` in the form. It is kept only if it matches `^[a-z][a-z0-9_-]{0,40}$`; otherwise `other`.
- **Never stored:** form or JSON bodies, passwords, codes, tokens, cookies, `Authorization`, typed words. `activityLogScrubQuery()` (#1492, #2401) stays the only way address options reach the log. QR text and picture ids are already replaced by it.
- **No double counting:** the request line is the count of calls; detailed lines explain it. The activity log page gets a "Calls / Details / Both" choice (default Both), and a caller count uses `request.*` lines only.

### 3.4 Automatic repeat calls: counted lines (depends on question 1)
Phones following a service ask for news every 2.5 seconds, a projector every second. **Each of these is already a full line today.**

| 200 phones, one hour | Lines | Space |
|---|---|---|
| Today | about 288,000 | about 256 MB |
| One counted line per phone per 10 minutes | about 1,200 | about 1 MB |

Space is from 41,000 realistic rows on a local MariaDB 11.4 test database: about 890 bytes a line with indexes. A write took 24 to 31 ms there. That is a slow-disk container and **not** a guide to the live host; live row counts and timings are NOT RUN.

- **Migration `migrate-activity-log-counted-lines.php`:** adds `HitCount INT UNSIGNED NOT NULL DEFAULT 1`, `LastAt TIMESTAMP(6) NULL` and `RollupKey CHAR(32) NULL` with a unique index. Existing and ordinary lines keep `RollupKey` empty. `schema.sql` matches exactly; one `migration-registry.php` entry with a several-object probe; one `@migration-adds` tag per column; no includes from the web folder (rules 19, 20, 41). Until it has run, the code writes one line per call, as now. The card warns that it may take a while on a large table.
- **Key:** a one-way hash of site, action, source, result, account, address, browser and the 10-minute slot, plus (for checks) the status and the values that tell one phone or session from another (`presenceToken`, `token`, `code`, `sessionId`, `job_id`). A repeat adds one to `HitCount` and sets `LastAt` in one statement. The clean-up job also empties `RollupKey` on lines it shortens or blanks.
- **What is counted (D-204):** only **successful** repeat checks, from one constant list: `service_poll`, `live_follow_poll`, `live_follow_heartbeat`, the notification check, the import progress check and the projection page's code calls. **Every failed check has its own line**, including one refused for asking too often (429).
- **Also counted, outside D-204's checks:** other calls refused with 429, so a flood of them cannot fill the table. Their key leaves out the five caller-sent values above, so changing a token or code does not make new lines. Every other call is one line.
- The log page and CSV show the count. Totals use `SUM(HitCount)`.

### 3.5 Database down
If the write fails because the database cannot be reached, the already cleaned line goes to a small private file outside the web folder (planned: `appWeb/data_share/activity_log/`, already kept out of git; the builder confirms first that a deploy does not delete it). Limit 5 MB, then a count of lost lines only. The next successful request that finds the file moves up to 200 lines into the table with their original times. If the file cannot be written, the PHP error log is used, as now.

### 3.6 Calls we make, and command-line runs
- `activityLogOutbound($service, $result, $httpStatus, $ms)` is called once at each of the 11 files' network functions: action `outbound.email`, `outbound.push` and so on. It stores the service name, status and time taken; **never** the address called, the recipient, the content or a key. Repeated push sends use counted lines.
- Each script in `appWeb/.sql/` writes one `cli.run` line (script name, result, time), finding the shared code the way `activity-log-retention.php` does. If the table does not exist yet (first install), it skips quietly.

### 3.7 Web server answers
Add `ErrorDocument 410 /error.php`. `error.php` writes its line after the page is drawn, inside a catch-all, with source `web_server`.

## 4. What can never be logged here
- Anything that does not reach the server: songs opened offline, pages the installed web app serves from its own store, Apple and Android use without a connection, and nearby-device remote control. The later sync **is** logged.
- Pictures, scripts, stylesheets and fonts: the web server sends these without running our code (question 2).
- Requests the web server or the host rejects before PHP starts. These are only in the host's own log.

## 5. Privacy and how long lines are kept
- D-116 and D-117 apply unchanged to the new lines; the clean-up job (#2401) covers them once the owner approves a real run. That run has never been made, so everything is still kept. More lines make it more pressing.
- Privacy page 2.3, in the same commit as the code: pictures, QR codes and calls to outside services are now in the log (service name only); repeat checks are kept as a count. `test-privacy-page-promises.php` gains matching checks.
- Also update: `api-docs.yaml` (log fields, `activity_log` answer), admin help, `DEV_NOTES.md`, `CHANGELOG.md`, the wiki. What's New: nothing a visitor notices.

## 6. Tests
- **Guard `tests/php/test-request-log-coverage.php`** (list from the tree): every PHP file a browser can reach starts with `request_log_start.php`, or `auth.php` for admin pages, before any output, `exit` or other `require`; every file with a network call uses `activityLogOutbound()`; every top-level error variable on an admin page is in the constant list; every `.sql` script has the `cli.run` call; no 2xx answer with `ok: false` bypasses the shared helper. Prove each check can fail by breaking it.
- **Functional, on a throwaway database:** one line per request; 200, 302, 401, 403, 404, 429, 500 and 503; unhandled exception on an admin page gives 500 and `error`; memory crash; exit inside a transaction; over 200 lines; database down, then recovery with original times; counted lines, with failures separate; before and after the migration.
- **Secrets:** send a marker value in every sensitive place (address, form, JSON, cookie, header) and check that no column contains it. Extend `test-activity-log-scrub.php`.
- **Unchanged and passing:** `test-activity-log-outside-transaction.php`, the retention tests, `robots.txt` never 5xx, service worker valid when the database is down.
- **Cost:** `tools/live-poll-cost-check.php` before and after, also counting activity-log rows.

## 7. Steps, in order

| # | Step | Tier |
|---|---|---|
| 1 | `request_log_start.php`, final status, transaction, line-limit fix, 500 on unhandled errors; tests | Sonnet |
| 2 | Add it to the 14 files, `api.php`, `index.php`, the media files and `auth.php`; 410 page; coverage guard | Sonnet |
| 3 | Outcome reporting in shared helpers; page-error list; action name in `EntityId`; secrets test | Sonnet |
| 4 | **Check of steps 1 to 3** (sign-in, sessions and every page are touched) | Opus |
| 5 | Migration and counted lines (after question 1); log page, CSV and API show counts and the Calls/Details choice | Sonnet |
| 6 | Database-down file and recovery | Sonnet |
| 7 | Outbound calls; command-line runs | Sonnet |
| 8 | Privacy page, API description, help, notes, changelog | Haiku |
| 9 | **Final check, whole change**, then the second AI tool's review (A6) | Opus, then Codex |

Commit after each step. **Release:** everything goes with the next normal release; nothing is sent to live sites early. Then run the one migration card once (the three sites share a database). Undo: the code works without the new columns, so an older version can go back with no database change.

## 8. Questions for the owner
None of these stops steps 1 to 4.

**1. How should the automatic "any news?" checks be recorded?** During a service each phone asks the site every 2.5 seconds, and each ask is a line today.
- **A. One line per phone every 10 minutes, with a count (recommended).** Every call is still counted and failures get their own line. You lose the exact second of each successful check. About 1,200 lines for 200 phones for an hour.
- **B. One line for every check, as now.** Full detail; about 288,000 lines and 256 MB for the same hour. The log page gets slow, and space may run out.

**2. Should requests for plain files (pictures, scripts, stylesheets) be in this table?** The web server sends them without running our code.
- **A. No; they stay in the host's own log (recommended).** Pages stay fast. Every page, API call, song file, profile picture, logo and QR code is still recorded.
- **B. Yes.** Every file would have to go through our code: dozens of extra lines per visit and noticeably slower pages.
