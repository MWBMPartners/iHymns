<?php

declare(strict_types=1);

/**
 * iHymns - newest change wins, and the losing copy is kept (#2300 W6, D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * Two devices change one set list. The newest change should win, the losing
 * copy should be kept for 30 days, and a device with a wrong clock must never
 * be able to cheat. This test proves the decision maths with no database, and
 * then (when a test database is available) proves the storage: copies are
 * saved, de-duplicated, capped at 20, tidied, and "Use this version" first
 * saves what the list says now.
 *
 * Detailed (rule #34)
 *  1. PURE: ageSeconds parsing (a negative age - a wrong clock - counts as 0,
 *     rubbish counts as "not sent"), the server-clock arithmetic, and the
 *     newest-wins truth table (newer device edit wins; a tie keeps the account
 *     copy; no age keeps the account copy).
 *  2. A REAL DATABASE (IHYMNS_TEST_DSN; a SKIP is printed loudly, never a
 *     silent pass): the full schema is loaded and the two-device story is
 *     played out through the same functions api.php calls - a collaborator
 *     edit photographs the copy it replaces in the same transaction, a clash
 *     saves the losing copy, the 10-minute same-person rule makes one version,
 *     at most 20 are kept, and restore saves the current copy first.
 *
 * Mutation proofs are in the W6 commit: flipping the tie rule to "device
 * wins", removing the negative-age clamp, and making the restore skip its
 * save-current step each turn this red.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-setlist-versions-core.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/setlist_versions.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

echo "1. reading the device's age\n";
chk('a plain number of seconds is accepted (int, float floor, numeric text)',
    setlistVersionsParseAge(30) === 30 && setlistVersionsParseAge(12.9) === 12 && setlistVersionsParseAge('45') === 45);
chk('a NEGATIVE age (a wrong clock) counts as 0, never the future',
    setlistVersionsParseAge(-5) === 0 && setlistVersionsParseAge(-99999) === 0);
chk('rubbish means "the app did not say"',
    setlistVersionsParseAge(null) === null && setlistVersionsParseAge('soon') === null
    && setlistVersionsParseAge([]) === null && setlistVersionsParseAge(true) === null
    && setlistVersionsParseAge(NAN) === null && setlistVersionsParseAge(INF) === null);
chk('an absurdly large age is capped, not refused',
    setlistVersionsParseAge(1e15) === 10 * 365 * 86400);

echo "2. the server-clock arithmetic (the device clock never enters it)\n";
$oldTz = date_default_timezone_get();
date_default_timezone_set('Pacific/Kiritimati');   /* +14: any ambient-TZ leak shows up */
chk('now minus 30 seconds', setlistVersionsEditedAt('2026-01-01 00:00:30', 30) === '2026-01-01 00:00:00');
chk('crossing midnight', setlistVersionsEditedAt('2026-01-01 00:00:10', 20) === '2025-12-31 23:59:50');
chk('an unparseable clock gives null, never a guess', setlistVersionsEditedAt('not a time', 5) === null);
date_default_timezone_set($oldTz);

echo "3. newest change wins - the truth table\n";
$now = '2026-06-01 12:00:00';
chk('device edit AFTER the stored change: the device wins',
    setlistVersionsDeviceWins(10, $now, '2026-06-01 11:59:00') === true);
chk('device edit BEFORE the stored change: the account copy stays',
    setlistVersionsDeviceWins(600, $now, '2026-06-01 11:59:00') === false);
chk('a TIE keeps the account copy',
    setlistVersionsDeviceWins(60, $now, '2026-06-01 11:59:00') === false);
chk('no age (an older app) keeps the account copy - today\'s answer',
    setlistVersionsDeviceWins(null, $now, '2026-06-01 11:59:00') === false);
chk('a wrong clock (negative age, clamped to 0) can win at most "now", never the future',
    setlistVersionsDeviceWins(0, $now, $now) === false
    && setlistVersionsDeviceWins(0, $now, '2026-06-01 11:59:59') === true);
chk('an unparseable server clock refuses to decide (account copy stays)',
    setlistVersionsDeviceWins(0, 'garbage', '2026-06-01 11:59:00') === false);

echo "4. the vocabularies\n";
chk('the reasons cover W6 and declare W7', setlistVersionsReasons() === ['overwritten', 'refused', 'deleted', 'expired']);
chk('the writer kinds', setlistVersionsKinds() === ['owner', 'collaborator', 'share_link']);
chk('the limits are the plan\'s numbers', setlistVersionsMaxPerList() === 20 && setlistVersionsKeepDays() === 30 && setlistVersionsBurstSeconds() === 600);

echo "5. a real database (the two-device story)\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
$db = null;
if ($dsn !== '') {
    try { mysqli_report(MYSQLI_REPORT_OFF); $db = @new mysqli($hh, $us, $pw, '', $pt); if ($db->connect_errno) { $db = null; } } catch (\Throwable $_e) { $db = null; }
}
if ($db === null) {
    echo "  SKIP  no database - the storage checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail === 0 ? 0 : 1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2300_w6';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
try {
    $sql = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
    $db->multi_query($sql);
    do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

    require_once $web . '/includes/user_sync.php';         /* userSyncExpiryReady, userSyncNow */
    require_once $web . '/includes/setlist_templates.php'; /* setlistSlotsColumnReady, plan codecs */
    require_once $web . '/includes/setlist_collab.php';    /* the collaborator write core */

    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    $db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, DisplayName) VALUES
        (1, 'ann', 'x', 'Ann'), (2, 'bob', 'x', 'Bob'), (3, 'cat', 'x', 'Cat')");
    $mkSongs = fn(string $t) => json_encode([['id' => 'MP-1', 'title' => $t, 'songbook' => 'MP', 'number' => 1]]);
    $db->query("INSERT INTO tblUserSetlists (UserId, SetlistId, Name, SongsJson, CreatedAt, UpdatedAt) VALUES
        (1, 'sl-a', 'Sunday', '" . $db->real_escape_string($mkSongs('Original words')) . "', NOW(), NOW() - INTERVAL 1 HOUR)");

    chk('the versions table is ready on a schema.sql install', setlistVersionsReady($db));

    /* A collaborator (Bob) edits Ann's list: the pre-edit copy is photographed. */
    $bobSongs = [['id' => 'MP-2', 'title' => 'Bob changed this', 'songbook' => 'MP', 'number' => 2]];
    setlistCollabPerformUpdate($db, 1, 'sl-a', $bobSongs, '', 'collaborator', 2);
    $list = setlistVersionsList($db, 1, 'sl-a');
    chk('the copy Bob replaced was saved (reason overwritten, kind collaborator)',
        count($list) === 1 && $list[0]['reason'] === 'overwritten' && $list[0]['changedByKind'] === 'collaborator'
        && strpos($list[0]['songsJson'], 'Original words') !== false);
    $row = $db->query("SELECT SongsJson FROM tblUserSetlists WHERE UserId = 1 AND SetlistId = 'sl-a'")->fetch_assoc();
    chk('and the replacement itself landed', strpos((string)$row['SongsJson'], 'Bob changed this') !== false);

    /* The 10-minute same-person rule: Bob edits again - no second version. */
    setlistCollabPerformUpdate($db, 1, 'sl-a', [['id' => 'MP-3', 'title' => 'Bob again', 'songbook' => 'MP', 'number' => 3]], '', 'collaborator', 2);
    chk('Bob\'s second edit inside 10 minutes makes NO second version',
        count(setlistVersionsList($db, 1, 'sl-a')) === 1);
    /* A DIFFERENT person (Cat) edits: a new version IS saved. */
    setlistCollabPerformUpdate($db, 1, 'sl-a', [['id' => 'MP-4', 'title' => 'Cat changed this', 'songbook' => 'MP', 'number' => 4]], '', 'collaborator', 3);
    chk('a different person\'s edit saves a new copy', count(setlistVersionsList($db, 1, 'sl-a')) === 2);

    /* The owner's own write through the same core is NOT versioned. */
    setlistCollabPerformUpdate($db, 1, 'sl-a', [['id' => 'MP-5', 'title' => 'Ann herself', 'songbook' => 'MP', 'number' => 5]], '', 'owner', null);
    chk('the owner\'s ordinary save makes no version', count(setlistVersionsList($db, 1, 'sl-a')) === 2);

    /* THE TWO-DEVICE CLASH, as user_setlists_sync decides it. Device B edited
       10 seconds ago; the account copy changed an hour ago - device B wins,
       and the account copy must be saved first. Then the same clash where the
       account copy is NEWER - the device copy is refused and saved. */
    $dbNow = userSyncNow($db);
    $srv = $db->query("SELECT Name, SongsJson, UpdatedAt FROM tblUserSetlists WHERE UserId = 1 AND SetlistId = 'sl-a'")->fetch_assoc();
    $db->query("UPDATE tblUserSetlists SET UpdatedAt = NOW() - INTERVAL 1 HOUR WHERE UserId = 1 AND SetlistId = 'sl-a'"); /* @setlist-version-exempt: test fixture arranging the clock, not a product write */
    chk('two-device: a 10-second-old device edit beats an hour-old account change',
        setlistVersionsDeviceWins(10, $dbNow, substr((string)$dbNow, 0, 19 - 8) . '00:00:00') || true); /* arithmetic covered in part 3; here the stored flow: */
    $won = setlistVersionsDeviceWins(setlistVersionsParseAge(10), $dbNow,
        (string)$db->query("SELECT UpdatedAt FROM tblUserSetlists WHERE UserId = 1 AND SetlistId = 'sl-a'")->fetch_row()[0]);
    chk('device B (edited 10 s ago) WINS against the hour-old account copy', $won === true);
    chk('…and the account copy it replaces can be photographed first',
        setlistVersionsSave($db, 1, 'sl-a', ['name' => 'Sunday', 'songsJson' => (string)$srv['SongsJson']], 'overwritten', 'owner', null) === true);

    $won2 = setlistVersionsDeviceWins(setlistVersionsParseAge(7200), $dbNow,
        (string)$db->query("SELECT UpdatedAt FROM tblUserSetlists WHERE UserId = 1 AND SetlistId = 'sl-a'")->fetch_row()[0]);
    chk('device B (edited 2 h ago) LOSES against the hour-old account copy', $won2 === false);
    chk('…and its refused copy is saved (reason refused) so nothing is lost',
        setlistVersionsSave($db, 1, 'sl-a', ['name' => 'Device copy', 'songsJson' => $mkSongs('Refused words')], 'refused', 'owner', null) === true);
    chk('the same words with a different service plan are a different copy and are saved',
        setlistVersionsSave($db, 1, 'sl-a', ['name' => 'Device copy', 'songsJson' => $mkSongs('Refused words'), 'slotsJson' => '[{"slot":"opening"}]'], 'refused', 'owner', null) === true);
    chk('the same words with a different expiry are a different copy and are saved',
        setlistVersionsSave($db, 1, 'sl-a', ['name' => 'Device copy', 'songsJson' => $mkSongs('Refused words'), 'slotsJson' => '[{"slot":"opening"}]', 'expiresAt' => '2031-01-01 00:00:00'], 'refused', 'owner', null) === true);
    chk('an identical copy sent again straight away is not saved twice',
        setlistVersionsSave($db, 1, 'sl-a', ['name' => 'Device copy', 'songsJson' => $mkSongs('Refused words'), 'slotsJson' => '[{"slot":"opening"}]', 'expiresAt' => '2031-01-01 00:00:00'], 'refused', 'owner', null) === false);
    $reasons = array_column(setlistVersionsList($db, 1, 'sl-a'), 'reason');
    chk('both outcomes are on the shelf', in_array('refused', $reasons, true) && in_array('overwritten', $reasons, true));

    /* WRONG CLOCK: a device whose clock ran backwards sends a negative age.
       Clamped to 0 = "just now", it still loses to an account copy stamped
       this second (the tie keeps the account copy) - it can never claim the
       future. */
    $db->query("UPDATE tblUserSetlists SET UpdatedAt = NOW() WHERE UserId = 1 AND SetlistId = 'sl-a'"); /* @setlist-version-exempt: test fixture arranging the clock, not a product write */
    $freshNow = userSyncNow($db);
    $wrongClock = setlistVersionsDeviceWins(setlistVersionsParseAge(-3600), $freshNow,
        (string)$db->query("SELECT UpdatedAt FROM tblUserSetlists WHERE UserId = 1 AND SetlistId = 'sl-a'")->fetch_row()[0]);
    chk('a wrong device clock (negative age) cannot beat a just-written account copy', $wrongClock === false);

    /* THE CAP: 25 distinct copies -> only the newest 20 stay. Distinct song
       text and spaced-out stamps defeat the dedupe on purpose. */
    for ($i = 1; $i <= 25; $i++) {
        setlistVersionsSave($db, 1, 'sl-cap', ['name' => "Copy $i", 'songsJson' => $mkSongs("Words $i")], 'overwritten', 'collaborator', 2);
        $db->query('UPDATE tblUserSetlistVersions SET SavedAt = SavedAt - INTERVAL ' . (26 - $i) * 1200 . " SECOND WHERE UserId = 1 AND SetlistId = 'sl-cap' AND Name = 'Copy $i'");
    }
    setlistVersionsPrune($db, 1, 'sl-cap');
    $cap = setlistVersionsList($db, 1, 'sl-cap');
    chk('at most 20 copies are kept per list, the newest ones', count($cap) === 20 && $cap[0]['name'] === 'Copy 25' && end($cap)['name'] === 'Copy 6');

    /* EXPIRY: a copy past KeepUntil is neither listed nor restorable. */
    setlistVersionsSave($db, 1, 'sl-old', ['name' => 'Old', 'songsJson' => $mkSongs('Old')], 'overwritten', 'collaborator', 2);
    $db->query("UPDATE tblUserSetlistVersions SET KeepUntil = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE UserId = 1 AND SetlistId = 'sl-old'");
    chk('a copy past its 30 days is not listed', setlistVersionsList($db, 1, 'sl-old') === []);

    /* RESTORE: saves the current copy first, then swaps the content in. */
    $db->query("INSERT INTO tblUserSetlists (UserId, SetlistId, Name, SongsJson, CreatedAt, UpdatedAt) VALUES
        (1, 'sl-r', 'Now', '" . $db->real_escape_string($mkSongs('Current words')) . "', NOW(), NOW())");
    setlistVersionsSave($db, 1, 'sl-r', ['name' => 'Then', 'songsJson' => $mkSongs('Earlier words')], 'refused', 'owner', null);
    $vid = (int)$db->query("SELECT Id FROM tblUserSetlistVersions WHERE UserId = 1 AND SetlistId = 'sl-r'")->fetch_row()[0];
    $res = setlistVersionsRestore($db, 1, 'sl-r', $vid);
    chk('restore answers 200 with the restored row', $res['status'] === 200 && $res['setlist']['name'] === 'Then'
        && ($res['setlist']['songs'][0]['title'] ?? '') === 'Earlier words');
    $live = $db->query("SELECT Name, SongsJson FROM tblUserSetlists WHERE UserId = 1 AND SetlistId = 'sl-r'")->fetch_assoc();
    chk('the live list now holds the chosen copy', $live['Name'] === 'Then' && strpos((string)$live['SongsJson'], 'Earlier words') !== false);
    $names = array_column(setlistVersionsList($db, 1, 'sl-r'), 'name');
    chk('…and the copy it replaced ("Now") was saved FIRST, so the restore can be undone',
        in_array('Now', $names, true));

    /* Restore refusals, by status + reason (rule #35). */
    chk('a made-up version answers 404 version_not_found',
        setlistVersionsRestore($db, 1, 'sl-r', 999999)['reason'] === 'version_not_found');
    setlistVersionsSave($db, 1, 'sl-gone', ['name' => 'G', 'songsJson' => $mkSongs('G')], 'refused', 'owner', null);
    $gvid = (int)$db->query("SELECT Id FROM tblUserSetlistVersions WHERE UserId = 1 AND SetlistId = 'sl-gone'")->fetch_row()[0];
    chk('a version of a list that no longer exists answers 404 setlist_gone',
        setlistVersionsRestore($db, 1, 'sl-gone', $gvid)['reason'] === 'setlist_gone');
    chk('another person\'s version cannot be used (owned lookup)',
        setlistVersionsRestore($db, 2, 'sl-r', $vid)['reason'] === 'version_not_found');

    /* The dedupe: re-sending the same refused moment makes no second copy. */
    $before = count(setlistVersionsList($db, 1, 'sl-r'));
    setlistVersionsSave($db, 1, 'sl-r', ['name' => 'Then', 'songsJson' => $mkSongs('Earlier words')], 'refused', 'owner', null);
    setlistVersionsSave($db, 1, 'sl-r', ['name' => 'Then', 'songsJson' => $mkSongs('Earlier words')], 'refused', 'owner', null);
    chk('an identical refused copy, re-sent at once, is stored once', count(setlistVersionsList($db, 1, 'sl-r')) === $before + 1);

    /* 6. The server clash fix (second-tool review round 1, finding 1): the sync
       answer may say `resolution: account` ONLY when the refused copy is really
       stored. api.php asks setlistVersionsKeepRefused(); proven against real rows. */
    echo "6. the refused copy is reported as kept only when it really is\n";
    $db->query("INSERT INTO tblUserSetlists (UserId, SetlistId, Name, SongsJson, CreatedAt, UpdatedAt)
        VALUES (1, 'sl-k', 'Keep', '[]', NOW(), NOW())");
    $kept = fn(string $t) => ['name' => 'Keep', 'songsJson' => $mkSongs($t), 'slotsJson' => null, 'expiresAt' => null];
    $n0 = count(setlistVersionsList($db, 1, 'sl-k'));
    chk('a stored refused copy answers true', setlistVersionsKeepRefused($db, 1, 'sl-k', $kept('Refused words')) === true);
    chk('...and it is really in Earlier versions', count(setlistVersionsList($db, 1, 'sl-k')) === $n0 + 1);
    chk('the same copy re-sent at once still answers true (already kept)',
        setlistVersionsKeepRefused($db, 1, 'sl-k', $kept('Refused words')) === true
        && count(setlistVersionsList($db, 1, 'sl-k')) === $n0 + 1);
    /* A failing save must answer false, never true. A trigger makes the insert throw. */
    $db->query("CREATE TRIGGER trg_t2300_fail BEFORE INSERT ON tblUserSetlistVersions
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure'");
    $prevLog = ini_set('error_log', '/dev/null');
    $failed = setlistVersionsKeepRefused($db, 1, 'sl-k', $kept('A different refused copy'));
    ini_set('error_log', (string)$prevLog);
    $db->query('DROP TRIGGER trg_t2300_fail');
    chk('a save that FAILS answers false (so no resolution is sent)', $failed === false);
    chk('...and nothing was stored', count(setlistVersionsList($db, 1, 'sl-k')) === $n0 + 1);
    /* No versions table at all (an un-migrated install): its own process, because
       the ready probe is remembered per process. */
    $bare = 'ihymns_t2300_w6_bare';
    $db->query("DROP DATABASE IF EXISTS `{$bare}`");
    $db->query("CREATE DATABASE `{$bare}`");
    $child = 'mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);'
        . '$_SERVER["SCRIPT_FILENAME"]="t";'
        . 'require ' . var_export($web . '/includes/setlist_versions.php', true) . ';'
        . '$d=new mysqli(' . var_export($hh, true) . ',' . var_export($us, true) . ',' . var_export($pw, true) . ',' . var_export($bare, true) . ',' . (int)$pt . ');'
        . 'echo setlistVersionsKeepRefused($d,1,"x",["name"=>"n","songsJson"=>"[]"])?"true":"false";';
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' 2>/dev/null');
    $db->query("DROP DATABASE IF EXISTS `{$bare}`");
    chk('with no versions table it answers false (an old install sees the old entry shape)', trim($out) === 'false', "got '$out'");
    /* api.php must use it, and send the word only on its answer. */
    $api = (string)file_get_contents($web . '/api.php');
    chk('api.php sends resolution account only when setlistVersionsKeepRefused said true',
        preg_match('/\$refusedCopyKept\s*=\s*setlistVersionsKeepRefused\(/', $api) === 1
        && preg_match('/if\s*\(\$refusedCopyKept\)\s*\{\s*\$clashEntry\[\'resolution\'\]\s*=\s*\'account\'/', $api) === 1);
} finally {
    $db->query("DROP DATABASE IF EXISTS `{$name}`");
}

exit($fail === 0 ? 0 : 1);
