# Accounts, profiles, syncing and requests: build plan (#2300, decisions D-035 and D-036)

Written 2026-12-24 by an Opus planning agent from the real code. Tier: Sonnet (medium effort) builds each phase; Opus reviews. The second-tool review waits (D-039), so each commit says "not yet reviewed by a second AI tool". Order: web, then Apple, then Android (D-028).

**Status:** plan only. Nothing is built.

# Part 1: the plan in plain words

## What people will notice

- **Joining and signing in.** "Create account" becomes its own step and says what you get. "Forgot password?" is always there and emails a link that opens a "choose a new password" screen. Nobody has to copy and paste a code any more.
- **Safety.** You get an email when your password, email address or username changes, with a "This wasn't me" link.
- **Knowing your work is saved.** A line says "Synced 2 min ago", "3 changes waiting", "Offline" or "Couldn't sync: Retry". If saving is paused, a banner says so until it is over.
- **Nothing lost quietly.** If two devices change one set list, the newest change wins and the other copy is kept for 30 days. Deleted set lists can be brought back for 30 days. Deleting a set list or favourite shows Undo for 10 seconds.
- **Signing in on a shared computer** asks before adding what is on that computer to your account.
- **Settings** is one page, and each setting says "Follows you" or "This device only".
- **Leaving.** Deleting an account waits 30 days. Signing in again cancels it. "Delete now" is still there.
- **Pictures.** Your initials by default. You can upload a photo, or choose an outside picture service after reading what it is told.
- **A public page,** only if you switch it on, with your display name and the set lists you pick.
- **Song requests.** A message from the curator, an "Updated" dot, an "Open song" link, and an email if you asked for one.
- **History.** Pause it, clear it, or remove one song.
- **Apple apps** get the same things as real app screens, with VoiceOver (Apple's screen reader) labels.

## Phases

| Phase | What | Tier / size | Depends on |
|---|---|---|---|
| W0 | Safer email changes. **Ship first, on its own** | Sonnet S | none |
| W1 | All the database additions, in one batch, unused until later phases | Sonnet M | none |
| W2 | Sign-in window: Create account step, required email, emailed reset link | Sonnet M | W0 |
| W3 | Reset link from a church admin, for accounts with no email | Sonnet M | W1, W2, **Q1** |
| W4 | Security emails with "This wasn't me" | Sonnet M | W0, W1 |
| W5 | Sync status line and "saving is paused" banner | Sonnet M | none |
| W6 | Newest change wins, and "Earlier versions" | Sonnet L | W1 |
| W7 | Undo, and "Recently deleted" | Sonnet M | W6 |
| W8 | Ask before merging on sign-in | Sonnet M | W5 |
| W9 | Settings as one page, with badges | Sonnet M | W5 |
| W10 | 30-day account deletion | Sonnet L | W1, W4, W9 |
| W11 | Avatars: initials, opt-in services, photo upload | Sonnet M | W1, W9 |
| W12 | Public profile page | Sonnet M | W1, W10, W11 |
| W13 | Song-request updates | Sonnet M | W1 |
| W14 | History controls | Sonnet S | W9 |
| W15 | Close-out: help, wiki, API description, rules | Sonnet S | all web |
| A1 | Apple: calls and models, VoiceOver labels, label check | Sonnet M | W2 |
| A2 | Apple: create account, forgot password | Sonnet M | A1 |
| A3 | Apple: edit profile, change password, avatar | Sonnet M | A1, W0, W11 |
| A4 | Apple: download my data, My requests | Sonnet M | A1, W13 |
| A5 | Apple: duplicate, Undo, Recently deleted, Earlier versions | Sonnet L | A1, W6, W7 |
| A6 | Apple: sync status, paused banner, ask before merging | Sonnet M | A1, W5, W8, #2292 |
| A7 | Apple: devices list, history controls, 30-day deletion | Sonnet M | A1, W10, W14 |
| D1 | Android | later | #2293, #258 |

Recommended order: W0, W1, W2, W4, W5, W6, W7, W8, W9, W10, W13, W14, W11, W12, W15, then Apple. W3 fits in when Q1 is answered. Two builders must not edit `api.php`, `user-auth.js` or `settings.php` at the same time.

## Design rules for every phase

1. **Reuse the one existing core.** One sign-in maker (`apiTokenMint()`), one ender (`apiTokenRevokeAllForUser()`), one eraser (`accountErase()`), one share core, one Undo helper.
2. **A site without the new tables behaves as today.** Every new table or column is checked for before use.
3. **Never lose the only copy.** If the older copy cannot be saved, the change is refused, not made.
4. **The server's clock decides.** A device's clock is never trusted.
5. **Lists come from the code,** never typed a second time.
6. **Status number plus a short machine word** (`reason`) tells the app what happened, never the wording.

# Part 2: facts checked in the code

1. Register and sign-in share one form in `js/modules/user-auth.js`. The email field says "optional". Links such as "Forgot password?" are `role="button"` text, not buttons.
2. The server already emails a reset link (one hour, one use), but the window still talks about a "reset token" to paste, and hides "Forgot password?" when emailed-code sign-in is the main choice. An account with no email gets nothing and is not told.
3. `auth_register` accepts no email. The email column is not unique in the database (#1635).
4. Profile editing exists in three places: `auth_update_profile`, the admin API and `/manage/users`. The last two share `updateUserProfile()`; the first has its own SQL.
5. On a set-list clash, `user_setlists_sync` keeps the account copy and refuses the device's (`newer_on_server`). The browser then drops its copy and shows a short message, so **today the refused edit is lost**. No earlier versions are stored.
6. A deleted set list's id can never be used again (protocol 2 deletion markers, #1923).
7. `_onLoginSuccess()` merges local favourites, set lists, tags and history straight away, without asking.
8. `sign-out-guard.js` `countUnsentChanges()` already counts waiting changes. `unsent-edits.js` marks a whole store, not one list. A local set list has `createdAt` but no "last edited" time.
9. `app_status` does not say that saving is paused; people find out from a 6-second message.
10. `undo-delete.js` and `toast.js` already do a 10-second Undo; the public site's `app.showToast()` has no action button.
11. `account_delete` erases at once. `accountErase()` works from the live database links, so new linked tables are covered automatically; the export does the same (rule #54).
12. The avatar default is Gravatar, in PHP and in a JavaScript twin.
13. The update code for song requests exists twice. The page needs `review_song_requests` and checks the song exists; `admin_song_request_update` uses a typed role list and does not check. Nobody is notified.
14. "Clear history" removes the person from the view rows and keeps the rows, so song counts stay right.
15. A church admin can add anyone to their church by username, without that person agreeing (`org_admin_member_add`). This matters for W3 (Q1).
16. The site has no timed jobs. Existing patterns: a web address protected by a key that a scheduler calls (`webhook-drain.php`, `language-registry-refresh.php`), or tidying during normal requests.
17. Apple has sign-in, emailed code, per-device sign-in, sign out everywhere, delete, sending a request and set-list sync. It has none of: register, forgot password, edit profile, change password, download my data, My requests, devices list, duplicate set list. `auth_me` returns no email.

# Part 3: web phases in detail

"API" means the matching line in `api-docs.yaml` changes in the same commit, and `test-manage-action-api-coverage.php` gets a mapping for any new `/manage` action (rule #48). Every new check is derived from the tree and proved by breaking the code and watching it fail (rule #34).

## W0 Safer email changes

- **People see:** changing your email asks for your password, or an emailed code or Apple sign-in if you have no password. The new address shows "Not confirmed yet" until its link is opened. The old address is told.
- **Build:** one core, `includes/account_profile.php`, used by all three places in fact 4. Rules: an address used by another account is refused (409, `email_in_use`); a changed address always becomes unconfirmed, in the same UPDATE; open confirm, reset and emailed-code tokens are cancelled; the change is logged without the full address; the last way to sign in cannot be removed. Changing only the display name asks for nothing. Someone who already shares an address with another account can still edit their name.
- Move the identity check inside `_accountDeleteReauth()` into a shared helper; do not copy it. Add attempt limits. Take a named lock on the address while checking, because the column is not unique.
- **Files:** the new core, `api.php`, `manage/includes/auth.php`, `manage/users.php`, `user-auth.js`, `settings.php`, one email template.
- **Schema:** none. **API:** `auth_update_profile` gains the check fields and reasons; `auth_me` gains `email`, `email_verified`, `has_password` (added, nothing removed).
- **Tests:** real-database truth table; a check that finds every UPDATE of `tblUsers.Email` and allows only the core and the eraser.
- **Risk:** older pages that send no password. The server answers with a reason and the page asks. After release, an admin should run a one-off, read-only check for addresses used by more than one account.

## W1 The database batch (rules #19, #20, #41)

One migration, `appWeb/.sql/migrate-accounts-ux.php`, its exact mirror in `schema.sql`, one registry entry whose check covers every object, and a `@migration-adds` line per column. Backtick every name. Add only; change no existing data. Resolve includes with `IHYMNS_INCLUDES_DIR`.

| Object | Holds | Used by |
|---|---|---|
| `tblUserSetlistVersions` | owner (linked), set-list id, name, songs, plan, its expiry, `Reason` (`overwritten`, `refused`, `deleted`, `expired`), who wrote the change that replaced it, saved at, keep until | W6, W7 |
| `tblUsers.DeletionRequestedAt`, `DeletionDueAt`, `DeletionReminderSentAt` | the 30-day wait | W10 |
| `tblAccountSecurityTokens` | hashed "This wasn't me" token, owner (linked), event, previous email, expires, used | W4 |
| `tblUserAvatars` | owner (linked, one row), image bytes, type, sha256, random public id, uploaded, removed at / by / reason | W11 |
| `tblUserPublicProfiles` | owner (linked, one row), chosen handle (unique), public or not (default no), hidden by admin at / by / reason | W12 |
| `tblSharedSetlists.ShowOnProfile` | default 0 | W12 |
| `tblSongRequests.MessageToRequester`, `NotifyRequester` (default 0), `StatusChangedAt`, `RequesterSeenAt`, `NotifiedAt` | request updates | W13 |
| `tblPasswordResetTokens.IssuedByUserId`, `Kind` | who issued a link: `email`, `church_admin`, `site_admin` | W3 |
| `tblOrganisationMembers.ResetHelpAllowedAt` | the person's own yes to reset help | W3, if Q1 is A |

- Growing word lists are VARCHAR checked in PHP, never ENUM. Times are DATETIME in UTC.
- **Export:** versions, profile, request fields and the photo are the person's own, so they are exported (the photo as a note plus its link, like other binary columns). Security tokens go in the excluded list with a reason. "Removed by" columns join the reviewer list.
- **Tests:** existing schema, migration, export and delete-coverage guards; `test-schema-installs.php` builds it for real.
- **Risk:** the three sites share one database, so older code must run against it. All additions are optional or have defaults.

## W2 Sign-in window

- **People see:** Sign in; a separate "Create account" step with "What you get" (favourites and set lists on every device, sharing, request updates); email marked required with the reason; "Forgot password?" always visible; "Email me a link", always answered "If that account has an email, a link is on its way. No email on your account? Ask your church admin."; the link opens a new-password screen. No paste-a-token form.
- **Server:** `auth_register` answers 400 `email_required` when a person signs themselves up. Exempt: accounts made by an admin and the very first set-up account. Existing accounts are untouched. Old reset links keep working.
- **SIGNula.id:** sign-in choices are drawn from one small list, so a later "Continue with SIGNula.id" button is one entry plus rows in the existing `tblUserAuthProviders`. No button is shown now.
- **Files:** `user-auth.js` (move the window into `js/modules/auth-window.js`), `api.php`, `help/getting-started.md`, `help/troubleshooting.md`.
- **Schema:** none. **API:** `auth_register`.
- **Tests:** only the exempt paths may skip email; every control in the window is a real button or link; the emailed link's address is read by the client (rule #33).
- **Risk:** installed Apple apps cannot register, so nothing there breaks. If the email service is not set up, say so instead of promising an email.

## W3 Reset link from a church admin (waits for Q1)

- **People see:** on the member list in "My organisations", "Get a reset link" for members whose account has no email. It is shown once for the admin to pass on. The person sees a notice after signing in that a link was issued and by whom.
- **Rules:** the member must be in that admin's church (re-checked against the stored row), have no email, and hold no staff role and no admin or owner role in any church. One use, one hour, a new link cancels the old one, logged, limited per admin. People outside these rules are helped by a site admin with `edit_users`.
- **Files:** `includes/password_reset_admin.php` (one core), `manage/my-organisations.php`, `manage/users.php`, `api.php`. **Schema:** W1. **API:** `org_admin_member_reset_link`, `admin_user_reset_link`.
- **Tests:** a real-database table of who may reset whom, including another church's admin; the link never appears in the log.
- **Risk:** this is the one place one person can open another's account; hence Q1 and the notice.

## W4 Security emails

- **People see:** an email after a password change or reset, email change (to the **old** address), username change, or deletion request. "This wasn't me" opens a page with one button. Pressing it ends every sign-in, puts the old email back if that was the change, cancels a pending deletion and sends a fresh reset link.
- **Why a button:** mail scanners open links by themselves, so opening the link must change nothing.
- **Files:** `includes/account_security_notice.php`, one template pair, `includes/pages/account-security.php` with an ES module (rule #30), `api.php`. **Schema:** `tblAccountSecurityTokens`; hashed, 7 days, one use. **API:** `account_security_report`.
- Sending never blocks or undoes the change. Emails show UTC, labelled (rule #59). Links use `appCanonicalHost()`.
- **Tests:** every account-changing action found in the tree must call the notice or carry a reason; GET changes nothing; second use fails.
- **Risk:** someone holding only the old mailbox could use it to take an account back, so it is short-lived and never skips the password reset step. Putting back an address another account has since taken is refused.

## W5 Sync status and paused banner

- **People see:** one line in the account menu and in Settings, with the four D-036 wordings and a Retry button; a banner "Saving is paused. Your changes are kept on this device." that goes by itself.
- **Build:** a pure module, `js/modules/sync-status.js`, given: waiting count (`countUnsentChanges`), last success, last error, online or not. The sync functions must report failure instead of only returning nothing. The time refreshes each minute but is not read out each minute; only a change of state is announced.
- `app_status` gains `accountWrites: true|false` from the existing switch. The banner sits in the page flow; if fixed, it follows rule #32. Event names live in `constants.js`.
- **Files:** above plus `user-auth.js`, `app.js`, `index.php`, `settings.php`, CSS. **Schema:** none. **API:** `app_status`.
- **Tests:** state table; every store counted at sign-out is counted here; an unread `accountWrites` means no banner.
- **Risk:** `app_status` is checked occasionally, so a refused save must also show the banner at once.

## W6 Newest change wins, with Earlier versions

- **People see:** "This list was also changed on another device. The newest version was kept. See earlier versions." Each set list has an "Earlier versions" screen with Preview and "Use this version".
- **Server:** one helper, `includes/setlist_versions.php`, saves the copy that is about to be replaced, in the same transaction. If that fails, the replacement does not happen.
- **What counts as newest:** each changed list is sent with `ageSeconds`, how long ago it was edited on that device. The server compares its own clock minus that age with the stored time. Negative ages count as 0. A tie keeps the account copy. An older app that sends no age keeps today's result (account copy stays), but the refused copy is now saved too.
- **When a copy is saved:** on a real clash, and when a collaborator or share-link editor changes a list. Not on a person's ordinary saves. Repeated edits by the same other person within 10 minutes make one version. At most 20 per list, 30 days, tidied during normal requests.
- **Use this version** saves the current copy first, then goes through the normal write path.
- **Files:** the helper, `api.php` (`user_setlists_sync`, collaborator removal paths), `includes/setlist_collab.php`, `includes/SharedSetlist.php`, `includes/user_sync.php`, `setlist.js`, `user-auth.js`. The client records a per-list edit time on the device and strips it before sending.
- **Schema:** W1. **API:** `setlist_versions`, `setlist_version_restore`; additive `ageSeconds` and `conflicts[].resolution`.
- **Tests:** a check that finds every UPDATE, DELETE and upsert of `tblUserSetlists` in the tree and requires the helper or a written reason; two-device real-database test; wrong-clock test; titles go through the public-domain rule (rule #57).
- **Risk:** the hardest phase. Keep protocol 2 and its deletion markers unchanged. If the site has no versions table, keep today's behaviour and do not switch to "newest wins".

## W7 Undo and Recently deleted

- **People see:** deleting a set list or favourite (one, several or all) shows Undo for 10 seconds. "Recently deleted" lists set lists for 30 days with Restore and "Delete for good". One set list no longer asks first; "remove all favourites" still asks.
- **Build:** `deferDelete()`; `app.showToast()` passes an action to `toast.js`. The Undo message must be reachable by keyboard. A delete still in its 10 seconds counts as unsent at sign-out.
- **Restore** creates a **new** id (fact 6) and, in one transaction, moves collaborators, the schedule and share links to it. Links the person had revoked stay revoked.
- Lists that reached their expiry date appear too, marked "Expired", and come back with no expiry.
- **Files:** `setlist.js`, `favorites.js`, `app.js`, `sign-out-guard.js`, W6 helper, `api.php`. **API:** `setlists_deleted`, `setlist_restore`, `setlist_delete_forever`.
- Signed-out people get Undo, but not Recently deleted, and the screen says why.
- **Tests:** extend `test-undo-delete.js`; every delete path in the tree uses it; restore keeps collaborators and links; restore twice makes one list.
- **Risk:** another device that is offline must not bring back the old id; the existing markers handle that and must be tested.

## W8 Ask before merging

- **People see:** "This device has 12 favourites and 2 set lists that aren't in your account. Add them?" with "Add to my account" and "Keep only on this device". Closing the box adds nothing.
- **Build:** ask before `triggerUserDataSync()`. Do not ask when there is nothing local or `account-data-owner.js` shows it is already this person's. "Keep only on this device" sets the items aside with the existing per-owner store, and they come back after sign-out. Custom tags and history follow the same answer.
- **Files:** `user-auth.js`, `account-data-owner.js`, `app.js`. **Schema/API:** none.
- **Tests:** nothing is sent before an answer; every registry entry marked `claim` is covered; the silent start-up sign-in does not ask again.
- **Risk:** a set-aside store is personal data, so sign-out clearing and its test must know about it (rule #54).

## W9 Settings as one page

- **People see:** Account, Security and devices, Sync, Appearance, Reading, Search and home, Offline and this device, Notifications, Privacy and history, Your data. Links jump to each. Each setting has a badge in words, not only colour.
- **Build:** badges come from `profile_registry.php`. A control names its registry id in a `data-` attribute; one with no entry needs a written reason and reads "This device only". If account sync is off on this site, or the person is signed out, a syncing setting says "Follows you when you sign in and sync is on".
- `#tab-profile` and `#tab-app` still land in the right section (used by `index.php`, `home.php`, `manage/index.php` and `admin-nav.php`).
- **Files:** `settings.php` split into partials, `settings.js`, CSS, help. **Schema/API:** none.
- **Tests:** every control has a badge; every settings link in the tree lands on a real section; existing settings guards still pass.
- **Risk:** the page is a shared copy, so nothing personal may be put in the HTML.

## W10 Deletion after 30 days

- **People see:** "Your account will be deleted on [date]. Sign in before then to keep it", or "Delete now". An email confirms it and another comes 3 days before. Signing in again shows "Welcome back. Your account will not be deleted." People with no email are told on screen that no reminder can be sent.
- **Request:** same identity check as today; end all sign-ins and automatic sign-in keys; hide the public profile. The account stays active so that every sign-in route still works. Shared links keep working until the end.
- **Cancel:** inside `apiTokenMint()`, the one maker, so no route is missed; `/manage` sign-in must also cancel if its mint fails, because that failure is ignored today. Tell the person by email as well.
- **Final step:** claim the row only if its due date is unchanged, re-check it is not the last global admin, then `accountErase()`. Safe if all three sites try at once. Reminders are claimed the same way. If the reminder could not be sent, still erase on the date shown to the person.
- **Apple sign-in:** withdrawing Apple's permission needs a stored Apple token. If only a one-time code is available, do it at request time.
- **Runner:** `account-deletion-run.php` (key-protected, no `.php` in the public address), called daily, plus a small amount of work during `app_status`.
- **Immediate, unchanged:** "Delete now" and a deletion by a site admin. Without the W1 columns, the site keeps today's immediate deletion and today's words.
- **Files:** `includes/account_deletion.php`, `api.php`, `includes/api_tokens.php`, `manage/includes/auth.php`, `.htaccess`, `settings.php`, `privacy.php`, help, templates. **API:** `account_delete` gains `when: "grace"|"now"`; a request that does not say keeps **now**, so installed Apple apps stay truthful.
- **Tests:** real-database time-travel test; sign-in during the claim; every sign-in route found in the tree cancels; privacy page wording.
- **Risk:** the most serious phase: a mistake deletes someone. It needs an Opus review of its own. **Set-up step for the owner:** a daily call with the key.

## W11 Avatars

- **People see:** initials on a colour. Under "Picture": Initials, Upload a photo (with crop), or an outside service with a note such as "Gravatar is sent a scrambled form of your email address".
- **Build:** one shared list of services instead of the typed copies. No choice now means initials, so people who never chose stop contacting Gravatar. Anyone who chose a service keeps it.
- **Upload:** JPEG, PNG or WebP; 5 MB; size checked before decoding; redrawn on the server as a 512-pixel square, which removes location data; no SVG. Served by `avatar.php` through an extensionless address with a random id, modelled on `org-logo.php`. Admin removal needs a reason and is logged. The photo is erased with the account.
- **Files:** `includes/avatar.php`, `includes/user_avatar_admin.php`, `avatar.php`, `.htaccess`, `user-auth.js`, `admin-nav.php`, `manage/users.php`, `privacy.php`. **API:** `avatar_upload`, `avatar_delete`, `admin_avatar_remove`.
- **Tests:** hostile files; no outside request unless chosen; PHP and JavaScript agree.
- **Risk:** the privacy page must change in the same commit.

## W12 Public profile page

- **People see:** `/profile/<handle>` with display name, picture and chosen set lists. Off until switched on. The handle is chosen, and we warn against using the sign-in username.
- **Build:** it lists existing **view** links marked "Show on my profile" through the share core (rule #40); revoked, expired and edit links never show. Hidden songs show "Song not available" (rule #57). Asks search engines not to list it. Never in the shared page cache. An unknown, switched-off or hidden handle all give the same 404.
- An admin can hide a profile with a reason. Visitors get a "Report" link to the existing contact route.
- **Files:** `includes/pages/profile.php`, `includes/public_profile.php`, `js/modules/public-profile.js`, `router.js`, `settings.php`, `manage/users.php`. **API:** `public_profile`, `public_profile_update`, `admin_public_profile_hide`.
- **Tests:** the reply contains only allowed fields; route, public-domain and account-deletion checks.
- **Risk:** reserved and misleading handles (admin, support); keep one list. The rule about `ShowSharerName` still applies on the share page itself.

## W13 Song requests

- **People see:** in My requests, the curator's message, an "Updated" dot until opened, and "Open song" when Added. When asking: "Tell me when this changes", off by default, usable only with an email.
- **Curators see:** two boxes, "Message to requester (they will see this)" and "Staff notes (private)".
- **Build:** one core, `includes/song_request_admin.php`, for the page and the API, both using `review_song_requests` and both checking the song. Email only on a real change of status or message, with the email and the tick both present, at most once per change. Signed-in people also get a bell notice through `notifyUser()`.
- "Open song" appears only if that person may see the song.
- **Files:** that core, `manage/requests.php`, `api.php`, `my-song-requests.js`, both request forms, `help/requesting-a-song.md`. **API:** `song_request`, `song_request_submit`, `my_song_requests`, `my_song_requests_seen`, `admin_song_request_update`.
- **Tests:** staff notes never appear in any requester reply or email; page and API behave the same.
- **Risk:** the typed role list and the permission may differ on a site that changed its permissions; the permission is the correct one (gate-parity rule).

## W14 History controls

- **People see:** "Pause history", "Clear history" and a remove button on each song.
- **Build:** pause is an account setting, `privacy.pauseHistory`, obeyed by the **server** in `song_view` and `song_history_backfill`, so older apps obey too: the view still counts, without the person. The browser also stops its local list. It must work even where wider settings sync is off. Remove and clear both unlink the person from the rows (fact 14). A clear made offline is retried.
- **Files:** `profile_registry.php` (next schema version, plus the bundled Apple copy), `api.php`, `history.js`, `settings.php`. **Schema:** none. **API:** `song_history_remove`, `song_history_pause`.
- **Tests:** paused means no row with that person from any path; registry lockstep.
- **Risk:** a clear waiting to be sent must count as unsent at sign-out.

## W15 Close-out

Help pages, wiki (including the wrong permissions page, #1715), `WHATS-NEW.md` (each visible phase adds its own line when it lands), the changelog, `api-docs.yaml`, a project rule for "archive before replacing a set list" and "deletion cancels in the sign-in maker", accessibility and polish checks, and `docs/HANDOFF.md`.

# Part 4: Apple phases

All run in `appApple/Packages/iHymnsKit`. iPhone, iPad, Mac and Vision get every screen. TV and Watch keep code pairing and gain no typing screens; they show status only. Never open the website inside the app (D-036). Built and tested on the owner's Mac (A22), only through `appApple/Scripts/swift-test-isolated.sh` (rule #60).

| Phase | Detail |
|---|---|
| A1 | `IHAPI` calls and `IHModels` types for W0 to W14, decided by status plus `reason`. Labels and hints on account, settings, favourites, set-list and sign-in screens. New check, `tests/test-apple-icon-button-labels.js`, finds every icon-only button in the Swift tree and fails without a label. Reading order is #2329. |
| A2 | Create account with "What you get" and required email; forgot password. The emailed link opens the website's new-password page in the normal browser unless the app already handles that link type; any project-file change is a separate owner approval. Sign-in goes through the one session controller (rule #56). |
| A3 | Edit profile, change password, picture. A password change ends other devices, so the app must keep its own current sign-in. |
| A4 | Download my data through the share sheet or a save panel, with the temporary file removed afterwards. My requests with message, dot and Open song. |
| A5 | Duplicate a set list (a new id, a copied name, no share links, collaborators or schedule; same rules as web #2291), Undo, Recently deleted, Earlier versions. Sends `ageSeconds`. `deleted` and `since` are still always sent. |
| A6 | Status line, paused banner, ask before merging. Uses #2292's offline work; do not build a second queue. |
| A7 | Devices list with sign out and rename; history controls; "Delete in 30 days" and "Delete now". Signing out this device goes through the unsent-changes question. |

**Tests:** package tests with in-memory Keychain, the existing `test-apple-*` source checks, and a build for each platform.
**Risks:** App Store review expects deletion inside the app to be clear and real, so state the date. An app newer than the server must hide what the server lacks.

**D1 Android:** after Apple, from the same API. No work now.

# Part 5: settled from recorded decisions

These are my readings of D-035, D-036 and the owner's principles, not new owner decisions. Each is easy to change.

1. "Newest" means last edited, not last sent.
2. No email for every new sign-in: it would bury people, and a browser cannot be recognised reliably. File an issue if wanted.
3. Undo replaces the question for one set list; "remove all" still asks.
4. A restored list has a new id behind the scenes; its links and helpers move with it.
5. Public profiles ask search engines not to list them.
6. A site admin's deletion stays immediate.
7. People who never chose a picture move to initials.
8. "Tell me" and public profiles start off.

# Part 6: open questions for the owner

## Q1. When may a church admin make a password reset link for a member?

- **The decision:** what must be true before a church admin can help a member with no email back into their account.
- **Why it needs deciding:** D-035 says these members ask their church admin. The code shows that a church admin can add anybody to their church by username, without that person agreeing. So "is a member" alone would let a dishonest admin add someone and then open their account.
- **Options:**

| Option | What it means for people |
|---|---|
| A. The member says yes first | A member with no email is asked once, while signed in: "If you forget your password, may [church] help you back in?" Safest. Someone who never answered must ask the iHymns team instead. |
| B. A 7-day wait after joining | Nothing to agree to, and the member is told when a link is made. Easier, but a patient dishonest admin could still do it. |
| C. Only the iHymns team makes links | Safe, but slower, more work for the team, and it changes D-035. |

- **Recommendation:** A. It keeps D-035's answer, and nobody's account can be opened by someone they did not trust.
- **What I need back:** "A", "B" or "C".
- **Does it block anything?** Only W3. Until then, members with no email are helped by the iHymns team.

## Q2. Roughly when will SIGNula.id exist?

- **The decision:** none about design; a rough date only. SIGNula.id is your planned single sign-in for all your products. Passkeys (signing in with a fingerprint or face) and codes from an authenticator app wait for it (D-036).
- **Why it needs asking:** D-036 says you should give a rough date. The code cannot tell us.
- **Options:** (A) a rough month: we plan the connection for then. (B) Not known: iHymns carries on with passwords, emailed codes and Apple sign-in, with no extra protection such as passkeys until it arrives.
- **Recommendation:** B is fine for now. W2 leaves the place to plug it in, and W4's security emails help meanwhile. If it looks more than a year away, it would be worth looking at D-036 again.
- **What I need back:** a month, or "not known yet".
- **Does it block anything?** No.

# Part 7: NOT RUN

This plan came from reading code, decisions and issues. No tests, database, browser, email, device or Apple build was run for it, and no second AI tool has reviewed it. Builders must confirm: the exact Apple link handling (A2), the photo library on the live server (W11), and how the daily call will be made (W10). Real two-device, real-email and real-screen-reader checks belong to each phase's own report.
