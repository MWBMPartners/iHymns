<?php

declare(strict_types=1);

/**
 * iHymns — clean-up: very long or odd log text must never stop the run, and the dry run must equal the real run
 * (#2401 fourth and fifth checks)
 *
 * Without a database (always runs):
 *   P. The PHP email finder: accented addresses, bounded time on long unbroken text, give-up means "remove the whole
 *      string", and a source check that no SQL pattern reads user text and each step keeps its transaction.
 * With a database (a real copy built from schema.sql):
 *   S1. Long unbroken text (the earlier cases).   S3. Small items.
 *   S4. `a@` + 400,000 letters, accented addresses and a long set-list path through the REAL run; dry-run counts equal real-run counts.
 *   S5. A record line that cannot be saved leaves that step's rows untouched, for every kind of step.
 *   S6. A non-ASCII Referer, browser label and path are still saved (a cut inside a character used to lose the line).
 *   S7. A set-list path with the first or second slash written %2F is cleaned.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-activity-log-retention-slow.php
 *
 * Without IHYMNS_TEST_DSN the database part prints SKIP loudly and exits 0 (NOT RUN, a gap and never a pass).
 * It touches only a throw-away database it creates and drops itself.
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

/* ---- P. the PHP finder (no database needed) -------------------------------------------------------------------- */
echo "\nP. the PHP email finder\n";
require_once $web . '/includes/activity_log_retention.php';
foreach (['josé@b.co', 'a@bücher.de', 'ß@x.org', 'pat.o@example.test'] as $addr) {
    chk("P1: '{$addr}' is found and removed", activityLogRetentionTextLooksLikeEmail($addr) && !str_contains(_activityLogRetentionScrubText("hi {$addr} ok"), '@') && str_starts_with(_activityLogRetentionScrubText("hi {$addr} ok"), 'hi [removed] ok'));
}
chk('P1b: the same addresses are found inside JSON written with escapes (as json_encode writes them)', activityLogRetentionDetailsLookLikeEmail(json_encode(['n' => 'x josé@b.co'])) && activityLogRetentionDetailsLookLikeEmail(json_encode(['n' => 'a@bücher.de'])) && activityLogRetentionDetailsLookLikeEmail(json_encode(['ß@x.org' => 1])));
chk('P1c: text with no email is left alone', !activityLogRetentionTextLooksLikeEmail('Amazing grace @ home, 3 @ 5') && _activityLogRetentionScrubText('Amazing grace @ home') === 'Amazing grace @ home');
chk('P1d: two addresses and a run that touches are each replaced', _activityLogRetentionScrubText('a@b.co and c@d.org') === '[removed] and [removed]' && _activityLogRetentionScrubText('a@b.co@c.de') === '[removed]');
$timed = static function (string $text): array { $t = microtime(true); $r = _activityLogRetentionScrubText($text); $l = activityLogRetentionTextLooksLikeEmail($text); return [microtime(true) - $t, $r, $l]; };
[$d1] = $timed(str_repeat('a', 99000) . '@x');
[$d2, $r2] = $timed('a@' . str_repeat('a', 99900));
[$d3] = $timed(str_repeat('a@a.1', 19000));
[$d4] = $timed(str_repeat('é.', 49000) . '@');
[$d5] = $timed('x@' . str_repeat('.a', 49000));
chk('P2: long unbroken text just under the limit is scanned in well under a second (no growth with the square of the length)', max($d1, $d2, $d3, $d4, $d5) < 1.0, json_encode([$d1, $d2, $d3, $d4, $d5]));
chk('P2b: and a long run with no ending (no dot and letters) is left as it is', $r2 === 'a@' . str_repeat('a', 99900));
[$d6, $r6, $l6] = $timed('a@' . str_repeat('a', 400000));
chk('P3: a text over the limit that holds an at-sign is removed whole and fast, never scanned', $r6 === '[removed]' && $l6 === true && $d6 < 1.0);
chk('P3b: a long text with no at-sign is neither removed nor slow', ($x = $timed(str_repeat('abcdefghij', 100000)))[1] === str_repeat('abcdefghij', 100000) && $x[2] === false && $x[0] < 1.0);
chk('P4: bytes that are not valid text and hold an at-sign: the whole string is removed', _activityLogRetentionScrubText("a\xFF b@c.de") === '[removed]');
/* The matcher's own limit, in a fresh PHP process (a pattern already compiled here would ignore the new limit). */
$gaveUp = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d pcre.jit=0 -d pcre.backtrack_limit=3 -r '
    . escapeshellarg('require ' . var_export($web . '/includes/activity_log_retention.php', true) . '; echo _activityLogRetentionScrubText(str_repeat("word ", 50) . "pat@example.test and more words after it");'));
chk('P5: when the matcher itself gives up (its work limit), the whole string is removed (never kept unchecked)', $gaveUp === '[removed]', $gaveUp);
chk('P5b: Details that is not JSON and holds an at-sign over the limit is replaced by the marker; one with no email is left', activityLogRetentionScrubEmailDetails('{ ' . str_repeat('a', 200000) . '@') === [ACTIVITY_LOG_RETENTION_UNREADABLE_MARKER, true] && activityLogRetentionScrubEmailDetails('not json, no email here {') === null);
$srcR = (string)file_get_contents($web . '/includes/activity_log_retention.php');
$code = '';
foreach (token_get_all($srcR) as $tk) { if (is_array($tk) && in_array($tk[0], [T_COMMENT, T_DOC_COMMENT], true)) { continue; } $code .= is_array($tk) ? $tk[1] : $tk; }
$codeNoReady = (string)preg_replace('/function activityLogRetentionServerReady\(.*?(?=function activityLogRetentionRun)/s', '', $code);
chk('P6: no SQL pattern (REGEXP) is left anywhere in the clean-up except the one version check', preg_match('/\\bREGEXP\\b/', $codeNoReady) !== 1 && !str_contains($codeNoReady, 'REGEXP_REPLACE(') && str_contains($code, 'REGEXP_REPLACE'));
foreach (['_activityLogRetentionBatched', '_activityLogRetentionPhpPass', '_activityLogRetentionAccountPass', '_activityLogRetentionSetlistPass'] as $fnName) {
    $rf = new ReflectionFunction($fnName);
    $body = implode("\n", array_slice(explode("\n", $srcR), $rf->getStartLine() - 1, $rf->getEndLine() - $rf->getStartLine() + 1));
    chk("P7: {$fnName} saves each step and its record line in one transaction (begin, commit, rollback)", str_contains($body, 'begin_transaction') && str_contains($body, '->commit()') && str_contains($body, '->rollback()'));
}
chk('P8: the set-list path pattern starts at a fixed word and its repeats are possessive', str_starts_with(ACTIVITY_LOG_RETENTION_SETLIST_PATH_PATTERN, '#(?:/|%2f)setlist') && substr_count(ACTIVITY_LOG_RETENTION_SETLIST_PATH_PATTERN, '++') === 3);
$tSl = microtime(true);
$slOut = activityLogRetentionSetlistClean('/setlist/shared' . str_repeat('/', 90000) . '[') . activityLogRetentionSetlistClean(str_repeat('/setlist/', 10000)) . activityLogRetentionSetlistClean(str_repeat('/', 90000));
chk('P8b: long runs of slashes are handled fast by the set-list cleaner', microtime(true) - $tSl < 1.0 && activityLogRetentionSetlistClean('/setlist%2Fshared%2Fabc123') === '/setlist/shared/[token]' && activityLogRetentionSetlistClean('x' . str_repeat('/', 200000) . 'setlist') === '[removed]');
$tLs = microtime(true);
$ls = activityLogScrubPath(str_repeat('/', 300000)) . activityLogScrubPath(str_repeat('/setlist/', 30000));
chk('P9: the live log\'s own path cleaner is also fast on long slash runs, and cleans an encoded first slash', microtime(true) - $tLs < 1.0 && activityLogScrubPath('/setlist%2Fshared%2Fabc') === '/setlist%2Fshared%2F[token]' && activityLogScrubPath('/setlist%2Fshared/abc') === '/setlist%2Fshared/[token]');

/* m3: separate accent marks and non-Latin scripts */
foreach (["jose\u{0301}@b.co", "नमस्ते@b.co", "x@y.भारत", "a@b.कॉम"] as $addr) {
    chk("P10: '{$addr}' (combining mark or non-Latin script) is found and removed", activityLogRetentionTextLooksLikeEmail("hi {$addr} ok") && str_starts_with(_activityLogRetentionScrubText("hi {$addr} ok"), 'hi [removed] ok'), _activityLogRetentionScrubText("hi {$addr} ok"));
}
/* m5: a very long run of slashes after /setlist/shared must not empty the text */
$m5 = '/setlist/shared' . str_repeat('/', 16500) . 'x';
chk('P11: the live log path cleaner keeps a text with 16,500 slashes after /setlist/shared (never empty)', activityLogScrubPath($m5) !== '' && strlen(activityLogScrubPath($m5)) > 0, (string)strlen(activityLogScrubPath($m5)));
chk('P11b: it cleans a first slash written %2F (both clean-up patterns)', activityLogScrubPath('%2Fsetlist%2Fshared%2Fabc123') === '%2Fsetlist%2Fshared%2F[token]' && !str_contains(activityLogRetentionSetlistClean('%2Fsetlist%2Fshared%2Fabc123'), 'abc123') && !str_contains(activityLogRetentionSetlistClean('%2fsetlist/shared/abc123'), 'abc123'));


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
$name = 'ihymns_t2401_log_slow';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

define('DB_HOST', $hh); define('DB_USER', $us); define('DB_PASS', $pw); define('DB_NAME', $name); define('DB_PORT', $pt);
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/activity_log.php';
require_once $web . '/includes/activity_log_retention.php';
$GLOBALS['_mysqliConnection'] = $db;

function one(\mysqli $db, string $sql): mixed { $r = $db->query($sql)->fetch_row(); return $r[0] ?? null; }

/* ---- S1. Long unbroken text must neither stop the run nor leave a secret behind ---------------------------------- */
echo "\nS1. long unbroken text (MySQL 8 gives up on slow text patterns: 'Timeout exceeded in regular expression match')\n";
$db->query('DELETE FROM tblActivityLog');
$tok = 'abcDEF1234567890abcDEF1234567890';

/* 1. a Referer header with 1,500 slashes, through the real request-line writer */
$_SERVER['REQUEST_URI'] = '/api?page=home';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_REFERER'] = 'https://other.example/' . str_repeat('/', 1500);
$_SERVER['HTTP_USER_AGENT'] = 'TestAgent/1.0';
activityLogWriteRequestLine('api', microtime(true));
$id1 = (int)one($db, 'SELECT MAX(Id) FROM tblActivityLog');
chk('S1.1: the long Referer was written and its stored length is capped', $id1 > 0 && (int)one($db, "SELECT CHAR_LENGTH(Referrer) FROM tblActivityLog WHERE Id = {$id1}") <= 512);
/* an older copy written before the cap existed (full 1,500 slashes), put in directly */
$db->query("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, RequestPath, Referrer, CreatedAt)
            VALUES ('request.success', 'web', '', 'success', NULL, '198.51.100.1', 'A', 'US', '/x', CONCAT('https://other.example/', REPEAT('/', 1500)), DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 200 DAY))");
$idOld = (int)$db->insert_id;

/* 2. a username change with 800 letters, through the real log function (as api.php does) */
$long = str_repeat('a', 800);
logActivity('auth.username_change', 'user', '5', ['reason' => 'invalid_format', 'attempted' => $long], 'failure', null);
$id2 = (int)one($db, 'SELECT MAX(Id) FROM tblActivityLog');
$apiSrc = (string)file_get_contents($web . '/api.php');
chk('S1.2: the username-change lines cap the logged "attempted" text (every place api.php logs it)', substr_count($apiSrc, "'attempted' =>") >= 2 && substr_count($apiSrc, "'attempted' => mb_substr(") === substr_count($apiSrc, "'attempted' =>"));
/* the old shape (before the cap) as already stored */
$db->query("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, CreatedAt)
            VALUES ('auth.username_change', 'user', '5', 'failure', JSON_OBJECT('reason', 'invalid_format', 'attempted', REPEAT('a', 800)), '198.51.100.1', 'A', 'US', DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 200 DAY))");

/* 3. a Details with 10,000 song ids and one over 100 KB, on a song line and on another line */
$ids = implode(',', array_map(static fn(int $i): string => 'CP-' . str_pad((string)$i, 4, '0', STR_PAD_LEFT), range(1, 10000)));
$db->query("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, CreatedAt)
            VALUES ('song.bulk', 'song', 'x', 'success', JSON_OBJECT('ids', '" . $ids . "'), '198.51.100.1', 'A', 'US', DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 200 DAY))");
$db->query("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, CreatedAt)
            VALUES ('other.bulk', 'other', 'x', 'success', JSON_OBJECT('ids', '" . $ids . "', 'path', CONCAT('/setlist/shared/', REPEAT('/', 3000))), '198.51.100.1', 'A', 'US', DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 200 DAY))");
/* 4. one megabyte of unbroken text without an at-sign (the reviewer saw this still time out) */
$db->query("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, CreatedAt)
            VALUES ('song.bulk', 'song', 'y', 'success', JSON_OBJECT('note', REPEAT('abcdefghij', 100000)), '198.51.100.1', 'A', 'US', DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 200 DAY))");
/* real secrets and emails still found next to long runs */
$secretId = (int)$db->query("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, RequestPath, CreatedAt)
            VALUES ('request.success', 'web', '', 'success', NULL, '198.51.100.1', 'A', 'US', '/setlist/shared/{$tok}', DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 5 DAY))") ? $db->insert_id : 0;
$emailId = (int)$db->query("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, CreatedAt)
            VALUES ('song.update', 'song', 'z', 'success', JSON_OBJECT('note', CONCAT(REPEAT('a', 600), ' pat@example.test')), '198.51.100.1', 'A', 'US', DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 200 DAY))") ? $db->insert_id : 0;

$t0 = microtime(true);
$dry = activityLogRetentionRun($db, false);
chk('S1.5: the dry run finishes without error on the long rows', $dry['error'] === null && $dry['refused'] === null, (string)($dry['error'] ?? ''));
$run = activityLogRetentionRun($db, true);
chk('S1.6: the real run finishes without error on the long rows', $run['error'] === null && $run['refused'] === null, (string)($run['error'] ?? ''));
chk('S1.7: and quickly (under 20 seconds in all)', microtime(true) - $t0 < 20, (string)round(microtime(true) - $t0, 1));
chk('S1.8: the set-list secret next to the long rows is still removed', !str_contains((string)one($db, "SELECT RequestPath FROM tblActivityLog WHERE Id = {$secretId}"), $tok));
chk('S1.9: the email next to a long run is still replaced', !str_contains((string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$emailId}"), 'pat@example'));
chk('S1.10: a second run finds nothing more to do', ($again = activityLogRetentionRun($db, true))['error'] === null && $again['accountRows'] === 0 && $again['tokenRows'] === 0 && $again['emailTextRows'] === 0, json_encode($again));


echo "\nS3. small items from the fourth review (a, b, c, d)\n";
$db->query('DELETE FROM tblActivityLog'); $db->query('DELETE FROM tblActivityLogRetentionRuns');
/* a: a song line with only an email in it is counted once (the email step), not also by the account step */
$song = (int)$db->query("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, CreatedAt)
            VALUES ('song.update', 'song', 'q', 'success', JSON_OBJECT('note', 'mail me at pat@example.test'), '198.51.100.1', 'A', 'US', DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 200 DAY))") ? $db->insert_id : 0;
$d = activityLogRetentionRun($db, false);
chk('S3.a: the account step does not count a song line that only holds an email', $d['accountRows'] === 0 && $d['emailTextRows'] === 1, json_encode([$d['accountRows'], $d['emailTextRows']]));
$r = activityLogRetentionRun($db, true);
chk('S3.a: and no account-step record line is written for it', (int)one($db, "SELECT COUNT(*) FROM tblActivityLogRetentionRuns WHERE ChangeKind = 'account_data_blanked'") === 0 && $r['error'] === null);
/* b: accented letters and a literal backslash-u0040 */
$res = activityLogRetentionScrubEmailDetails('{"a":"write to jos\u00e9@b.co now","b":"x\\\\u0040y.org","c":"keep"}');
chk('S3.b: an accented address (josé@b.co) is removed and the other text kept', $res !== null && !str_contains($res[0], 'jos') && !str_contains($res[0], 'b.co') && str_contains($res[0], '"keep"'), (string)($res[0] ?? 'null'));
chk('S3.b: a literal backslash-u0040 address is removed too', $res !== null && !str_contains($res[0], 'y.org'), (string)($res[0] ?? 'null'));
/* c: counts are added after each saved batch, so a later failure still reports them */
$srcR = (string)file_get_contents($web . '/includes/activity_log_retention.php');
chk('S3.c: every step helper adds to the summary count as soon as a batch is saved', substr_count($srcR, '$counter = $total;') === 4 && str_contains($srcR, "\$summary['accountRows'])") && str_contains($srcR, "\$summary['tokenRows'])"));
/* d: wording by mode, REFUSED heading */
$ref = ['mode' => 'dry-run', 'accountDays' => 90, 'ipDays' => 90, 'accountRows' => 0, 'queryRows' => 0, 'tokenRows' => 0, 'ipRows' => 0, 'ipByCountry' => [], 'emailTextRows' => 0, 'unreadableRows' => 0, 'errorReportRows' => 0, 'regions' => [], 'recordReady' => true, 'refused' => 'x', 'error' => null];
chk('S3.d: a refused run is headed REFUSED, not DRY RUN or APPLIED', str_contains(activityLogRetentionSummaryText($ref), 'REFUSED (nothing changed)') && !str_contains(activityLogRetentionSummaryText($ref), ': DRY RUN'));
chk('S3.d: the failure message differs by mode (a dry run never says "steps finished before it are saved")', str_contains($srcR, "'The dry run stopped part-way"));

echo "\nS4. very long and accented text through the REAL run (a@ + 400,000 letters; josé@b.co); dry-run counts equal real-run counts\n";
$db->query('DELETE FROM tblActivityLog'); $db->query('DELETE FROM tblActivityLogRetentionRuns');
$ins = $db->prepare("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, RequestPath, Referrer, CreatedAt)
                     VALUES (?, ?, ?, 'success', ?, '198.51.100.1', 'A', 'US', ?, NULL, DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY))");
$add = static function (string $action, string $type, string $eid, ?string $details, ?string $path = null, int $age = 200) use ($ins, $db): int {
    $ins->bind_param('sssssi', $action, $type, $eid, $details, $path, $age);
    $ins->execute();
    return (int)$db->insert_id;
};
$longAt = 'a@' . str_repeat('a', 400000);
$q = [];
$q['memberAdd'] = $add('api.org_admin.member_add', 'organisation', '3', json_encode(['identifier' => $longAt, 'reason' => 'x']));
$q['songLong']  = $add('song.update', 'song', 'L', json_encode(['note' => $longAt, 'keep' => 'yes']));
$q['otherJose'] = $add('other.thing', 'other', 'o1', json_encode(['n' => 'mail josé@b.co now']));
$q['otherBuch'] = $add('other.thing', 'other', 'o2', json_encode(['n' => 'a@bücher.de']));
$q['otherSz']   = $add('other.thing', 'other', 'o3', json_encode(['n' => 'ß@x.org']));
$q['songJose']  = $add('song.update', 'song', 's1', json_encode(['n' => 'write to josé@b.co please', 'keep' => 'yes']));
$q['entityJose'] = $add('auth.login', 'auth', 'josé@b.co', json_encode(['reason' => 'wrong_password']));
$q['plainLong'] = $add('song.bulk', 'song', 'P', json_encode(['note' => str_repeat('abcdefghij', 100000)]));
$q['young']     = $add('other.thing', 'other', 'y1', json_encode(['n' => 'pat@example.test']), null, 5);
$q['exempt']    = $add('lyrics.enrichment_orphaned', 'other', 'e1', json_encode(['n' => 'sing@example.test']));
$q['slLong']    = $add('request.success', 'web', '', json_encode(['path' => '/setlist/shared' . str_repeat('/', 400000) . '[']), '/x');
$q['slEnc']     = $add('request.success', 'web', '', null, '/setlist%2Fshared%2F' . $tok, 5);
$q['slEnc2']    = $add('request.success', 'web', '', json_encode(['path' => '/setlist/shared%2F' . $tok]), '/ok', 5);
$beforeDry = (string)one($db, "SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', Id, IFNULL(EntityId,''), IFNULL(RequestPath,''), MD5(IFNULL(CAST(Details AS CHAR),''))) ORDER BY Id)) FROM tblActivityLog");
$tS4 = microtime(true);
$dry4 = activityLogRetentionRun($db, false);
$afterDry = (string)one($db, "SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', Id, IFNULL(EntityId,''), IFNULL(RequestPath,''), MD5(IFNULL(CAST(Details AS CHAR),''))) ORDER BY Id)) FROM tblActivityLog");
chk('S4.1: the dry run finishes without error, changes nothing and writes no record', $dry4['error'] === null && $dry4['refused'] === null && $beforeDry === $afterDry && (int)one($db, 'SELECT COUNT(*) FROM tblActivityLogRetentionRuns') === 0, (string)($dry4['error'] ?? ''));
$real4 = activityLogRetentionRun($db, true);
chk('S4.2: the real run finishes without error, in under 30 seconds', $real4['error'] === null && $real4['refused'] === null && microtime(true) - $tS4 < 30, (string)($real4['error'] ?? '') . ' ' . round(microtime(true) - $tS4, 1));
$sameCounts = true; $diff = [];
foreach (['accountRows', 'emailTextRows', 'tokenRows', 'queryRows', 'errorReportRows', 'unreadableRows', 'ipRows'] as $k) { if ($dry4[$k] !== $real4[$k]) { $sameCounts = false; $diff[$k] = [$dry4[$k], $real4[$k]]; } }
chk('S4.3: the dry-run counts equal the real-run counts (every kind of step)', $sameCounts, json_encode($diff));
chk('S4.3b: and the counts are the ones expected (account 5, song text 2, set-list 3)', $real4['accountRows'] === 5 && $real4['emailTextRows'] === 2 && $real4['tokenRows'] === 3, json_encode([$real4['accountRows'], $real4['emailTextRows'], $real4['tokenRows']]));
$det = static fn(int $id): string => (string)one($db, "SELECT CAST(Details AS CHAR) FROM tblActivityLog WHERE Id = {$id}");
chk('S4.4: the member-add line with a@ + 400,000 letters holds no long text any more', !str_contains($det($q['memberAdd']), 'aaaaaaaa') && $det($q['memberAdd']) !== '');
chk('S4.5: the song line with the same long text (over the limit, holds an at-sign) is removed whole, without being loaded', !str_contains($det($q['songLong']), 'aaaaaaaa') && $det($q['songLong']) !== '');
foreach (['otherJose' => 'josé', 'otherBuch' => 'bücher', 'otherSz' => 'x.org', 'songJose' => 'josé'] as $key => $needle) {
    chk("S4.6: accented address ({$key}) is removed in a REAL run", !str_contains($det($q[$key]), $needle) && !str_contains($det($q[$key]), '@'), $det($q[$key]));
}
chk('S4.7: an accented address typed as an EntityId is cleared', (string)one($db, "SELECT EntityId FROM tblActivityLog WHERE Id = {$q['entityJose']}") === '');
chk('S4.8: long text with no at-sign, a young line and a lyric-orphan line are untouched', strlen($det($q['plainLong'])) > 1000000 && str_contains($det($q['young']), 'pat@example.test') && str_contains($det($q['exempt']), 'sing@example.test'));
chk('S4.9: the set-list paths are cleaned (long path removed whole, encoded slashes cleaned, secret gone)', !str_contains($det($q['slLong']), '////') && !str_contains((string)one($db, "SELECT RequestPath FROM tblActivityLog WHERE Id = {$q['slEnc']}"), $tok) && !str_contains($det($q['slEnc2']), $tok));
$again4 = activityLogRetentionRun($db, true);
chk('S4.10: a second run finds nothing to do', $again4['error'] === null && $again4['accountRows'] === 0 && $again4['emailTextRows'] === 0 && $again4['tokenRows'] === 0, json_encode($again4));
chk('S4.11: every changed step has a record line (account, song text, set-list)', (int)one($db, "SELECT COUNT(DISTINCT ChangeKind) FROM tblActivityLogRetentionRuns WHERE ChangeKind IN ('account_data_blanked','email_text_replaced','set_list_secret_removed')") === 3);

echo "\nS5. a record line that cannot be saved leaves that step's rows untouched (one case for each kind of step)\n";
$kinds = [
    'account_data_blanked'        => static fn() => $add('auth.login', 'auth', 'pat@example.test', json_encode(['reason' => 'wrong_password'])),
    'email_text_replaced'         => static fn() => $add('song.update', 'song', 'k1', json_encode(['n' => 'pat@example.test'])),
    'query_words_removed'         => static fn() => $add('request.success', 'web', '', json_encode(['query' => 'love divine'])),
    'set_list_secret_removed'     => static fn() => $add('request.success', 'web', '', null, '/setlist/shared/' . $tok),
    'error_report_secret_removed' => static fn() => $add('client.jserror', 'client', 'abc', json_encode(['message' => 'failed at /setlist/shared/' . $tok, 'line' => 3])),
];
foreach ($kinds as $kind => $make) {
    $db->query('DELETE FROM tblActivityLog'); $db->query('DELETE FROM tblActivityLogRetentionRuns');
    $rid = $make();
    $snap = static fn(): string => (string)one($db, "SELECT CONCAT_WS('|', IFNULL(EntityId,''), IFNULL(RequestPath,''), IFNULL(CAST(Details AS CHAR),'')) FROM tblActivityLog WHERE Id = {$rid}");
    $before = $snap();
    $db->query('DROP TRIGGER IF EXISTS trg_t2401_fail');
    $db->query("CREATE TRIGGER trg_t2401_fail BEFORE INSERT ON tblActivityLogRetentionRuns FOR EACH ROW IF NEW.ChangeKind = '{$kind}' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'record cannot be saved'; END IF");
    $res = activityLogRetentionRun($db, true);
    $db->query('DROP TRIGGER IF EXISTS trg_t2401_fail');
    chk("S5: {$kind}: the run stops with an error, and the row is exactly as before (nothing half-saved)", $res['error'] !== null && $snap() === $before && (int)one($db, "SELECT COUNT(*) FROM tblActivityLogRetentionRuns WHERE ChangeKind = '{$kind}'") === 0, (string)($res['error'] ?? 'no error') . ' / ' . $snap());
    $ok = activityLogRetentionRun($db, true);
    chk("S5: {$kind}: once the cause is fixed a new run does the step", $ok['error'] === null && $snap() !== $before && (int)one($db, "SELECT COUNT(*) FROM tblActivityLogRetentionRuns WHERE ChangeKind = '{$kind}'") === 1);
}

echo "\nS6. non-ASCII request details are still saved when they are cut to size (a cut inside a character used to lose the whole line)\n";
$db->query('DELETE FROM tblActivityLog');
$_SERVER['REQUEST_URI'] = '/' . str_repeat('é', 400) . '?x=1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_REFERER'] = 'https://other.example/x' . str_repeat('é', 400);   /* one odd byte in front, so the cut at 512 bytes lands INSIDE a letter (an old plain substr would split it) */
$_SERVER['HTTP_USER_AGENT'] = 'x' . str_repeat('é', 400);   /* same, for the 500-byte cut */
activityLogWriteRequestLine('api', microtime(true));
$row6 = $db->query('SELECT Referrer, RequestPath, UserAgent, OCTET_LENGTH(Referrer), OCTET_LENGTH(RequestPath), OCTET_LENGTH(UserAgent) FROM tblActivityLog ORDER BY Id DESC LIMIT 1')->fetch_row();
chk('S6.1: the line was saved, each cut text is valid and within its limit, and none ends in half a character', $row6 !== null && mb_check_encoding((string)$row6[0], 'UTF-8') && mb_check_encoding((string)$row6[1], 'UTF-8') && mb_check_encoding((string)$row6[2], 'UTF-8') && (int)$row6[3] <= 512 && (int)$row6[4] <= 512 && (int)$row6[5] <= 500, json_encode($row6));
$srcAl = (string)file_get_contents($web . '/includes/activity_log.php');
chk('S6.2: the cuts in activity_log.php use mb_strcut (never substr) on user-controlled text', substr_count($srcAl, 'mb_strcut(') >= 9 && !preg_match('/substr\(\$referrerClean|substr\(\(string\)\(\$_SERVER\[\'HTTP_USER_AGENT|substr\(activityLogScrubPath/', $srcAl));

echo "\nS7. set-list path with the slash written %2F (the real run, rows of any age)\n";
$db->query('DELETE FROM tblActivityLog'); $db->query('DELETE FROM tblActivityLogRetentionRuns');
$p7 = $add('request.success', 'web', '', null, '/setlist%2Fshared%2F' . $tok, 5);
$p8 = $add('request.success', 'web', '', json_encode(['path' => '/setlist%2fshared/' . $tok]), '/ok', 300);
$r7 = activityLogRetentionRun($db, true);
chk('S7: both rows are cleaned and the run reports it', $r7['error'] === null && $r7['tokenRows'] === 2 && !str_contains((string)one($db, "SELECT RequestPath FROM tblActivityLog WHERE Id = {$p7}"), $tok) && !str_contains($det($p8), $tok));

echo "\nS8. one old line over 256 KB among 20,000 recent lines must not stop a step ('Out of sort memory' on MySQL 8.0/8.4 when the server sorts whole rows)\n";
$srvVer = (string)one($db, 'SELECT VERSION()');
echo "      server: {$srvVer}\n";
$bigText = str_repeat('a', 300000) . ' a@b.co';
$fill = static function (int $recent) use ($db): void {
    $db->query('DELETE FROM tblActivityLog'); $db->query('DELETE FROM tblActivityLogRetentionRuns');
    for ($i = 0; $i < $recent; $i += 1000) {
        $vals = [];
        for ($j = 0; $j < 1000 && $i + $j < $recent; $j++) {
            $vals[] = "('request.success', 'web', '', 'success', JSON_OBJECT('k', " . ($i + $j) . "), '198.51.100.1', 'A', 'US', UTC_TIMESTAMP(6))";
        }
        $db->query("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, CreatedAt) VALUES " . implode(',', $vals));
    }
};
$insBig = $db->prepare("INSERT INTO tblActivityLog (Action, EntityType, EntityId, Result, Details, IpAddress, UserAgent, Country, CreatedAt)
                        VALUES (?, ?, 'big', 'success', ?, '198.51.100.1', 'A', 'US', DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 400 DAY))");
$cases = [
    'account step (500 small old lines plus the big one)' => ['other.thing', 'other', 1, 500, 'accountRows'],
    'song-line step'                                      => ['song.update', 'song', 1, 0, 'emailTextRows'],
    'error-report step (40 big lines)'                    => ['client.jserror', 'client', 40, 0, 'errorReportRows'],
];
foreach ($cases as $label => [$act, $type, $nBig, $nSmall, $key]) {
    $fill(20000);
    $msg = $act === 'client.jserror' ? '/setlist/shared/' . $tok . ' ' . str_repeat('a', 300000) : $bigText;   /* no at-sign here, so only the error-report step handles these */
    $bigIds = [];
    for ($i = 0; $i < $nBig; $i++) {
        $d = json_encode(['note' => $msg, 'message' => $msg], JSON_UNESCAPED_SLASHES);
        $insBig->bind_param('sss', $act, $type, $d);
        $insBig->execute();
        $bigIds[] = (int)$db->insert_id;
    }
    for ($i = 0; $i < $nSmall; $i++) {
        $d = json_encode(['note' => "small {$i} x@y.zz"]);
        $insBig->bind_param('sss', $act, $type, $d);
        $insBig->execute();
    }
    $dryS = activityLogRetentionRun($db, false);
    chk("S8 {$label}: the dry run finishes without error", $dryS['error'] === null && $dryS['refused'] === null, (string)($dryS['error'] ?? ''));
    $realS = activityLogRetentionRun($db, true);
    chk("S8 {$label}: the real run finishes without error", $realS['error'] === null && $realS['refused'] === null, (string)($realS['error'] ?? ''));
    chk("S8 {$label}: the dry-run count is never lower than the real-run count (both found the lines)", $dryS[$key] >= $realS[$key] && $realS[$key] >= $nBig, json_encode([$dryS[$key], $realS[$key]]));
    $left = (int)one($db, "SELECT COUNT(*) FROM tblActivityLog WHERE CAST(Details AS CHAR) LIKE '%aaaaaaaaaa%'");
    chk("S8 {$label}: no long text is left behind", $left === 0, (string)$left);
    $againS = activityLogRetentionRun($db, true);
    chk("S8 {$label}: a second run has nothing more to do", $againS['error'] === null && $againS[$key] === 0, json_encode($againS[$key]));
}
chk('S8: every step that reads whole rows by Id forces the primary key (so a large row is never sorted)', substr_count((string)preg_replace('~/\*.*?\*/~s', '', $srcR), 'FORCE INDEX (PRIMARY)') >= 5 && preg_match_all('/SELECT[^;]*?FROM `tblActivityLog`(?! FORCE INDEX)[^;]*?`Id` > \?/s', $srcR) === 0);

$db->query("DROP DATABASE IF EXISTS `{$name}`");
echo "\n" . ($fail === 0 ? 'ALL PASSED' : "{$fail} FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
