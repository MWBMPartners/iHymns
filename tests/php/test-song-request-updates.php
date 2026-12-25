<?php

declare(strict_types=1);

/**
 * iHymns - song-request updates for the person who asked (#2300, plan phase W13)
 * ============================================================================
 *
 * ELI5
 * ----
 * Checks that a curator's PRIVATE staff notes can never reach the person who asked (in a
 * reply or an email), that the staff page and the API use the same one core and the same
 * permission, and that the person is told at most once per real change.
 *
 * Detailed (rule #34: lists come from the tree; each tree check was mutation-proven by
 * breaking the thing and watching it go red)
 *  1. PURE: the notify flag truth table, the status sentences, the permission gate refusing
 *     before it touches anything, and both email templates rendered with a poisoned extra
 *     variable (a staff note) that must not appear.
 *  2. TREE: the requester functions and the email templates never name the staff-notes
 *     column; the person's list case in api.php goes through the core; page and API both call
 *     the one update function; the gate is the permission (no typed role list in the core, the
 *     page or the two admin cases); every UPDATE that writes the status or the notes is in the
 *     core; both request forms (found from the tree: any JS that posts song_request_submit)
 *     use the shared tick module; both submit endpoints store the tick through the core.
 *  3. REAL DATABASE (IHYMNS_TEST_DSN; a SKIP is printed loudly, never a silent pass).
 *
 *   php tests/php/test-song-request-updates.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
require_once $web . '/includes/song_request_admin.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}
/** Strip PHP comments so a comment that MENTIONS a word is not mistaken for code. */
function strip_php(string $php): string
{
    $o = '';
    foreach (token_get_all($php) as $tk) {
        $o .= is_array($tk) ? (in_array($tk[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $tk[1]) : $tk;
    }
    return $o;
}
/** The text of one top-level function in a source string. */
function fn_body(string $src, string $name): string
{
    if (!preg_match('/function\s+' . preg_quote($name, '/') . '\s*\(/', $src, $m, PREG_OFFSET_CAPTURE)) { return ''; }
    $start = (int)$m[0][1];
    $next  = preg_match('/\nfunction\s+\w+\s*\(/', $src, $n, PREG_OFFSET_CAPTURE, $start + 10) ? (int)$n[0][1] : strlen($src);
    return substr($src, $start, $next - $start);
}
/** One `case 'x':` body of api.php (to the next top-level case at the same indent). */
function api_case(string $api, string $name): string
{
    $p = strpos($api, "        case '" . $name . "':");
    if ($p === false) { return ''; }
    $q = preg_match("/\n        case '[a-z_0-9]+':/", $api, $m, PREG_OFFSET_CAPTURE, $p + 20) ? (int)$m[0][1] : strlen($api);
    return substr($api, $p, $q - $p);
}

echo "1. the pure rules\n";
chk('the tick with a usable email is on', songRequestNotifyFlag(true, 'a@x.org') === 1);
chk('the tick without an email is off', songRequestNotifyFlag(true, '') === 0 && songRequestNotifyFlag(true, '   ') === 0);
chk('the tick with a malformed email is off', songRequestNotifyFlag(true, 'nope') === 0);
chk('an email without the tick is off (off by default)', songRequestNotifyFlag(false, 'a@x.org') === 0);
foreach (SONG_REQUEST_STATUSES as $st) {
    chk("a plain sentence exists for status '$st'", strlen(songRequestStatusSentence($st)) > 10);
}
chk('the status words are the four the page offers', SONG_REQUEST_STATUSES === ['pending', 'reviewed', 'added', 'declined']);
$noDb = new \mysqli();   /* never connected: the gate must answer BEFORE anything touches it */
$r = songRequestStaffUpdate($noDb, 'user', 7, 1, ['status' => 'added']);
chk('a person without the permission is refused 403 forbidden before any database use', !$r['ok'] && $r['status'] === 403 && $r['reason'] === 'forbidden');
$r = songRequestStaffUpdate($noDb, null, 7, 1, ['status' => 'added']);
chk('no role at all is refused 403', !$r['ok'] && $r['status'] === 403);
$r = songRequestStaffList($noDb, 'user');
chk('the staff list refuses a person without the permission', !$r['ok'] && $r['status'] === 403 && !isset($r['requests']));
chk('an editor has the permission by default', songRequestStaffMayReview('editor') === true);
chk('an ordinary user does not', songRequestStaffMayReview('user') === false && songRequestStaffMayReview(null) === false);

/* Both templates, rendered the way EmailService does, with a poisoned extra variable. */
$render = static function (string $file, array $vars): string {
    $SUBJECT = '';
    extract($vars, EXTR_SKIP);
    ob_start();
    include $file;
    return (string)ob_get_clean();
};
$vars = ['title' => 'Amazing Grace', 'status' => 'added', 'message' => 'It is in the collection now.', 'link' => 'https://x.org/request',
         'adminNotes' => 'STAFF-SECRET-NOTE', 'AdminNotes' => 'STAFF-SECRET-NOTE', 'notes' => 'STAFF-SECRET-NOTE'];
foreach (['html', 'txt'] as $kind) {
    $out = $render($web . '/includes/email-templates/song-request-update.' . $kind . '.php', $vars);
    chk("the $kind email shows the title, the status sentence and the message to the person", str_contains($out, 'Amazing Grace') && str_contains($out, 'has been added') && str_contains($out, 'It is in the collection now.'));
    chk("the $kind email never shows a staff note, even when one is handed to it", !str_contains($out, 'STAFF-SECRET-NOTE'));
}

echo "2. the tree\n";
$core = (string)file_get_contents($web . '/includes/song_request_admin.php');
$coreCode = strip_php($core);
$api  = (string)file_get_contents($web . '/api.php');
$page = (string)file_get_contents($web . '/manage/requests.php');

$list = strip_php('<?php ' . fn_body($core, 'songRequestListForPerson') . ' ' . fn_body($core, 'songRequestOpenableSongIds') . ' ' . fn_body($core, 'songRequestMarkSeen'));
chk('the requester functions were found (so the next checks can fail)', strlen($list) > 500);
chk('the requester functions never name the staff-notes column', stripos($list, 'AdminNotes') === false);
$tell = strip_php('<?php ' . fn_body($core, 'songRequestTellRequester'));
chk('the function that emails and notifies never names the staff-notes column', strlen($tell) > 300 && stripos($tell, 'AdminNotes') === false);
chk('the email is handed only the title, status, message and link', preg_match("/sendTemplate\('song-request-update', \\\$to, \[\s*'title'[^\]]*'status'[^\]]*'message'[^\]]*'link'[^\]]*\]\)/s", $tell) === 1);
foreach (glob($web . '/includes/email-templates/song-request-update.*') as $tpl) {
    chk(basename($tpl) . ' never names the staff notes', stripos(strip_php((string)file_get_contents($tpl)), 'AdminNotes') === false && stripos(strip_php((string)file_get_contents($tpl)), 'adminNotes') === false);
}
$myCase = strip_php('<?php ' . api_case($api, 'my_song_requests') . api_case($api, 'my_song_requests_seen'));
chk('the person\'s two API cases were found', strlen($myCase) > 300);
chk('the person\'s list comes from the core and the API case never names the staff notes', str_contains($myCase, 'songRequestListForPerson(') && stripos($myCase, 'AdminNotes') === false);

$updCase = strip_php('<?php ' . api_case($api, 'admin_song_request_update'));
$listCase = strip_php('<?php ' . api_case($api, 'admin_song_requests'));
chk('the API update calls the one update function', str_contains($updCase, 'songRequestStaffUpdate('));
chk('the staff page calls the same update function', str_contains(strip_php($page), 'songRequestStaffUpdate('));
chk('the API list goes through the core', str_contains($listCase, 'songRequestStaffList('));
chk('the core\'s gate is the permission', str_contains($coreCode, 'userHasEntitlement(SONG_REQUEST_ENTITLEMENT') && SONG_REQUEST_ENTITLEMENT === 'review_song_requests');
chk('no typed role list in the core', !preg_match("/'(editor|admin|global_admin)'/", $coreCode));
chk('no typed role list in the two admin API cases', !preg_match('/in_array\s*\(\s*\$authUser\[.Role.\]/', $updCase . $listCase) && !preg_match("/'(editor|global_admin)'/", $updCase . $listCase));
chk('the staff page\'s own gate is the permission (the nav-parity guard needs the literal call)', str_contains(strip_php($page), "userHasEntitlement('review_song_requests'"));

/* Every UPDATE that writes the status or the notes or the message lives in the core (found from the tree). */
$stray = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
$seen = 0;
foreach ($it as $f) {
    if (!$f->isFile() || substr($f->getFilename(), -4) !== '.php' || str_contains($f->getPathname(), '/lib/')) { continue; }
    $src = strip_php((string)file_get_contents($f->getPathname()));
    if (preg_match_all('/UPDATE\s+`?tblSongRequests`?\s+SET\b(.*?)\bWHERE/is', $src, $m)) {
        foreach ($m[1] as $set) {
            $seen++;
            if (preg_match('/`?(Status|AdminNotes|MessageToRequester|NotifyRequester|NotifiedAt|StatusChangedAt)`?\s*=/i', $set) && !str_ends_with($f->getPathname(), 'includes/song_request_admin.php') && !str_ends_with($f->getPathname(), 'includes/account_lifecycle.php')) {
                $stray[] = str_replace($repo . '/', '', $f->getPathname());
            }
        }
    }
}
chk('the scan found UPDATE statements on the table (so it can find strays)', $seen >= 4);
chk('no UPDATE of status, notes, message or the notice marks exists outside the core', $stray === [], implode(', ', $stray));

chk('the change is claimed before anything is sent (conditional NotifiedAt update, then a row-count check)',
    preg_match('/`NotifiedAt`\s*<\s*`StatusChangedAt`/', $tell) === 1 && preg_match('/affected_rows\s*===\s*1/', $tell) === 1 && strpos($tell, 'NotifiedAt') < strpos($tell, 'sendTemplate'));
chk('the notice needs the tick (NotifyRequester = 1) in the claim', preg_match('/`NotifyRequester`\s*=\s*1/', $tell) === 1);
$upd = strip_php('<?php ' . fn_body($core, 'songRequestStaffUpdate'));
chk('telling the person only follows a real change of status or a non-empty message', preg_match('/\$realChange\s*&&\s*\(\$statusChanged\s*\|\|\s*\$message\s*!==\s*\'\'\)/', $upd) === 1);
chk('a resolved song must exist and be visible before it is saved', str_contains($upd, 'songRequestSongExists(') && str_contains(strip_php('<?php ' . fn_body($core, 'songRequestSongExists')), 'songVisibleSql('));
$open = strip_php('<?php ' . fn_body($core, 'songRequestOpenableSongIds'));
chk('"Open song" uses the hidden-song, disabled-songbook and public-domain rules for this viewer', str_contains($open, 'songVisibleSql(') && str_contains($open, 'songServableSql(') && str_contains($open, 'songAudienceSql('));
chk('a message needs the migration: 409 not_ready by status and reason word', str_contains($upd, "409, 'not_ready'"));

/* Both submit endpoints store the tick through the core; both forms use the tick module (found from the tree). */
foreach (['song_request', 'song_request_submit'] as $c) {
    chk("api case $c stores the tick through the core and reads the answer back", str_contains(strip_php('<?php ' . api_case($api, $c)), 'songRequestStoreNotify(') && str_contains(api_case($api, $c), 'notifyRequester'));
}
$forms = [];
foreach (glob($web . '/js/modules/*.js') as $js) {
    if (str_contains((string)file_get_contents($js), 'song_request_submit') && !str_ends_with($js, 'my-song-requests.js')) { $forms[] = $js; }
}
chk('two request forms were found from the tree', count($forms) >= 2);
foreach ($forms as $js) {
    $t = (string)file_get_contents($js);
    chk(basename($js) . ' uses the shared tick module and sends notifyRequester', str_contains($t, "request-notify-tick.js") && str_contains($t, 'notifyRequester'));
}
$pageForm = (string)file_get_contents($web . '/includes/pages/request-a-song.php');
chk('the /request form has an unticked "Tell me when this changes" box', preg_match('/id="request-notify"(?![^>]*\bchecked\b)/', $pageForm) === 1 && str_contains($pageForm, 'Tell me when this changes'));
chk('the pop-up form has an unticked, disabled-until-email box', preg_match('/id="request-notify" disabled/', (string)file_get_contents($web . '/js/modules/request.js')) === 1);
chk('the staff page has the two boxes with their plain labels', str_contains($page, 'Message to requester (they will see this)') && str_contains($page, 'Staff notes (private)'));

echo "3. a real database\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail === 0 ? 0 : 1);
}
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($hh, $us, $pw, '', $pt);
if ($db->connect_errno) {
    echo "  SKIP  cannot connect - the real-rows checks did NOT run.\n";
    exit($fail === 0 ? 0 : 1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2300_w13';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, EmailVerified, PasswordHash, Role) VALUES (1,'u1','One','one@x.org',1,'h','user')");
$db->query("INSERT INTO tblSongRequests (Id, Title, UserId, ContactEmail, Status, AdminNotes, NotifyRequester) VALUES (1,'Amazing Grace',1,'one@x.org','pending','STAFF-ONLY',1)");

chk('the new columns exist on the scratch database', songRequestColsReady($db));
$r = songRequestStaffUpdate($db, 'editor', 9, 1, ['status' => 'reviewed', 'adminNotes' => 'STAFF-ONLY', 'messageToRequester' => 'We are on it.']);
chk('a staff update succeeds and counts as a change', $r['ok'] && $r['changed'] === true);
$row = $db->query('SELECT * FROM tblSongRequests WHERE Id = 1')->fetch_assoc();
chk('the status, the message and the change time were stored; the seen mark is clear', $row['Status'] === 'reviewed' && $row['MessageToRequester'] === 'We are on it.' && $row['StatusChangedAt'] !== null && $row['RequesterSeenAt'] === null);
$mine = songRequestListForPerson($db, 1);
chk('the person sees the message and the Updated flag', count($mine) === 1 && $mine[0]['messageToRequester'] === 'We are on it.' && $mine[0]['updated'] === true);
chk('the person\'s reply carries no staff notes anywhere', !str_contains(json_encode($mine), 'STAFF-ONLY') && !array_key_exists('adminNotes', $mine[0]));
chk('opening the updates clears the flag', songRequestMarkSeen($db, 1, [1]) === 1 && songRequestListForPerson($db, 1)[0]['updated'] === false);
chk('another person cannot clear it for them', songRequestMarkSeen($db, 2, [1]) === 0);
$again = songRequestTellRequester($db, 1);
chk('asking to tell the person again for the same change sends nothing', $again['notified'] === false && $again['emailed'] === false);
$r = songRequestStaffUpdate($db, 'editor', 9, 1, ['status' => 'reviewed']);
chk('saving with nothing changed is not a change', $r['ok'] && $r['changed'] === false);
$r = songRequestStaffUpdate($db, 'editor', 9, 1, ['status' => 'added', 'resolvedSongId' => 'NO-SUCH']);
chk('a song that does not exist is refused 422 song_not_found', !$r['ok'] && $r['status'] === 422 && $r['reason'] === 'song_not_found');
$db->query("DROP DATABASE `{$name}`");
exit($fail === 0 ? 0 : 1);
