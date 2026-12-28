<?php

declare(strict_types=1);

/**
 * iHymns - screenshot protection: the real-database checks (#2418, D-127/D-131/D-136)
 * ============================================================================
 *
 * ELI5
 * ----
 * Builds a real copy of the database from schema.sql, puts real people, groups, songs and exceptions in it, and asks
 * the ONE core (includes/capture_protection.php) the questions the apps will ask:
 *   - which songs are protected (words and music separately, from the CONFIRMED public-domain facts)?
 *   - may this person take captures, and until when? (global admins, groups, direct exceptions with end dates)
 * and that every error or missing table means "protected / not allowed".
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-capture-protection-core.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0 (a gap, never a quiet pass): NOT RUN.
 *
 * Mutation-proven (rule #34), each broken on purpose once and watched going red:
 *   M1 make captureExceptionFor() return allowed in its catch block      -> "a database error means NOT allowed" fails
 *   M2 drop the IsActive test                                            -> "an inactive account is never allowed" fails
 *   M3 drop BOTH end-date tests on direct exceptions (SQL and PHP)      -> "an ended direct exception" fails
 *   M4 treat an unconfirmed-but-ticked song as free                      -> the song-flag rows fail
 *   M5 remove the min(...) three-day cap in captureAllowedUntil()        -> "never more than three days ahead" fails
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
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
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2418_capture';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/capture_protection.php';
$GLOBALS['_mysqliConnection'] = $db;   // after the requires: loading db_mysql.php resets the shared handle

function q(\mysqli $db, string $sql): array { return $db->query($sql)->fetch_all(MYSQLI_ASSOC); }
function one(\mysqli $db, string $sql) { $r = $db->query($sql)->fetch_row(); return $r ? $r[0] : null; }

/* ===== 1. songs: words and music, separately, from the CONFIRMED facts ===== */
echo "1. which songs are protected\n";
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('T', 'Test book')");
$songs = [
    // id            lyricsPD lyricsConfirmed musicPD musicConfirmed
    ['T-1', 1, 1, 1, 1],   // everything confirmed
    ['T-2', 1, 1, 0, 0],   // words confirmed, music not
    ['T-3', 1, 0, 1, 0],   // both ticked, NOTHING confirmed (rule #57: still protected)
    ['T-4', 0, 0, 0, 0],   // plain copyright
    ['T-5', 0, 0, 1, 1],   // music confirmed, words not
];
foreach ($songs as $i => [$id, $lp, $lc, $mp, $mc]) {
    $lcSql = $lc ? 'UTC_TIMESTAMP()' : 'NULL';
    $mcSql = $mc ? 'UTC_TIMESTAMP()' : 'NULL';
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, LyricsPublicDomain, LyricsPdConfirmedAt, MusicPublicDomain, MusicPdConfirmedAt)
                VALUES ('{$id}', " . ($i + 1) . ", 'Song {$id}', 'T', {$lp}, {$lcSql}, {$mp}, {$mcSql})");
}
$exp = ['T-1' => [false, false], 'T-2' => [false, true], 'T-3' => [true, true], 'T-4' => [true, true], 'T-5' => [true, false]];
foreach ($exp as $id => [$w, $m]) {
    $f = captureSongFlag($db, $id);
    chk("{$id}: words protected=" . var_export($w, true) . ', music protected=' . var_export($m, true), $f === ['words' => $w, 'music' => $m], json_encode($f));
}
chk('an unknown song counts as protected (both)', captureSongFlag($db, 'NOPE-9') === ['words' => true, 'music' => true]);
chk('a missing fact means protected (pure)', captureSongFlagFromFacts(null) === ['words' => true, 'music' => true] && captureSongFlagFromFacts([]) === ['words' => true, 'music' => true]);
$cache = &captureSongFlagCache(); $cache = [];   // forget what was learned above
captureSongFlagsPrime($db, ['T-1', 'T-2', 'T-3', 'T-4', 'T-5']);
chk('the batch primes every song at once', count($cache) === 5 && $cache['T-2'] === ['words' => false, 'music' => true]);
$notices = captureNoticesFor($db, 'T-2');
chk('the website notice: none for confirmed words, one for protected music', $notices['words'] === null && $notices['music'] === CAPTURE_NOTICE_MUSIC);
$notices = captureNoticesFor($db, 'T-4');
chk('the website notice: both for a plain copyright song', $notices['words'] === CAPTURE_NOTICE_WORDS && $notices['music'] === CAPTURE_NOTICE_MUSIC);
$many = pdScopeSongFactsMany($db, ['T-1', 'NOPE-1']);
chk('the many-song reader answers for every asked id, unknown ones false', array_keys($many) === ['T-1', 'NOPE-1'] && $many['NOPE-1'] === ['lyrics' => false, 'music' => false] && $many['T-1'] === ['lyrics' => true, 'music' => true]);

/* #2418 review: song ids match without regard to capital letters, as the one-song lookup always did. */
$lower = pdScopeSongFactsMany($db, ['t-1', 'T-2', 't-3']);
chk('a lower-case id finds the song (cp-1 vs CP-1 style)', ($lower['t-1'] ?? null) === ['lyrics' => true, 'music' => true] && ($lower['t-3'] ?? null) === ['lyrics' => false, 'music' => false] && ($lower['T-2'] ?? null) === ['lyrics' => true, 'music' => false], json_encode($lower));
chk('the one-song reader finds a lower-case id too', pdScopeSongFacts($db, 't-1') === ['lyrics' => true, 'music' => true]);
$cache = &captureSongFlagCache(); $cache = [];
chk('the website flag for a lower-case id is the real one, not "protected by default"', captureSongFlag($db, 't-1') === ['words' => false, 'music' => false] && captureSongFlag($db, 't-2') === ['words' => false, 'music' => true]);
$dup = pdScopeSongFactsMany($db, ['T-1', 't-1']);
chk('the same song asked for in two spellings answers both', ($dup['T-1'] ?? null) === ($dup['t-1'] ?? 0) && ($dup['T-1']['lyrics'] ?? false) === true);

/* a big batch is read in chunks (many ids must not break the one statement) */
$cache = &captureSongFlagCache(); $cache = [];
$bigIds = ['T-1', 'T-4'];
for ($k = 0; $k < 1500; $k++) { $bigIds[] = 'NONE-' . $k; }
captureSongFlagsPrime($db, $bigIds);
chk('a 1,500-song batch is primed (in chunks) and the real songs are right', ($cache['T-1'] ?? null) === ['words' => false, 'music' => false] && ($cache['T-4'] ?? null) === ['words' => true, 'music' => true] && count($cache) >= 1502, (string)count($cache));

/* ===== 2. people ===== */
echo "2. who may take captures\n";
function mkUser(\mysqli $db, int $id, string $role, int $active = 1): void
{
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive)
                VALUES ({$id}, 'u{$id}', 'User {$id}', 'u{$id}@example.test', 'h', '{$role}', {$active})");
}
mkUser($db, 1, 'global_admin');
mkUser($db, 2, 'admin');
mkUser($db, 3, 'user');
mkUser($db, 4, 'user');
mkUser($db, 5, 'global_admin', 0);   // inactive global admin
mkUser($db, 6, 'user');
mkUser($db, 7, 'user');
userGroupsResetCache(); captureExceptionsReady(null, true);
$now = time();

$r = captureExceptionFor($db, 1, 'production', $now);
chk('a global admin is allowed on all three sites, with no end date', $r['allowed'] && $r['forever'] && $r['until'] === null
    && captureExceptionFor($db, 1, 'alpha', $now)['allowed'] && captureExceptionFor($db, 1, 'beta', $now)['allowed']);
chk('an ordinary admin is NOT allowed by role alone', !captureExceptionFor($db, 2, 'production', $now)['allowed']);
chk('an ordinary user is not allowed', !captureExceptionFor($db, 3, 'alpha', $now)['allowed']);
chk('an inactive account is never allowed, even a global admin', !captureExceptionFor($db, 5, 'alpha', $now)['allowed']);
chk('a person who does not exist is not allowed', !captureExceptionFor($db, 999, 'alpha', $now)['allowed']);
chk('an unknown site name is not allowed', !captureExceptionFor($db, 1, 'mars', $now)['allowed']);

/* a global admin's answer to the app is three days ahead (no end date) */
$until = captureAllowedUntil($db, 1, 'alpha', $now);
chk('the app is told three days ahead for someone with no end date', $until === gmdate('Y-m-d\TH:i:s\Z', $now + CAPTURE_MAX_OFFLINE_SECONDS), (string)$until);
chk('someone with no exception is told nothing (null)', captureAllowedUntil($db, 3, 'alpha', $now) === null);

/* groups: Insiders on alpha and beta only (the seeded group carries the ability) */
$insiders = (int)one($db, "SELECT Id FROM tblUserGroups WHERE GroupKey = 'mwbm-insiders'");
$team     = (int)one($db, "SELECT Id FROM tblUserGroups WHERE GroupKey = 'mwbm-team'");
chk('the seeded groups exist (a fresh install)', $insiders > 0 && $team > 0);
$a = userGroupAddMember($db, $insiders, 3, null, 1);
chk('add person 3 to MWBM Insiders (no end date)', $a['ok'], json_encode($a));
chk('a tester is allowed on alpha', captureExceptionFor($db, 3, 'alpha', $now)['allowed']);
chk('a tester is allowed on beta', captureExceptionFor($db, 3, 'beta', $now)['allowed']);
chk('a tester is NOT allowed on the live site (Insiders are alpha and beta only)', !captureExceptionFor($db, 3, 'production', $now)['allowed']);
chk('a group member with no end date is told three days ahead', captureAllowedUntil($db, 3, 'alpha', $now) === gmdate('Y-m-d\TH:i:s\Z', $now + CAPTURE_MAX_OFFLINE_SECONDS));

/* an end date on the membership: the sooner of the end date and three days */
$soon = gmdate('Y-m-d H:i:s', $now + 3600);
$db->query("UPDATE tblUserGroupMemberships SET EndsAt = '{$soon}' WHERE UserId = 3 AND GroupId = {$insiders}");
chk('a membership ending in an hour tells the app that hour, not three days', captureAllowedUntil($db, 3, 'alpha', $now) === gmdate('Y-m-d\TH:i:s\Z', $now + 3600));
$past = gmdate('Y-m-d H:i:s', $now - 60);
$db->query("UPDATE tblUserGroupMemberships SET EndsAt = '{$past}' WHERE UserId = 3 AND GroupId = {$insiders}");
chk('an ended membership gives nothing', !captureExceptionFor($db, 3, 'alpha', $now)['allowed'] && captureAllowedUntil($db, 3, 'alpha', $now) === null);

/* several groups: any yes is enough, the latest end date counts */
userGroupAddMember($db, $team, 4, null, 1);
$in2d = gmdate('Y-m-d H:i:s', $now + 2 * 86400);
$db->query("UPDATE tblUserGroupMemberships SET EndsAt = '{$in2d}' WHERE UserId = 4 AND GroupId = {$team}");
userGroupAddMember($db, $insiders, 4, null, 1);
$db->query("UPDATE tblUserGroupMemberships SET EndsAt = '" . gmdate('Y-m-d H:i:s', $now + 3600) . "' WHERE UserId = 4 AND GroupId = {$insiders}");
$r4 = captureExceptionFor($db, 4, 'alpha', $now);
chk('two groups: allowed, and the LATER end date counts', $r4['allowed'] && $r4['until'] === $now + 2 * 86400, json_encode($r4));
chk('MWBM Team is on all three sites', captureExceptionFor($db, 4, 'production', $now)['allowed']);

/* a group without the ability gives nothing */
$db->query("INSERT INTO tblUserGroups (Name, Description) VALUES ('Choir', 'Singers')");
$choir = (int)one($db, "SELECT Id FROM tblUserGroups WHERE Name = 'Choir'");
userGroupAddMember($db, $choir, 6, null, 1);
chk('a group without the ability gives nothing', !captureExceptionFor($db, 6, 'alpha', $now)['allowed']);
/* the old single-group column alone gives nothing (plan 4.4: ordinary admins can change it today) */
$db->query("UPDATE tblUsers SET GroupId = {$insiders} WHERE Id = 7");
chk('the old one-group column on its own gives nothing', !captureExceptionFor($db, 7, 'alpha', $now)['allowed']);

/* ===== 3. direct exceptions with a REQUIRED end date (D-136) ===== */
echo "3. direct exceptions\n";
chk('the table is in place', captureExceptionsReady($db));
$tomorrow = gmdate('Y-m-d', $now + 86400);
$bad = captureExceptionSet($db, 6, 'alpha', '', 'x', 1);
chk('an end date is REQUIRED (empty is refused)', !$bad['ok'] && $bad['status'] === 400);
chk('a past end date is refused', !captureExceptionSet($db, 6, 'alpha', gmdate('Y-m-d', $now - 86400 * 2), '', 1)['ok']);
chk('an end date more than a year away is refused', !captureExceptionSet($db, 6, 'alpha', gmdate('Y-m-d', $now + 400 * 86400), '', 1)['ok']);
chk('a badly written end date is refused', !captureExceptionSet($db, 6, 'alpha', 'tomorrow', '', 1)['ok']);
chk('an unknown site is refused', !captureExceptionSet($db, 6, 'mars', $tomorrow, '', 1)['ok']);
chk('an unknown person is refused (404)', captureExceptionSet($db, 999, 'alpha', $tomorrow, '', 1)['status'] === 404);
chk('a too-long reason is refused', !captureExceptionSet($db, 6, 'alpha', $tomorrow, str_repeat('x', 300), 1)['ok']);
chk('nothing was written by the refusals', (int)one($db, 'SELECT COUNT(*) FROM tblCaptureExceptions') === 0);
$ok = captureExceptionSet($db, 6, 'alpha', $tomorrow, 'Visiting tester', 1);
chk('a valid exception is saved', $ok['ok'], json_encode($ok));
chk('the person is allowed on alpha', captureExceptionFor($db, 6, 'alpha', $now)['allowed']);
chk('...but not on beta or live (the exception names alpha)', !captureExceptionFor($db, 6, 'beta', $now)['allowed'] && !captureExceptionFor($db, 6, 'production', $now)['allowed']);
chk('the app is told the end of tomorrow (UTC) or three days, whichever is sooner', captureAllowedUntil($db, 6, 'alpha', $now) === gmdate('Y-m-d\T23:59:59\Z', $now + 86400));
captureExceptionSet($db, 6, 'all', gmdate('Y-m-d', $now + 30 * 86400), '', 1);
chk('"all" covers every site', captureExceptionFor($db, 6, 'production', $now)['allowed'] && captureExceptionFor($db, 6, 'beta', $now)['allowed']);
chk('...and a month-long exception still tells the app three days at most (never more than three days ahead)', captureAllowedUntil($db, 6, 'production', $now) === gmdate('Y-m-d\TH:i:s\Z', $now + CAPTURE_MAX_OFFLINE_SECONDS));
captureExceptionSet($db, 6, 'alpha', gmdate('Y-m-d', $now + 10 * 86400), 'renewed', 1);
chk('giving it again replaces the end date, not a second row', (int)one($db, 'SELECT COUNT(*) FROM tblCaptureExceptions WHERE UserId = 6 AND Site = \'alpha\'') === 1
    && (string)one($db, 'SELECT Reason FROM tblCaptureExceptions WHERE UserId = 6 AND Site = \'alpha\'') === 'renewed');
chk('the list shows the live ones', count(captureExceptionList($db)) === 2);
/* the read-only list of EVERYONE who may capture (#2418 review, plan 4.3) */
$db->query("INSERT INTO tblCaptureExceptions (UserId, Site, EndsAt, Reason, AddedBy) VALUES (5, 'alpha', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 DAY), 'inactive account', 1)");
$holders = captureExceptionHolders($db);
$byUser = [];
foreach (($holders ?? []) as $h) { $byUser[$h['userId']] = $h; }
$kinds = static fn(int $u): array => array_map(static fn(array $w): string => $w['kind'], $byUser[$u]['ways'] ?? []);
chk('the holders list is read (not null)', $holders !== null);
chk('a global admin is listed, with no end date', in_array('admin', $kinds(1), true) && array_key_exists('until', $byUser[1]['ways'][0] ?? []) && $byUser[1]['ways'][0]['until'] === null);
chk('an inactive global admin is NOT listed, and neither is a deactivated account with a direct exception', !isset($byUser[5]));
chk('a person in a group with the ability is listed through that group, with since and until', in_array('group', $kinds(4), true)
    && (($byUser[4]['ways'][0]['label'] ?? '') !== '') && ($byUser[4]['ways'][0]['since'] ?? '') !== '');
chk('a person whose membership ended is NOT listed through it', !isset($byUser[3]));
chk('a person with a direct exception is listed as "Given directly"', in_array('person', $kinds(6), true));
chk('a person in an ordinary group, or only the old one-group column, is not listed', !isset($byUser[7]));
chk('nobody is listed twice', count($holders ?? []) === count($byUser));
$db->query('DELETE FROM tblCaptureExceptions WHERE UserId = 5');
$broken = new mysqli($hh, $us, $pw, $name, $pt); $broken->close();
chk('a list that cannot be read is null (so the page can say so), never "nobody"', captureExceptionHolders($broken) === null && captureExceptionList($broken) === null);

/* an ended direct exception */
$db->query("UPDATE tblCaptureExceptions SET EndsAt = '{$past}' WHERE UserId = 6");
chk('an ended direct exception gives nothing', !captureExceptionFor($db, 6, 'alpha', $now)['allowed']);
chk('...and is not listed', captureExceptionList($db) === []);
$db->query("UPDATE tblCaptureExceptions SET EndsAt = '" . gmdate('Y-m-d H:i:s', $now + 86400) . "' WHERE UserId = 6 AND Site = 'alpha'");
chk('(renewed again for the removal checks)', captureExceptionFor($db, 6, 'alpha', $now)['allowed']);
$rm = captureExceptionRemove($db, 6, 'alpha');
chk('removing one site ends it at once (that row is gone, the other kept)', $rm['ok'] && $rm['removed'] === 1
    && (int)one($db, 'SELECT COUNT(*) FROM tblCaptureExceptions WHERE UserId = 6 AND Site = \'alpha\'') === 0);
$db->query("UPDATE tblCaptureExceptions SET EndsAt = '{$past}' WHERE UserId = 6");
chk('removing with an unknown site is refused', !captureExceptionRemove($db, 6, 'mars')['ok']);
captureExceptionSet($db, 6, 'beta', $tomorrow, '', 1);
$rm = captureExceptionRemove($db, 6, null);
chk('removing with no site ends every one for the person', $rm['ok'] && $rm['removed'] >= 1 && (int)one($db, 'SELECT COUNT(*) FROM tblCaptureExceptions WHERE UserId = 6') === 0);
captureExceptionSet($db, 6, 'alpha', $tomorrow, '', 1);
$db->query('DELETE FROM tblUsers WHERE Id = 6');
chk('the exception is erased with the account', (int)one($db, 'SELECT COUNT(*) FROM tblCaptureExceptions WHERE UserId = 6') === 0);

/* ===== 4. failure means NO ===== */
echo "4. errors and missing storage\n";
$db->query('DROP TABLE tblCaptureExceptions');
captureExceptionsReady(null, true);
chk('without the table the exception storage is "not ready" and a write is refused (409)', !captureExceptionsReady($db) && captureExceptionSet($db, 3, 'alpha', $tomorrow, '', 1)['status'] === 409);
chk('...while a global admin and a group member are still answered correctly', captureExceptionFor($db, 1, 'alpha', $now)['allowed'] && captureExceptionFor($db, 4, 'alpha', $now)['allowed']);
$db->query('DROP TABLE tblUserGroupMemberships');
userGroupsResetCache();
chk('without the group storage a group member gets nothing (a database error means NOT allowed)', !captureExceptionFor($db, 4, 'alpha', $now)['allowed']);
chk('...and a global admin is still allowed', captureExceptionFor($db, 1, 'alpha', $now)['allowed']);
/* A dead connection: every query throws. The core must answer "no" / "protected", never allow. */
$dead = new mysqli($hh, $us, $pw, $name, $pt);
$dead->close();
chk('a database error means NOT allowed (a closed connection)', captureExceptionFor($dead, 1, 'alpha', $now)['allowed'] === false);
chk('...and no time is told to the app', captureAllowedUntil($dead, 1, 'alpha', $now) === null);
$cache = &captureSongFlagCache(); $cache = [];
chk('...and a song read that fails counts as protected', captureSongFlag($dead, 'T-1') === ['words' => true, 'music' => true]);

/* ===== 5. the emergency pause ===== */
echo "5. the pause\n";
chk('nothing is paused by default (no row means none)', capturePausedHere(static fn(string $k, string $d): string => $d, 'alpha') === false);
chk('a site named in the list is paused', capturePausedHere(static fn(string $k, string $d): string => 'alpha,beta', 'alpha') === true);
chk('a site not named is not paused', capturePausedHere(static fn(string $k, string $d): string => 'alpha,beta', 'production') === false);
chk('"none" pauses nothing', capturePausedHere(static fn(string $k, string $d): string => 'none', 'alpha') === false);
chk('an unreadable setting means NOT paused (protection stays on)', capturePausedHere(static function (string $k, string $d): string { throw new \RuntimeException('x'); }, 'alpha') === false);

/* ===== 6. the end date reader ===== */
echo "6. end dates\n";
chk('a plain date means the end of that UTC day', captureExceptionEndsAtParse(gmdate('Y-m-d', $now + 86400), $now)['value'] === gmdate('Y-m-d', $now + 86400) . ' 23:59:59');
chk('a date and time is accepted', captureExceptionEndsAtParse(gmdate('Y-m-d H:i', $now + 7200), $now)['ok']);
foreach (['12:75', '25:00', '24:01', '12:60', '23:59:60', '23:59:61', '99:99'] as $badClock) {
    chk("an impossible time ($badClock) is refused, not rolled into the next day", !captureExceptionEndsAtParse(gmdate('Y-m-d', $now + 86400) . ' ' . $badClock, $now)['ok'] && !captureExceptionEndsAtParse(gmdate('Y-m-d', $now + 86400) . 'T' . $badClock, $now)['ok']);
}
chk('a good time is still accepted, and the seconds default to :00', captureExceptionEndsAtParse(gmdate('Y-m-d', $now + 86400) . ' 12:45', $now)['value'] === gmdate('Y-m-d', $now + 86400) . ' 12:45:00' && captureExceptionEndsAtParse(gmdate('Y-m-d', $now + 86400) . ' 23:59:59', $now)['ok']);
chk('an impossible date is refused, not rolled forward', !captureExceptionEndsAtParse('2026-13-45', $now)['ok'] && !captureExceptionEndsAtParse(gmdate('Y', $now + 86400) . '-02-31', $now)['ok']);

echo ($fail === 0 ? "\nPASS: capture protection core\n" : "\nFAIL: {$fail} check(s) failed\n");
exit($fail === 0 ? 0 : 1);
