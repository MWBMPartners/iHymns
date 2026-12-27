# Plan: sign in with email or username, ignoring capitals (#2367)

Written 2026-12-27 by an Opus planning agent from the real code. Status: **design, not built.**
Decisions: D-066 (email or username), D-068 (capitals ignored, mixed-case usernames). Related: D-067 / #2370 (one address per account), planned separately.
Tiers: Sonnet, medium effort, builds code. Haiku, medium effort, does documents. Opus, high effort, reviews; Codex gives the second-tool review.

**Words used.** *Surface*: a place a person types a name and password. *Typed name*: what they put in the first box. *Confirmed address*: `EmailVerified = 1`. *Bucket*: a counter of recent failed tries that locks for 15 minutes when full. *Fold*: trim spaces and turn to lower case, only for comparing. *Guard*: a test that reads the source and fails when a rule is broken.

## 1. What is true today

- Only two pieces of server code check a password at sign-in: `auth_login` in `api.php`, and `attemptLogin()` in `manage/includes/auth.php`. The website window, the channel gate page and the Apple apps all call `auth_login`.
- `resolveVerifiedAccountByEmail()` in `manage/includes/auth.php` already finds one active, confirmed account for an address and refuses if several match. Reuse it; do not write a second rule.
- The database already ignores capitals (`utf8mb4_unicode_ci`), and `Username` is UNIQUE, so "Ann" and "ann" already cannot both exist. **No migration is needed.**
- **Timing leak today:** an unknown name skips the slow password check, so it answers faster than a real one. There is no stand-in hash yet. This plan adds one.
- **Column size:** `tblLoginAttempts.Username` holds 100 characters and an email can be 255. Writing a long typed name fails with a server error.
- Other sign-in routes (emailed link or code, Sign in with Apple, automatic key, TV code) do not take a password. They need no change.

## 2. The shared code (new file `includes/password_sign_in.php`)

Both surfaces call it. Neither keeps its own lookup, password check or failure recording.

**`signInFindAccount(\mysqli $db, string $typed): array`** returns `['userId' => ?int, 'reason' => string]`.
1. Look for the username (exact match, capitals ignored). Found: that is the answer, and the email is never tried. One attempt checks one account.
2. Otherwise, if the text contains `@`, call `resolveVerifiedAccountByEmail()` (moved into this file; `auth.php` loads it, its name and callers stay).
3. Unknown, unconfirmed, shared, switched-off (by email) and badly formed all return `userId = null`. **To every caller that is one outcome: no match.** `reason` is for the server's activity log only.

**`signInCheckPassword(\mysqli $db, string $typed, string $password, string $clientIp, bool $activeOnly): ?array`** returns the account row, or null.
1. Find the account. With `$activeOnly` (the manage login) a switched-off account counts as no match, as today.
2. Read the person bucket (section 3).
3. Always run exactly one `password_verify()`: against the real hash, or against a fixed stand-in hash (bcrypt, cost 12, the cost used everywhere here) when there is no account or no password. Do this even when the person bucket is full.
4. No match, wrong password or full person bucket: record the failure once, the same way, and return null.

`auth_login` keeps its 403 "Account is disabled" after a *correct* password by username. By email, a switched-off account gets the ordinary 401. The request field stays `username` and the 401 sentence stays the same, so older apps keep working.

**What is logged.** Never store a typed address in the attempts table. Known account: its username. Unknown text with `@`: `email:` plus 40 characters of its hash. Other text: cut to 100 characters. The activity log uses the same label. Erasing an account by username therefore still removes that person's rows.

## 3. Limits

| Bucket | Key | Limit | When full |
|---|---|---|---|
| Address the try came from (today's) | IP | 10 in 15 min | 429, as now |
| Typed name (today's `authLoginAcctKey`) | hash of the folded typed name | 20 in 15 min | 429, as now |
| **Person (new)** `auth_login_person` | `authLoginPersonKey(?int $userId, string $typed)`: hash of the account number, or of the folded typed name if there is no match | 20 in 15 min | the ordinary **401**, never 429 |

- The person bucket is the one shared by a username and its email address (the D-066 rule). "Ann" and "ann" share every bucket.
- **Why keep two, and why 401?** With a single shared bucket, a stranger could fill it using a username, then try an email address. An instant 429 would show that the address belongs to that username. With this design the typed-name bucket counts only that exact name, and a full person bucket looks like a wrong password.
- Every failure writes one row to each bucket, matched or not, so unknown and shared addresses fill buckets the same way. Exception: do not add to a person bucket that is already full, so it empties by itself.
- **Accepted cost:** someone attacked from many places under one name may briefly see "wrong password" when using the other. It clears in 15 minutes.
- The key is 45 characters or fewer. No table change. The limiter still lets people in if the counter table cannot be read, as now.

## 4. Surfaces

| File | Change |
|---|---|
| `api.php` `auth_login` | Keep the IP check, typed-name check, captcha and 403. Replace lookup, password check and recording with `signInCheckPassword()` |
| `manage/includes/auth.php` `attemptLogin()` | Same, with `$activeOnly = true`. Keep the waiting-deletion cancel |
| `includes/rate_limit.php` | Add `authLoginPersonKey()` and its action name beside the existing ones |
| `manage/login.php` | Label and hint below. The answer stays "Invalid username or password." |
| `js/modules/auth-window.js` | Label and hint on the sign-in form only; the "required" message says "Username or email" |
| `includes/channel_gate.php` | Label and hint |
| `IHFeatures/LoginView.swift` | See section 6 |

Web fields: label **Username or email**; stay `type="text"` (an `email` type would refuse usernames); `autocomplete="username"`, `inputmode="email"`, `autocapitalize="none"`, `spellcheck="false"`. Password stays `current-password`.

Hint, always visible under the field, never chosen from the server's answer: **"Email not working? Use your username."**

## 5. Capitals (D-068)

New `includes/username_rules.php`: `usernameClean()` (trim only) and `usernameProblem()` (3 to 100 characters, `A-Z a-z 0-9 _ . -`). Every place that accepts a new username uses it and stores the name as typed.

| Place | Change |
|---|---|
| `api.php` `auth_register` | Stop lowercasing name and email; use the rule. This adds the missing 100 limit |
| `api.php` `auth_change_username` | Same. Compare with the current name *exactly*, so "ann" can become "Ann" |
| `api.php` `admin_user_create` | Same; its limit goes from 50 to 100, like the rest |
| `api.php` `admin_user_rename`, `manage/users.php` rename | The save is right; the reply wrongly shows lower case. Show the name as stored |
| `createUser()` and `renameUser()` in `manage/includes/auth.php` | Apply the rule inside both. `manage/users.php` create and `manage/setup.php` check only length today, so `@` gets through |
| `js/modules/settings.js`, `includes/pages/settings.php` | Drop `toLowerCase()`; accept A-Z; reword the "Lowercase letters" help |
| `AccountFormRules.swift` | `normalisedUsername` only trims; `usernameProblem` accepts A-Z |

If two people claim "Ann" and "ann" at the same moment, the database refuses the second. Turn that error into the ordinary 409 "taken" answer in register, rename and create.

**Checked, no change needed:** the limit keys (already folded); profile handles and their "same as your username" check (handles are separate from usernames, and it folds); avatar colour and picture hash (fold); the typed-name confirmation in `user_status.php` (folds); password reset and email-code lookups (fold); attempt-log erasure (the database ignores capitals); email change and "put my address back" (already store as typed, compare folded); activity log, sync and export (use account numbers; names are display only). Names the site makes from an email or Apple sign-in stay lower case because nobody typed them.

**Email:** stored as typed at sign-up, compared trimmed and folded everywhere. Existing rows are not touched.

## 6. Apple

- `LoginView.swift`: label "Username or email"; replace the hint that says "not your email address"; `.textContentType(.username)` and, on iPhone, iPad and Vision only, `.keyboardType(.emailAddress)`; password `.textContentType(.password)`. Keep autocorrect and capitals off. Send the text trimmed, not lowercased.
- A 401 on this screen now reads "Please sign in again to continue." Add a sign-in message (like `accountDeleteUserFacingMessage`): "Those details did not work. Check them and try again. If you used your email address, try your username." Show it for **every** 401.
- `iHymns.entitlements` and `iHymns-macOS.entitlements`: add `webcredentials:` for `ihymns.app`, `www`, `beta` and `dev`. This lets the app offer passwords saved for the website. The Associated Domains permission is already in use, so no new permission type is needed.
- `apple-app-site-association.php` already names `webcredentials`. On 2026-12-27 all four live hosts answered 200 with no "placeholder team id" flag, and `ihymns.app` names the real team and app.
- **Apple TV: separate step, not in this build.** `iHymnsTV.entitlements` has no associated domains. It would need the same four `webcredentials:` lines, Associated Domains switched on for the TV app's id, and a new signing profile. It belongs with phase S3 of `docs/plans/apple-tv-programme.md`.

## 7. Tests

Every one must be seen to fail with the change shown, then be put back.

| Test | Proves | One change that must turn it red |
|---|---|---|
| **New** `tests/php/test-password-sign-in-core.php` (real MariaDB, `IHYMNS_TEST_DSN`, own scratch database, loud SKIP) | Username and confirmed email both work, in any capitals | Remove the email step |
| same | Unconfirmed refused | Drop the `EmailVerified` test |
| same | Shared address refused, even with one owner's right password | Add `LIMIT 1` to the resolver |
| same | 10 fails by username plus 10 by email, from different IPs, block both; the block is null, not a 429 | Key the person bucket on the typed name |
| same | Unknown, shared, unconfirmed and wrong-password each write the same number of rows | Return early on no match |
| same | A 255-character address causes no error and is not stored as text | Log the raw typed name |
| **New** `tests/php/test-username-case.php` (real MariaDB) | "Ann" refused when "ann" exists; "Ann" stored as typed; "ann" can become "Ann"; `@` refused in `createUser()` | Put `strtolower` back; compare folded in rename; drop the rule from `createUser()` |
| **New** `tests/php/test-password-sign-in-guard.php` (reads the tree) | Every `password_verify(` is in the shared file or on a short list with a reason (re-asking a signed-in person). No surface has its own lookup. The stand-in hash has the same cost as every `password_hash(` | Paste a lookup into `login.php`; change the stand-in to cost 10 |
| Update `tests/php/test-auth-rate-limit.php` | Sections 3c, 3e and 3f find surfaces by calls to `signInCheckPassword(`, still at least two; typed-name check comes first | Delete that check from one surface |
| **New** `tests/test-sign-in-fields.js` (reads the tree) | Every sign-in form has the label, hint and field settings; username rule agrees across PHP, `settings.js`, `settings.php`, `api-docs.yaml` and Swift | Change one pattern back to `a-z` |
| **New** `tests/test-apple-webcredentials.js` (reads the tree) | In every entitlements file with `applinks:`, the `webcredentials:` hosts are the same set and equal `DeepLinkRouter.allowedHosts`; the association file names `webcredentials` | Delete the `beta` line |
| Update `tests/test-apple-account-forms.js` | It reads the username minimum from `api.php`; read it from the shared rule. Add LoginView's field settings | Remove `.textContentType(.username)` |
| Update `AccountFormsTests.swift`; add the 401 message test | "Jane" keeps its capital; sign-in 401 has its own words | Put `.lowercased()` back |

Swift: `bash appApple/Scripts/swift-test-isolated.sh --filter AccountForms` only, never a bare `swift test`. Database: the `ihymns-test-mariadb` container (11.4) exists but was stopped when this was written.
Cannot be checked here, mark **NOT RUN**: real password filling on an iPhone and a Mac. It needs a signed build on a device.

## 8. Documents (Haiku)

- `api-docs.yaml`: `auth_login` accepts a username or confirmed email in `username`; a shared address gets the ordinary 401; new username pattern in register and change; admin create limit.
- `includes/pages/help.php`, `help/getting-started.md`, `help/troubleshooting.md`: sign in with either; the address must be confirmed (changing it means confirming it again); use the username if the email does not work; capitals do not matter.
- `includes/pages/privacy.php`: the email line says only that we email a code or link. Add that a confirmed address can be used with a password.
- `SECURITY.md` (the login brute-force paragraph), `wiki/User-Accounts-&-Roles.md` (login flow), `wiki/Security.md` ("lowercased" is no longer true), `appApple/dev-docs/Provisioning-Runbook.md` (already claims `webcredentials`; list all four hosts).
- `CHANGELOG.md`; `WHATS-NEW.md`: "**Sign in with your email address or your username** — Use whichever you remember. Your email address works once you have confirmed it. Capital letters no longer matter, and your username can now have them."

## 9. Build order

| Step | Work | Tier |
|---|---|---|
| 1 | `username_rules.php`, all of section 5 on the server and web, `test-username-case.php` | Sonnet |
| 2 | `password_sign_in.php`, person bucket, both surfaces, core and guard tests, limit-test update | Sonnet |
| 3 | Web labels and hints, `test-sign-in-fields.js` | Sonnet |
| 4 | Apple rules, `LoginView`, message, entitlements and their tests | Sonnet |
| 5 | Documents | Haiku |
| 6 | Full PHP and Node runs, Opus review, Codex review | Opus, Codex |

Write the failing test first in steps 1 and 2. Commit and push after each step, marked "not yet reviewed" until step 6. **Retry limit:** two attempts at a failing step, then stop and report. Reviews: three rounds at most, serious faults only. Steps 3 and 4 do not depend on each other. Neither may reach people before step 2 is live, or the label would promise something the server refuses. Before step 4, check that no other work has uncommitted changes in the same Apple files. Do not touch the Xcode project or scheme files.

## 10. Risks

- **Everyone is locked out by a mistake in step 2.** The core test covers a plain username success first; try all surfaces on the dev site before promotion.
- **An existing username containing `@`** (possible through the two unchecked admin forms) wins over the same text as an email. It cannot be made by the public. Once step 1 lands, no more can be made.
- **Old hashes with a different cost** would still answer at a slightly different speed. All current code uses cost 12. Not chased here.
- **Sign-up still says when a name or address is taken.** That is an existing, limited and accepted choice; D-066 covers sign-in only.
- **D-067 lands first or later:** either is fine. The "several accounts" refusal stays as a second lock.

## 11. Settled from the decisions, not asked again

A switched-off account does not make an address "shared": the emailed-link sign-in already works that way (#1635). The person bucket answers 401 (section 3), because D-066 forbids revealing that an address exists. The hint is always shown, for the same reason.

**Questions for the owner: none.**
