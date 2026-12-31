<?php

declare(strict_types=1);

/**
 * iHymns - the privacy page says what the account features really do (PR 2c-4, epic #2180)
 *
 * ELI5
 * ----
 * The privacy page is a written promise. The buttons it points to must exist under the names it
 * uses, the choices it calls "off unless you turn them on" must really be off, and it must stay in
 * plain English (no table names, no file names, no code words). This guard reads the page, the
 * Settings page and the one settings registry and checks those match, so renaming a button or
 * changing a default fails here instead of leaving the page quietly wrong (rule #35).
 *
 * Detailed (rule #34)
 *  1. BUTTON NAMES. The labels of the "Your data" card's buttons and the searches row are read from
 *     includes/pages/settings.php (not typed here) and must each appear, word for word, in the
 *     privacy page, and the page must say where to find them (Settings, Your data).
 *  2. DEFAULTS. The registry says whether keeping recent searches in the account is off by default
 *     and how many are kept; the page must say "off" and the same number.
 *  3. NOTHING "PLANNED". The page must not call web deletion or export planned or future.
 *  4. PLAIN ENGLISH. No internal names: table names (`tbl...`), action names, file names, storage
 *     words, or the registry's own ids. (Cookie names the page has always shown to people are allowed.)
 *  5. THE DATE. A "Last updated: D Month YYYY" line is present and not in the future.
 *  6. THE ONE PLACE EACH PROMISE IS KEPT. Export and delete are real: the api.php cases exist and
 *     the web module that calls them exists. Sign-out clearing is real: the clearing function exists.
 *
 * Mutation proofs are in the 2c-4 commit: a button renamed in settings.php, the word "planned" put
 * back, a table name pasted into the page, and the default flipped each turn this red.
 *
 *   php tests/php/test-privacy-page-promises.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/profile_registry.php';
require_once $web . '/includes/password_reset_admin.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

$pagePath     = getenv('IHYMNS_PRIVACY_GUARD_PAGE') ?: $web . '/includes/pages/privacy.php';
$settingsPath = getenv('IHYMNS_PRIVACY_GUARD_SETTINGS') ?: $web . '/includes/pages/settings.php';
$page     = (string)file_get_contents($pagePath);
$settings = (string)file_get_contents($settingsPath);
/* The words a reader sees: tags removed, entities decoded, spaces folded. */
$text = trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)preg_replace('/<\?=.*?\?>/s', 'iHymns', $page)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

echo "1. the buttons the page points to\n";
$labels = [];
if (preg_match('/id="account-export-btn".*?<\/i>\s*(.*?)\s*<\/button>/s', $settings, $m)) { $labels['download'] = trim($m[1]); }
if (preg_match('/id="account-delete-open".*?<\/i>\s*(.*?)\s*<\/button>/s', $settings, $m)) { $labels['delete'] = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{2026}."); }
if (preg_match('/<strong>(Keep my recent searches in my account)<\/strong>/', $settings, $m)) { $labels['searches'] = $m[1]; }
chk('the three labels were found in settings.php', count($labels) === 3, json_encode($labels));
foreach ($labels as $name => $label) {
    chk("the privacy page uses the $name label \"$label\" word for word", $label !== '' && stripos($text, $label) !== false);
}
chk('the page says where to find the data tools (Settings, Your data)', preg_match('/Settings\s*>\s*Your data/', $text) === 1);
$cardTitle = preg_match('/id="settings-account-data-card".*?<\/i>\s*(Your data)\s*<\/h[23]>/s', $settings, $m) ? $m[1] : '';
chk('"Your data" is really the title of that Settings card', $cardTitle === 'Your data');

echo "2. defaults and numbers\n";
$reg = profileRegistry();
$opt = $reg['privacy.syncSearchHistory'] ?? null;
$list = $reg['history.searches'] ?? null;
chk('the registry says recent-search syncing is OFF by default', $opt !== null && $opt['default'] === false);
chk('the page says it is off unless the person turns it on', stripos($text, 'off unless you turn on') !== false);
chk('the page names the same number of searches the registry keeps (' . ($list['maxItems'] ?? '?') . ')', $list !== null && stripos($text, 'last ' . $list['maxItems'] . ' searches') !== false);

echo "3. nothing real is called planned\n";
chk('the page does not call web deletion or export "planned" or "coming"', preg_match('/\b(planned|coming soon|will be added|in future)\b/i', $text) === 0);
chk('the page says deletion is possible on the website', preg_match('/on the\s+website.*Delete my account/i', $text) === 1);

echo "4. plain English, no internals\n";
/* Only names that can only be internals. Words the page has always used for people (API key, hash, JSON) are not banned: a guard that fails on correct text gets weakened. */
$banned = '/\btbl[A-Z]\w*|profile_sync|account_export|account_delete|\baction=|localStorage|sessionStorage|IndexedDB|\.php\b|\bSELECT\b|\bUserId\b|ihymns_(?!auth\b|prefs\b|sync\b)\w+|\bflushNow|\bclearPersonalData/';
preg_match_all($banned, $text, $bad);
chk('no table, action, file or storage names in the page text', $bad[0] === [], implode(', ', array_unique($bad[0])));

echo "5. the date\n";
$dateOk = preg_match('/Last updated: (\d{1,2}) (January|February|March|April|May|June|July|August|September|October|November|December) (\d{4})/', $text, $dm) === 1;
chk('there is a "Last updated" line', $dateOk);
if ($dateOk) { chk('...and it is not in the future', strtotime($dm[1] . ' ' . $dm[2] . ' ' . $dm[3] . ' UTC') <= time() + 86400, $dm[0]); }

echo "6. the promises are real\n";
$api = (string)file_get_contents($web . '/api.php');
chk("api.php has the export and delete cases the page talks about", strpos($api, "case 'account_export'") !== false && strpos($api, "case 'account_delete'") !== false);
$mod = (string)file_get_contents($web . '/js/modules/account-data.js');
chk('the web module that calls them exists and calls both', strpos($mod, 'account_export') !== false && strpos($mod, 'account_delete') !== false);
$own = (string)file_get_contents($web . '/js/modules/account-data-owner.js');
chk('the sign-out clearing the page describes exists', strpos($own, 'export function clearPersonalDataAtSignOut') !== false);
$ua = (string)file_get_contents($web . '/js/modules/user-auth.js');
/* PR 2c review: "somewhere in the file" is not enough (it was also called from the account-deleted path). The call must sit
   inside the sign-out itself: logout() and the _logoutOnce() it hands over to. */
$jsBody = static function (string $src, string $name): string {
    if (preg_match('/^\s*(?:async\s+)?' . preg_quote($name, '/') . '\s*\([^)]*\)\s*\{/m', $src, $mm, PREG_OFFSET_CAPTURE) !== 1) { return ''; }
    $o = $mm[0][1] + strlen($mm[0][0]) - 1; $depth = 0; $n = strlen($src);
    for ($i = $o; $i < $n; $i++) { if ($src[$i] === '{') { $depth++; } elseif ($src[$i] === '}') { $depth--; if ($depth === 0) { return substr($src, $o, $i - $o + 1); } } }
    return '';
};
$strip = static fn(string $js): string => (string)preg_replace(['#/\*.*?\*/#s', '#(?<![:\'"`])//[^\n]*#'], '', $js);
$logout = $strip($jsBody($ua, 'logout')) . $strip($jsBody($ua, '_logoutOnce'));
chk('...and sign-out really uses it: the clearing is called inside logout() / _logoutOnce(), not just somewhere in the file', $logout !== '' && strpos($logout, 'clearPersonalDataAtSignOut(localStorage)') !== false);
chk('...and the same sign-out deletes the set-aside copy', strpos($logout, 'removeStash(localStorage') !== false);

echo "7. the promises are worded so they stay true everywhere\n";
/* PR 2c review: three sentences were true only in some places (the typed word in the app, sign-out clearing on every site, "anything you save is kept" even while saving is paused). */
chk('the page does not say the iPhone/iPad/Apple TV app asks you to type DELETE (the app has no such step)',
    stripos($text, 'and type DELETE') === false && preg_match('/on the website you also type the word DELETE/i', $text) === 1);
$swift = (string)file_get_contents($repo . '/appApple/Packages/iHymnsKit/Sources/IHFeatures/AccountDeleteView.swift');
chk('...and the app\'s delete screen really has no typed-word step (if it gains one, this wording can change)', $swift !== '' && preg_match('/TextField\(\s*"[^"]*(DELETE|confirm)/i', $swift) === 0);
chk('the sign-out clearing is described as applying once saving to your account is switched on for the site (not on every site)', preg_match('/switched on for the site you are using, signing out on purpose also clears/i', $text) === 1 && stripos($text, 'leaves your lists in the browser, as it always did') !== false);
chk('"anything you save is kept in that one account" carries the paused-site exception', preg_match('/anything you save while signed in on one is kept in that one account\. \(If saving to accounts has been paused/i', $text) === 1);
chk('the page says a set-aside copy is deleted when you sign out on purpose', stripos($text, 'that set-aside copy is deleted as well') !== false);
$set = (string)file_get_contents($settingsPath);
chk('the Settings page comment does not claim the server re-checks the typed word for everybody', stripos($set, 're-checks both') === false && stripos($set, 'The typed word is checked HERE') !== false);
$yaml = (string)file_get_contents($web . '/api-docs.yaml');
chk('the OpenAPI limits sentence says the limits are per table', preg_match('/Limits, per table: at most 10,000 rows.*?and 32 MiB in all for the file/s', $yaml) === 1);

echo "8. the signed-in devices paragraph (PR 3, H7)\n";
/* Each sentence below is tied to the thing that makes it true. A reworded button, a changed lifetime or a switch that is no longer
   off by default fails here instead of leaving the page quietly wrong. */
require_once $web . '/includes/api_tokens.php';
require_once $web . '/includes/device_signin_gate.php';
require_once $repo . '/tests/php/lib/php_source_units.php';
$devJs = (string)file_get_contents($web . '/js/modules/devices.js');
$btn = [];
foreach (['SIGN_OUT_EVERYWHERE_LABEL', 'TURN_OFF_AUTO_SIGN_IN_LABEL'] as $const) {
    if (preg_match("/export const $const = '([^']+)';/", $devJs, $cm)) { $btn[$const] = $cm[1]; }
}
chk('both button words were found in devices.js', count($btn) === 2, json_encode($btn));
foreach ($btn as $const => $label) {
    chk("the privacy page uses the button word \"$label\" ($const) word for word", stripos($text, $label) !== false);
    chk("...and the Settings page really has a button with that word", preg_match('/<button[^>]*>\s*(?:<i[^>]*><\/i>\s*)?' . preg_quote($label, '/') . '\s*<\/button>/', $settings) === 1);
}
$devTitle = preg_match('/id="settings-devices-card".*?<\/i>\s*(Signed-in devices)\s*<\/h[23]>/s', $settings, $dt) ? $dt[1] : '';
chk('"Signed-in devices" is really the title of the Settings card the page sends people to, and the page says it', $devTitle === 'Signed-in devices' && stripos($text, 'under ' . $devTitle) !== false);
$days = (int)(API_TOKEN_LIFETIME_SECONDS / 86400);
chk("the page says a device's sign-in ends after $days days unused, the real lifetime", preg_match('/after ' . $days . ' days without being used/', $text) === 1);
chk('...and the lifetime is also the figure the page says for an unused key (' . ACCOUNT_ENROL_KEY_LIFETIME_DAYS . ' days from last use)', preg_match('/lasts ' . ACCOUNT_ENROL_KEY_LIFETIME_DAYS . ' days from the last time it was used/', $text) === 1);
chk('the page says this is "switched on for the site" and the switch really is off unless an admin ticks a channel', stripos($text, 'Once this is switched on for the site') !== false && DEVICE_SIGNIN_DEFAULT === 'none');
$authSrc = (string)file_get_contents($web . '/manage/includes/auth.php');
$units = phpSourceUnits($authSrc);
foreach (['resetPassword', 'changeUserPassword', 'setUserActive'] as $fn) {
    chk("the page says the key ends when the password is changed, reset or the account switched off: $fn() goes through the one door", isset($units[$fn]) && str_contains($units[$fn]['code'], 'apiTokenRevokeAllForUser('));
}
$apiTokensSrc = (string)file_get_contents($web . '/includes/api_tokens.php');
$doorU = phpSourceUnits($apiTokensSrc)['apiTokenRevokeAllForUser']['code'] ?? '';
chk('...and the one door cancels the automatic sign-in keys', str_contains($doorU, 'accountEnrolKeyRevokeAll('));
$ds = (string)file_get_contents($web . '/includes/device_signin.php');
chk('the page says a signed-out or run-out device does not sign itself back in: redeem checks for an ended sign-in', str_contains($ds, 'apiTokenInstallSignInEnded('));
chk('the page says the key can only give a device a sign-in of its own: a key is never accepted as a bearer sign-in (the key core is not named by the readers)', !str_contains($apiTokensSrc, 'tblAccountEnrolKeys'));

/* PR 3a security review (findings 3 and 4): the page now promises that signing out ONE device cancels the key. Tie that sentence to the code. */
$flat = static fn(string $t): string => (string)preg_replace('/\s+/', ' ', strip_tags($t));
$textFlat = $flat($text);
chk('the page says signing out any one device ends the key, and that the other devices stay signed in',
    stripos($textFlat, 'Signing out any one of your devices') !== false && stripos($textFlat, 'The devices you did not sign out stay signed in') !== false);
chk('the page says whoever holds a live key could get a sign-in for the account, and that Turn off / Sign out everywhere end it',
    stripos($textFlat, 'Whoever holds a live key could get a sign-in for your account') !== false && stripos($textFlat, 'can end it with Turn off') !== false && stripos($textFlat, 'Signing out any one of your devices, signing out everywhere') !== false);
$signOutDoor = phpSourceUnits($apiTokensSrc)['apiTokenSignOutHashes']['code'] ?? '';
chk('...and that sentence is TRUE: ending a device\'s own sign-in (the one sign-out door) cancels the keys, for every route that signs one device out',
    str_contains($signOutDoor, 'accountEnrolKeyRevokeAll(') && str_contains($signOutDoor, '$endedDeviceSignIns > 0')
    && substr_count((string)file_get_contents($web . '/api.php'), 'apiTokenSignOutHashes(') >= 2);
$apiSrc2 = (string)file_get_contents($web . '/api.php');
chk('...and Turn off really calls the key revoke (auth_enrol_keys_revoke) and Sign out everywhere goes through the one revoke door',
    str_contains(substr($apiSrc2, (int)strpos($apiSrc2, "case 'auth_enrol_keys_revoke':"), 1500), 'deviceSigninKeysRevoke(')
    && str_contains((string)file_get_contents($web . '/includes/device_signin.php'), 'apiTokenRevokeAllForUser('));
chk('the Settings keys row and the sign-out question say the same thing (the key is cancelled; other devices stay signed in)',
    stripos((string)file_get_contents($web . '/includes/pages/settings.php'), 'Signing out any one of your devices cancels the current key') !== false
    && stripos($devJs, 'This also cancels the automatic sign-in key') !== false && stripos($devJs, 'Your other devices stay signed in') !== false);
$yamlFlat = (string)preg_replace('/\s+/', ' ', (string)file_get_contents($web . '/api-docs.yaml'));
chk('the OpenAPI says the same, on both single-device sign-out routes and on redeem', substr_count($yamlFlat, 'automatic sign-in keys are cancelled too') >= 2
    && stripos($yamlFlat, 'Whoever holds a LIVE key could get a sign-in for the account') !== false);

echo "9. the picture paragraph (accounts plan W11)\n";
/* Each sentence is tied to what makes it true. Words come from the code, not from this file (rule #34). */
require_once $web . '/includes/avatar.php';
require_once $web . '/includes/account_export.php';
$settingsFlat = (string)preg_replace('/\s+/', ' ', $settings);
$svc = userAvatarServices();
foreach ($svc as $key => $def) {
    if ($def['external']) {
        chk("the page names the outside service \"{$def['label']}\" (every service in the one list must be named; a new one fails here)", stripos($text, preg_replace('/\s+pattern$/i', '', $def['label'])) !== false);
    }
}
chk('the page says the upload choice by the label the list gives it ("' . $svc['upload']['label'] . '")', stripos($text, $svc['upload']['label']) !== false);
chk('...and Settings has a button with the removal words the page uses ("Remove my photo")', stripos($text, 'Remove my photo') !== false && preg_match('/id="avatar-photo-remove">\s*Remove my photo\s*</', $settings) === 1);
chk('...and Settings has a section called "Picture" for the choice, as the page says', preg_match('/<h3 class="h6 mb-1">Picture<\/h3>/', $settings) === 1 && preg_match('/Settings\s*>\s*Account.{0,40}Picture/', $text) === 1);
chk('the page says 5 MB: the real limit is ' . (USER_AVATAR_PHOTO_MAX_BYTES / 1048576) . ' MB', USER_AVATAR_PHOTO_MAX_BYTES === 5 * 1048576 && preg_match('/up to\s+5 MB/', $text) === 1);
chk('the page says a 512 pixel square: the real size is ' . USER_AVATAR_PHOTO_SIZE, USER_AVATAR_PHOTO_SIZE === 512 && preg_match('/512 pixel square/', $text) === 1);
chk('the page says JPEG, PNG or WebP: the server really sniffs exactly those three and never SVG', preg_match('/JPEG, PNG or WebP/', $text) === 1
    && str_contains((string)file_get_contents($web . '/includes/avatar.php'), 'IMAGETYPE_JPEG') && str_contains((string)file_get_contents($web . '/includes/avatar.php'), 'IMAGETYPE_PNG') && str_contains((string)file_get_contents($web . '/includes/avatar.php'), 'IMAGETYPE_WEBP')
    && stripos((string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($web . '/includes/avatar.php')), 'image/svg') === false);
chk('the page says that with no choice you get initials and nothing is sent: a person with no choice resolves to initials with no address',
    userAvatarEffectiveService(null) === 'initials' && userAvatarResolve(['username' => 'a', 'display_name' => 'A B', 'email' => 'a@example.org', 'avatar_service' => null], null)['url'] === null
    && stripos($text, 'you get your initials') !== false);
$schemaSrc = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
chk('the page says the photo is erased with the account: the photo table is tied to the account with ON DELETE CASCADE',
    preg_match('/CREATE TABLE IF NOT EXISTS tblUserAvatars \(.*?fk_UserAvatars_User\s+FOREIGN KEY \(UserId\) REFERENCES tblUsers\(Id\) ON DELETE CASCADE/s', $schemaSrc) === 1
    && stripos($text, 'Your photo is erased when your account is deleted') !== false);
chk('the page says an administrator must write down why and it is logged: the shared removal refuses an empty reason and logs',
    str_contains((string)file_get_contents($web . '/includes/user_avatar_admin.php'), "'reason_required'") && str_contains((string)file_get_contents($web . '/includes/user_avatar_admin.php'), "logActivity('admin.avatar.remove'")
    && stripos($text, 'must write down why') !== false);
chk('the page says the photo IS in the data download: the export carries the owner\'s photo column (and only reached by the owner column)', accountExportBinaryFor('tblUserAvatars', 'UserId') === ['ImageData'] && accountExportBinaryFor('tblUserAvatars', 'RemovedBy') === []
    && stripos($text, 'photo is included in the data download') !== false && stripos($text, 'not included in the data download') === false);
chk('...and says a removed photo is listed as removed without the picture: the removed row keeps no bytes (ImageData NULL once removed)', stripos($text, 'listed there as removed, without the picture') !== false
    && preg_match('/ImageData\s+MEDIUMBLOB\s+NULL/i', $schemaSrc) === 1);
chk('the page says the address holds no account number: the picture address is built from a random id only', preg_match('#^/avatar\?id=[a-f0-9]{32}$#', userAvatarPhotoUrl(bin2hex(random_bytes(16)))) === 1);

echo "10. the reports paragraph (accounts plan W12 follow-up)\n";
/* Each sentence is tied to what makes it true. Numbers and words come from the code, not from this file (rule #34). */
require_once $web . '/includes/public_profile_report.php';
$cleanupSrc = (string)file_get_contents($repo . '/appWeb/.sql/cleanup.php');
chk('the page says a handled report is deleted ' . PUBLIC_PROFILE_REPORT_KEEP_DAYS . ' days after it was handled: that is the real constant', preg_match('/deleted\s+' . PUBLIC_PROFILE_REPORT_KEEP_DAYS . ' days after an administrator marks it handled/', $text) === 1);
chk('...and the nightly clean-up really deletes handled reports at that age, and leaves unhandled ones alone',
    preg_match('/\$reportKeepDays\s*=\s*' . PUBLIC_PROFILE_REPORT_KEEP_DAYS . '\s*;/', $cleanupSrc) === 1
    && str_contains($cleanupSrc, 'DELETE FROM tblPublicProfileReports WHERE HandledAt IS NOT NULL AND HandledAt < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)')
    && stripos($text, 'a report nobody has handled yet is kept until somebody does') !== false);
chk('the page says the report is never in the reported person\'s download: the table is excluded with a written reason',
    isset(accountExportExcludedTables()['tblpublicprofilereports']) && stripos(accountExportExcludedTables()['tblpublicprofilereports'], 'never put in anyone') !== false
    && stripos($text, 'never put in their data download') !== false);
$lifeSrc = (string)file_get_contents($web . '/includes/account_lifecycle.php');
chk('the page says a reply address is removed when the reporter\'s account is deleted: erasure blanks ReplyEmail', str_contains($lifeSrc, 'UPDATE tblPublicProfileReports SET ReplyEmail = NULL WHERE ReporterUserId = ?') && stripos($text, 'the email address on any report you sent is removed') !== false);
chk('the page says the email is never required: the check accepts a report with none', publicProfileReportCheck(['reason' => 'spam'])['ok'] === true && stripos($text, 'it is never required') !== false);
chk('the page says the page owner is not told: the public page and the profile core never read the reports table',
    !str_contains((string)file_get_contents($web . '/includes/pages/profile.php'), 'tblPublicProfileReports') && !str_contains((string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($web . '/includes/public_profile.php')), 'tblPublicProfileReports')
    && stripos($text, 'the person who owns the page is not told') !== false);
chk('the page says there are limits on how many reports arrive: both limits are real constants',
    PUBLIC_PROFILE_REPORT_PER_CLIENT_PER_HOUR > 0 && PUBLIC_PROFILE_REPORT_PER_PAGE_PER_DAY > 0 && stripos($text, 'we limit how many reports one connection and one page can receive') !== false);
chk('the page says an administrator sees the reporter\'s username when signed in: the admin list returns it', str_contains((string)file_get_contents($web . '/includes/public_profile_report.php'), 'rep.Username AS ReporterName') && stripos($text, 'administrators can see as your username') !== false);
chk('the page names the "Report this page" link that the profile page really shows', stripos($text, 'Report this page') !== false && str_contains((string)file_get_contents($web . '/includes/pages/profile.php'), '>Report this page</summary>'));

echo "\n10. the helping-you-back-in paragraph (#2300 W3)\n";
$rhJs = (string)file_get_contents($web . '/js/modules/reset-help.js');
chk('the page says you are asked once for each church: a church is remembered by its id before the question is shown, and a church already asked is skipped',
    stripos($text, 'You are asked once for each church') !== false
    && preg_match('/markAsked\(storage, church\.org_id\).*?const id = await ask\(/s', $rhJs) === 1 && str_contains($rhJs, 'asked.includes(c.org_id)'));
chk('...and the page names the place the answer can be changed: the Security and devices section and the Who can help me back in card both exist in Settings',
    stripos($text, 'in Security and devices, under Who can help me back in') !== false
    && str_contains($settings, 'Security and devices') && str_contains($settings, '>Who can help me back in</h3>'));
chk('the page says the administrator proves who they are again, and the link works once for one hour: the real constants', RESET_HELP_LINK_SECONDS === 3600 && stripos($text, 'works once, for one hour') !== false);

echo "\n11. deleting in 30 days (#2300)\n";
require_once $web . '/includes/account_deletion.php';
chk('the page says 30 days and a reminder 3 days before: the real constants', ACCOUNT_DELETION_DAYS === 30 && ACCOUNT_DELETION_REMINDER_DAYS === 3 && stripos($text, 'kept for 30 days') !== false && stripos($text, 'a reminder 3 days before') !== false);
chk('the page says signing in again cancels it, and the deletion happens on or shortly after the date', stripos($text, 'Signing in again before the date cancels the deletion') !== false && stripos($text, 'on or shortly after the date') !== false);
chk('the page says a person with no email gets no reminder', stripos($text, 'if we do not, we cannot remind you') !== false);
chk('the page names the two choices exactly as Settings does', stripos($text, 'Delete in 30 days') !== false && stripos($text, 'Delete now') !== false && str_contains($settings, '<strong>Delete in 30 days</strong>') && str_contains($settings, '<strong>Delete now</strong>'));
chk('the page says "Delete now" waits 7 days after a change: the real hold', ACCOUNT_DELETION_HOLD_DAYS === 7 && RESET_HELP_MARKER_DAYS === 7 && stripos($text, '7 days after your password was reset or your email address was changed') !== false);

chk('the page says display settings stay on the device at sign-out and are replaced by the next person\'s own settings, and the app has that take-over', stripos(str_replace("\u{2019}", "'", $text), 'Your display settings stay on the device when you sign out. Where your settings are kept in your account, they are replaced by the next person\'s own settings when someone else signs in.') !== false && str_contains((string)file_get_contents($repo . '/appApple/Packages/iHymnsKit/Sources/IHFeatures/ProfileSyncCoordinator.swift'), 'func takeOver(userId:'));

echo "\n13. how long the request log is kept (#2522, D-215, D-219)\n";
require_once $web . '/includes/activity_log_keep.php';
$keepText = static fn(array $over): string => activityLogKeepPrivacyText($over + activityLogKeepParse(null) + ['pending' => false]);
chk('the page prints the sentences worked out from the live setting', str_contains($page, '$keepSetting = activityLogKeepRead(getDbMysqli());') && str_contains($page, '$keepSentences = activityLogKeepPrivacyText($keepSetting);') && str_contains($page, 'htmlspecialchars($keepSentences,'));
chk('not chosen, for ever or damaged: kept until we choose, and no number', !array_filter(['never', 'forever', 'damaged'], static fn(string $st): bool => stripos($keepText(['state' => $st]), 'until we choose a period') === false || preg_match('/\d/', $keepText(['state' => $st])) === 1));
chk('a period: removed after that many days, with the only-copy exception', stripos($keepText(['state' => 'period', 'days' => 365]), 'removed after 365 days') !== false && stripos($keepText(['state' => 'period', 'days' => 365]), 'only copy of information about a song or songbook are kept longer') !== false);
chk('a waiting period says removal has not started', stripos($keepText(['state' => 'period', 'days' => 90, 'pending' => true]), 'after a 24-hour wait') !== false && ACTIVITY_LOG_KEEP_WAIT_SECONDS === 86400);
chk('unreadable or no database: says it could not be shown, never a guess', activityLogKeepPrivacyText(null) === $keepText(['state' => 'unreadable']) && stripos($keepText(['state' => 'unreadable']), 'could not show') !== false && stripos($keepText(['state' => 'unreadable']), 'choose') === false);
chk('nothing can be removed: the page does not say lines are removed', !array_filter(['restore', 'no_record_table'], static function (string $why) use ($keepText): bool {
    $t = $keepText(['state' => 'period', 'days' => 365, 'blocked' => $why]);
    return stripos($t, 'nothing is being removed') === false || stripos($t, 'are removed after') !== false;
}));
chk('the page asks whether anything can be removed', str_contains($page, 'activityLogKeepBlocked('));
chk('section 2.3 does not say older details stay as written whatever happens to the line', stripos($text, 'still kept as they were written') === false);
chk('the view-link sentence says how long', stripos($text, 'share being withdrawn, for as long as those lines are kept') !== false);
chk('every state mentions backups', stripos($keepText(['state' => 'never']), 'Backups hold older lines') !== false && stripos($keepText(['state' => 'period', 'days' => 90]), 'Backups hold older lines') !== false);
chk('the page no longer says audit entries are kept for accountability', stripos($text, 'kept for accountability') === false);

echo "\n12. the request log and its clean-up (#2401, D-116, D-117)\n";
require_once $web . '/includes/activity_log.php';
require_once $web . '/includes/activity_log_retention.php';
chk('the page says typed search words and other free text in a web address are not stored: the real scrubber removes them', stripos($text, 'words you type into search, and other free text in a web address, are not stored there') !== false && activityLogScrubQuery('page=search&q=amazing+grace') === 'page=search&q=[removed]');
$alSrc = (string)file_get_contents($web . '/includes/activity_log.php');
$apiSrc = (string)file_get_contents($web . '/api.php');
chk('the page says the browser description is kept for every visit: the real write stores it with no sign-in test', stripos($text, "browser\u{2019}s description for every visit, signed in or not") !== false && str_contains($alSrc, "'UserAgent'   => mb_strcut(mb_scrub((string)(\$_SERVER['HTTP_USER_AGENT'] ?? ''), 'UTF-8'), 0, 500, 'UTF-8'),") && str_contains($alSrc, "'UserAgent', 'RequestId'"));
chk('the page says the secret part of a set-list EDIT link is not stored: the real scrubbers hide it', stripos($text, 'secret part of a set-list edit link') !== false && activityLogScrubPath('/setlist/shared/' . str_repeat('A', 43)) === '/setlist/shared/[token]' && str_starts_with(activityLogScrubEntityId(str_repeat('A', 43), 'setlist'), 'h:') && str_contains($apiSrc, "'share_id'   => activityLogScrubEntityId(\$tokShareId, 'setlist')"));
chk('the page says the short VIEW-link id is kept on share create and withdraw lines: the real code keeps an 8-character id there, while an edit token is hashed', stripos($text, 'short id of a view link is kept on the lines that record a list being shared or the share being withdrawn') !== false && activityLogScrubEntityId('a1b2c3d4', 'setlist') === 'a1b2c3d4' && str_contains($apiSrc, "\$shareId = (\$shareScope === 'edit')") && str_contains($apiSrc, "bin2hex(random_bytes(4))") && str_contains($apiSrc, "logActivity('setlist.share_revoke', 'setlist', \$rvShareId"));
chk('the page says each line records the country worked out from the address: the real write stores Country', stripos($text, 'country worked out from the network address') !== false && str_contains($alSrc, "array_push(\$cols, 'Environment', 'RequestPath', 'Referrer', 'Country');"));
chk('section 2.5 no longer says the country is "not stored individually": the analytics table has no country, and the request log does', stripos($text, 'not stored individually') === false && stripos($text, 'does keep a two-letter country code on each line') !== false && !preg_match('/CREATE TABLE IF NOT EXISTS tblAppAnalyticsEvents[^;]*Country/s', (string)file_get_contents($repo . '/appWeb/.sql/schema.sql')));
chk('the page lists typed words in other lines "for example", and each named kind is really written: password-reset lookup, email sign-in email, attempted username, church-member identifier, set-list name, song title', stripos($text, 'Some other log lines hold words you typed in a form, for example:') !== false
    && str_contains($apiSrc, "'lookup'         => \$input") && str_contains($apiSrc, "['mode' => 'code', 'email' => \$verifyEmail") && str_contains($apiSrc, "'attempted' => mb_substr(\$newUsername, 0, 100)") && str_contains($apiSrc, "'identifier' => mb_substr(\$identifier, 0, 255)")
    && str_contains($apiSrc, "'name'             => \$setlistName,") && str_contains($apiSrc, "logActivity('song.request_submit', 'song_request', (string)\$trackingId, [\n                    'title'")
    && str_contains((string)file_get_contents($web . '/manage/includes/auth.php'), "logActivity('auth.login', 'user', \$normalised,"));
$retSrc = (string)file_get_contents($web . '/includes/activity_log_retention.php');
chk('the page says the clean-up removes the account number, the browser description on account-linked lines, and names or emails on person lines (also with no account): the code selects on all old rows and blanks only linked browser descriptions', stripos($text, 'any name, email or typed text kept on a line that is about a person (including a failed sign-in') !== false && str_contains($retSrc, "`UserAgent` = CASE WHEN `UserId` IS NOT NULL THEN '' ELSE `UserAgent` END") && str_contains($retSrc, "(`EntityType` = 'user' AND `EntityId` <> '')") && str_contains($retSrc, "'display_name'"));
chk('the page says what the clean-up leaves: the browser description on lines with no account, and typed titles or set-list names on lines with no name or email: the code has no rule for them', stripos($text, "The browser\u{2019}s description on lines that are not linked to an account, and typed titles or set-list names on lines that hold no name or email, are not covered by this clean-up") !== false && !str_contains($retSrc, "'title'") && !str_contains($retSrc, "'$.name'"));
chk('the page says the edit-link secret is also removed from older lines of any age: the clean-up has a set-list secret pass with no age limit', stripos($text, 'The secret part of an edit link is also removed from older lines of any age') !== false && str_contains($retSrc, "\$summary['tokenRows'] = _activityLogRetentionSetlistPass(\$db, \$apply, \$batch,") && !str_contains(substr($retSrc, (int)strpos($retSrc, 'function _activityLogRetentionSetlistPass'), 4500), 'CreatedAt'));
$errTok = str_repeat('A', 43);
$errRes = activityLogRetentionScrubErrorReportDetails(json_encode(['message' => 'x /setlist/shared/' . $errTok, 'stack' => ['at f (/setlist/shared/' . $errTok . ')']]));
chk('the edit-link promise for lines of any age also covers old browser-error reports: the clean-up has a pass for client.jserror lines and it really removes the secret from message and stack', str_contains($retSrc, "`Action` = 'client.jserror'") && $errRes !== null && !str_contains($errRes[0], $errTok) && substr_count($errRes[0], '[token]') === 2);
chk('the page says the page you came from is reduced to its site and page: the real Referer scrubber does that', stripos($text, 'reduced to its site and page, with nothing after a question mark') !== false && activityLogScrubReferrer('https://example.org/a?q=hello#x') === 'https://example.org/a');
chk('the page says 90 days: the real default', stripos($text, 'after 90 days') !== false && ACTIVITY_LOG_RETENTION_DEFAULT_DAYS === 90);
chk('the page says the UK and the EU/EEA are shortened: the default list holds the UK and a sample of the EU/EEA, and unknown countries count', stripos($text, 'the UK and the EU/EEA, or whose country we cannot work out') !== false && in_array('GB', ACTIVITY_LOG_RETENTION_DEFAULT_REGIONS, true) && in_array('DE', ACTIVITY_LOG_RETENTION_DEFAULT_REGIONS, true) && in_array('NO', ACTIVITY_LOG_RETENTION_DEFAULT_REGIONS, true) && str_contains((string)file_get_contents($web . '/includes/activity_log_retention.php'), "`Country` IS NULL OR `Country` = ''"));
chk('the page says the last part is dropped: the real shortening', stripos($text, 'its last part dropped') !== false && activityLogShortenIp('203.0.113.77') === '203.0.113.0');
chk('the page says the reason for each change is recorded: a real run writes a line per kind and refuses without the record table', stripos($text, 'with the reason for each change recorded') !== false && str_contains((string)file_get_contents($web . '/includes/activity_log_retention.php'), 'activityLogRetentionRecord(') && str_contains((string)file_get_contents($web . '/includes/activity_log_retention.php'), "if (\$apply && !\$ready)"));
/* The page says the tool is NOT switched on. That stays true only while nothing schedules or calls a real run:
   derive every caller from the tree. */
$callers = [];
$itr = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($itr as $fi) {
    $pp = $fi->getPathname();
    if (!$fi->isFile() || !preg_match('/\.php$/', $pp) || str_contains($pp, '/lib/')) { continue; }
    if (preg_match('/activityLogRetentionRun\(\s*\$[A-Za-z]+\s*,(?!\s*false\s*\))/', (string)file_get_contents($pp)) === 1) { $callers[] = substr($pp, strlen($repo) + 1); }
}
sort($callers);
chk('the page says the clean-up is not switched on: only the command-line job can start a real run, and nothing schedules it', stripos($text, 'has not been switched on yet') !== false
    && $callers === ['appWeb/.sql/activity-log-retention.php']
    && !str_contains((string)file_get_contents($repo . '/appWeb/.sql/cleanup.php'), 'activityLogRetentionRun'), implode(', ', $callers));
chk('the page no longer says the address is "not logged" under Do Not Track, and no longer says it is used only "transiently"', stripos($text, 'is anonymised') === false && stripos($text, 'used transiently') === false);

/* #2406: the Do Not Track section must not say nothing identifying is collected. The request log takes no notice of the
   signal, and it keeps things that can identify a person. */
$alCode = (string)preg_replace('~/\*.*?\*/|(?<![:\'"])//[^\n]*~s', '', $alSrc);
chk('the page no longer says no personally identifiable information is collected (#2406)', stripos($text, 'personally identifiable information is collected') === false);
chk('the Do Not Track section says the signal does not make a visit anonymous to us, and lists what the request log still records', stripos($text, 'Do Not Track does not make your visit anonymous to us') !== false
    && stripos($text, "our request log (section 2.3) still records your network address, your browser\u{2019}s description, the page and the country, and your account number when you are signed in") !== false
    && stripos($text, 'can identify you') !== false);
chk('that is true: the request log takes no notice of Do Not Track, and writes the account number, address, browser description, page and country', !str_contains($alCode, 'USER_DNT') && !str_contains($alCode, 'HTTP_DNT')
    && str_contains($alCode, "['UserId', 'Action', 'EntityType', 'EntityId', 'Result', 'Details', 'IpAddress']") && str_contains($alCode, "'RequestPath', 'Referrer', 'Country'") && str_contains($alCode, "'UserAgent', 'RequestId'"));

echo "10. the testers and screenshot-exception paragraph (#2418)\n";
/* Each sentence is tied to what makes it true: the columns the schema really stores, the way the exception ends, and the
   rule that an app is told only a time (never a group or a reason). */
$schemaSql = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
chk('the page has the "Testers and team members" paragraph', stripos($text, 'Testers and team members.') !== false);
$memTable = preg_match('/CREATE TABLE IF NOT EXISTS tblUserGroupMemberships \((.*?)\)\s*ENGINE/s', $schemaSql, $mm) ? $mm[1] : '';
chk('"who added you, when, and any end date" is really stored for a group membership (AddedBy, AddedAt, EndsAt)', $memTable !== '' && str_contains($memTable, 'AddedBy') && str_contains($memTable, 'AddedAt') && str_contains($memTable, 'EndsAt'));
$capTable = preg_match('/CREATE TABLE IF NOT EXISTS tblCaptureExceptions \((.*?)\)\s*ENGINE/s', $schemaSql, $cm2) ? $cm2[1] : '';
chk('"the end date, the site, who allowed it, when, and a short reason" is really stored for a direct exception', $capTable !== '' && preg_match('/EndsAt\\s+DATETIME\\s+NOT NULL/', $capTable) === 1 && str_contains($capTable, 'Site') && str_contains($capTable, 'AddedBy') && str_contains($capTable, 'AddedAt') && str_contains($capTable, 'Reason'));
chk('...and the person\'s own record is removed with the account (the table is linked to the account and cascades)', str_contains($capTable, 'ON DELETE CASCADE'));
$capSrc = (string)file_get_contents($web . '/includes/capture_protection.php');
$statusSrc = (string)file_get_contents($web . '/api.php');
chk('"Our apps are told only until when" is true: app_status sends captureAllowedUntil and never a group name or a reason', str_contains($statusSrc, "captureStatusPayload['captureAllowedUntil']") && preg_match("/captureStatusPayload\['(?:captureGroup|captureReason|captureWhy)/", $statusSrc) !== 1);

chk('the page says an exception that runs out is kept, with its reason, until the account is erased, and one ended early is deleted',
    stripos($text, 'we keep the record, including the private reason, until your account is erased') !== false && stripos($text, 'ends it early we delete that record') !== false);
/* ...and the code does exactly that: the ONLY delete from the exceptions table is the admin's "end it" (captureExceptionRemove); nothing clears runs-out rows. */
$capCode = (string)preg_replace('~/\*.*?\*/~s', '', $capSrc);
preg_match_all('/function\s+(\w+)\s*\([^)]*\)[^{]*\{((?:(?!\nfunction\s).)*)/s', $capCode, $fm, PREG_SET_ORDER);
$deleters = [];
foreach ($fm as $f) { if (preg_match('/DELETE\s+FROM\s+`?tblCaptureExceptions/i', $f[2]) === 1) { $deleters[] = $f[1]; } }
chk('only captureExceptionRemove() deletes exception rows (so an ended-by-date row is kept, as the page says)', $deleters === ['captureExceptionRemove'], implode(', ', $deleters));
$cleanup = (string)file_get_contents($repo . '/appWeb/.sql/cleanup.php');
chk('no clean-up job deletes runs-out exception rows', stripos($cleanup, 'tblCaptureExceptions') === false);
chk('the page says the reason is private to administrators and the export leaves it out', stripos($text, 'a short reason that only administrators can see') !== false && isset(accountExportOmitColumns()['tblcaptureexceptions']['reason']));

echo "11. the downloads paragraph (#2416 W4, D-128 answers 4 and 5)\n";
/* The two switch names are read from the Settings page (not typed here) and must appear, word for word, in the privacy page;
   the registry must say both are OFF by default; and "nothing is sent yet" must stay true: no file that talks to Apple's push
   service may mention a download without asking offlineProgressPushAllowed() first. */
$offAlert = preg_match('/id="setting-offline-finish-alert".*?<strong>(.*?)<\/strong>/s', $settings, $m1) ? trim(html_entity_decode($m1[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
$offPush  = preg_match('/id="setting-offline-progress-push".*?<strong>(.*?)<\/strong>/s', $settings, $m2) ? trim(html_entity_decode($m2[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
chk('Settings has both download switches, with names', $offAlert !== '' && $offPush !== '', $offAlert . ' | ' . $offPush);
chk('the privacy page names the finish switch exactly as Settings does', $offAlert !== '' && str_contains($text, $offAlert));
chk('the privacy page names the Lock Screen card switch exactly as Settings does', $offPush !== '' && str_contains($text, $offPush));
$regA = profileRegistryEntry('offline', 'finishAlert'); $regP = profileRegistryEntry('offline', 'progressPush');
chk('both switches are OFF by default in the registry, and the page says both are off until turned on', $regA !== null && $regP !== null && $regA['default'] === false && $regP['default'] === false && stripos($text, 'Both are off until you turn them on') !== false);
chk('the page says where the switches are, and that place exists in Settings', stripos($text, 'Offline and this device') !== false && str_contains($settings, 'Offline and this device'));
chk('the page says a closed download carries on at the next visit, and no longer promises background downloading (D-138)', stripos($text, 'carries on from where it stopped the next time you open') !== false && stripos($text, 'keeps downloading after you leave') === false && stripos($text, 'Your browser does that work') === false);
chk('the page says nothing is sent yet for the card switch', stripos($text, 'turning it on only saves your choice') !== false);
$senders = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web . '/includes', FilesystemIterator::SKIP_DOTS)) as $fi) {
    $pp = $fi->getPathname();
    if (!$fi->isFile() || preg_match('~/(apns|fcm|web_push|live_activity_push)\.php$~', $pp) !== 1) { continue; }   /* the files that actually send pushes */
    $src = (string)preg_replace('~/\*.*?\*/|(?<![:\'"])//[^\n]*~s', '', (string)file_get_contents($pp));
    if (preg_match('/download|offline_|offlineProgress/i', $src) === 1 && !str_contains($src, 'offlineProgressPushAllowed(')) { $senders[] = substr($pp, strlen($repo) + 1); }
}
chk('no push code mentions downloads without first asking whether the person allowed it', $senders === [], implode(', ', $senders));

echo "12. address search sends no personal details (#2423)\n";
/* The page promises the address search is sent without a name or email; the code must keep that promise:
   _placesUserAgent() must never read the person (mutation-proven: put $user['email'] back and this goes red). */
$placesSrc = (string)file_get_contents($web . '/manage/places-api.php');
$uaBody = preg_match('/function _placesUserAgent\([^)]*\)[^{]*\{(.*?)\n\}/s', $placesSrc, $mu) ? $mu[1] : '';
$uaCode = (string)preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $uaBody);
chk('the page says the address search is sent without the person\'s name or email', stripos($text, 'without the person') !== false && stripos($text, 'Address search') !== false);
chk('_placesUserAgent() exists and never reads the person ($user, email, name)', $uaBody !== '' && !preg_match('/\$user\b|email|\bname\b|displayName|username/i', $uaCode), $uaCode);
chk('_placesUserAgent() returns the generic contact only', str_contains($uaCode, 'admin@ihymns.app'));


echo "13. the analytics consent wording (#2406)\n";
/* An analytics service that loads receives the person's network address (the privacy page says so, section 3), so neither the
   banner nor the Settings switch may say nothing personal is collected. */
$index = (string)file_get_contents($web . '/index.php');
$banner = preg_match('/<div id="analytics-consent-banner".*?<\/div>\s*<\/div>/s', $index, $bm) ? $bm[0] : '';
$toggle = preg_match('/data-settings-item="analytics-consent".*?<\/label>/s', $settings, $tm) ? $tm[0] : '';
$falseClaim = '/no personal (data|information) (is|are) (collected|shared)/i';
foreach (['the consent banner' => $banner, 'the Settings switch' => $toggle] as $where => $html) {
    chk("$where is there", $html !== '');
    chk("$where never says no personal data is collected", $html !== '' && preg_match($falseClaim, $html) !== 1);
    chk("$where says the service receives your network address", stripos($html, 'network address') !== false);
}
chk('the banner links to the privacy page', str_contains($banner, 'href="/privacy"'));
chk('the privacy page says the same about the network address', stripos($text, 'receives your network address') !== false);
$dntNote = preg_match('/DO NOT TRACK \(DNT\) DETECTION.*?\*\//s', (string)file_get_contents($web . '/includes/config.php'), $dm) ? $dm[0] : '';
chk('the DNT comment in config.php does not claim nothing identifying is logged', $dntNote !== '' && stripos($dntNote, 'No personally identifiable information is logged') === false && stripos($dntNote, 'network address') !== false);

echo "14. what analytics is promised not to receive (page sections 2.4, 2.5, 8, 9, 10)\n";
/* What the code really sends is checked by tests/test-analytics-privacy.js; these tie the words to it. */
chk('the page does not call analytics data anonymous or non-identifiable', !preg_match('/non-identifiable|aggregated and|anonymous usage|non-personal|anonymise any analytics/i', $text));
chk('the page says it is not anonymous', stripos($text, 'not anonymous') !== false);
chk('the page says Decline stops every service, Plausible included', stripos($text, 'no analytics service is loaded') !== false && !preg_match('/Plausible may still run|runs regardless/i', $text . $settings));
chk('the page says search words and favourites are not in analytics events', preg_match('/do not include[^.]*favourites[^.]*search/i', $text) === 1);
$jsAn = (string)preg_replace('~/\*.*?\*/~s', '', (string)file_get_contents($web . '/js/modules/analytics.js'));
chk('analytics.js does not pass the search words on, and has no favourite event', preg_match("/trackEvent\('search', 'search', undefined, resultCount\)/", $jsAn) === 1 && !preg_match('/favou?rite/i', (string)preg_replace('~//[^\n]*~', '', $jsAn)));
chk('the page does not list favourites as something analytics collects', !preg_match('/adding a favourite/i', $text));
chk('the page says that under Do Not Track services load without asking', stripos($text, 'With Do Not Track you are not asked') !== false && !preg_match('/if enabled and consented\) — (privacy-focused, cookieless|self-hosted|usage statistics|privacy-focused analytics)/i', $text));
chk('the Clarity promise (words hidden in the recording) is kept by <body data-clarity-mask>', preg_match('/<body [^>]*data-clarity-mask="true"/', $index) === 1);

echo "15. what the request log section promises (#2497)\n";
foreach (['avatar.php', 'org-logo.php', 'qr.php'] as $file) {
    chk("$file, a picture the page says is logged, starts the request recorder", str_contains((string)file_get_contents("$web/$file"), 'requestLogStart('));
}
$log = (string)file_get_contents($web . '/includes/activity_log.php');
chk('the page says repeat checks are counted per 10 minutes, the real slot', str_contains($text, 'for each 10 minutes') && str_contains($log, 'IHYMNS_COUNTED_SLOT_SECONDS = 600;'));
chk('lines really wait in a private file while the database is down', str_contains($text, 'wait in a private file') && is_file($web . '/includes/activity_log_pending.php'));
preg_match('/function activityLogOutbound\(([^)]*)\)/', (string)file_get_contents($web . '/includes/request_log_start.php'), $om);
chk('a call to another service is logged with no address, recipient or content to pass in', ($om[1] ?? '') === 'string $service, int $status, float $startedAt, bool $counted = false, ?bool $ok = null');
/* The older email line DOES hold something about the recipient, so the page must say so. */
$mail = (string)file_get_contents($web . '/includes/EmailService.php');
$mailLine = preg_match("/logActivity\(\s*'email\.send'.*?\);/s", $mail, $ml) ? $ml[0] : '';
chk('the email.send log line was found', $mailLine !== '');
chk('the page says an email line holds a scrambled fingerprint of the address, because the code writes one', !str_contains($mailLine, "'to_hash'") || stripos($text, 'scrambled fingerprint of the address') !== false);
chk('the page says it holds the email service\'s reference number, because the code writes one', !str_contains($mailLine, 'providerMessageId') || stripos($text, "service\u{2019}s reference number") !== false);
chk('the page says an email line also holds which service sent it, the kind of error and the answer\'s status code', !str_contains($mailLine, "'error_class'") || stripos($text, 'which email service, the kind of error and the number it answered with') !== false);
require_once $web . '/includes/activity_log_retention.php';
chk('the page says the 90-day clean-up leaves the fingerprint, because it is not among the keys removed', in_array('to_hash', ACTIVITY_LOG_RETENTION_DETAIL_KEYS, true) || stripos($text, 'scrambled fingerprint of the address on an email line is not removed') !== false);
chk('the email line writes the recipient only as that fingerprint', preg_match('/\$to\b/', str_replace("substr(hash('sha256', mb_strtolower(\$to)), 0, 12)", '', $mailLine)) === 0);
chk('the page does not say the request log is discarded while nothing deletes it', !preg_match('/then\s+discarded/i', $text));

exit($fail === 0 ? 0 : 1);
