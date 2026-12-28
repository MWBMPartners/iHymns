<?php

declare(strict_types=1);

/**
 * iHymns — clean-up: very long unbroken log text must not stop the run (#2401 fourth review, S1)
 *
 * Builds a real copy of the database from schema.sql and checks, on real rows:
 *   A. The per-request log line holds no typed search words and no query or fragment from the Referer.
 *   B. The shortening function (IPv4, IPv6, IPv4-in-IPv6, not an address).
 *   C. A DRY RUN counts and changes nothing (rows and clean-up record both untouched).
 *   D. A real run: account-linked data blanked, typed words cleared, addresses shortened only for the
 *      listed regions or an unknown country, each change with a recorded reason; young rows and
 *      non-personal regions untouched; a second run changes nothing; a run is refused without the record table.
 *   E. The schema.sql mirror of the migration, and the registry probe, name the record table.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-activity-log-retention.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0 (NOT RUN, a gap and never a pass).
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
chk('S3.c: both step helpers add to the summary count as soon as a batch is saved', substr_count($srcR, '$counter = $total;') === 2 && str_contains($srcR, "\$summary['accountRows'])") && str_contains($srcR, "\$summary['tokenRows'])"));
/* d: wording by mode, REFUSED heading */
$ref = ['mode' => 'dry-run', 'accountDays' => 90, 'ipDays' => 90, 'accountRows' => 0, 'queryRows' => 0, 'tokenRows' => 0, 'ipRows' => 0, 'ipByCountry' => [], 'emailTextRows' => 0, 'unreadableRows' => 0, 'errorReportRows' => 0, 'regions' => [], 'recordReady' => true, 'refused' => 'x', 'error' => null];
chk('S3.d: a refused run is headed REFUSED, not DRY RUN or APPLIED', str_contains(activityLogRetentionSummaryText($ref), 'REFUSED (nothing changed)') && !str_contains(activityLogRetentionSummaryText($ref), ': DRY RUN'));
chk('S3.d: the failure message differs by mode (a dry run never says "steps finished before it are saved")', str_contains($srcR, "'The dry run stopped part-way"));

echo "\nS2. mutation: the two patterns must not start with a 'one or more' part\n";
chk('S2.1: the email pattern does not start with a repeating part', !str_starts_with(ACTIVITY_LOG_RETENTION_EMAIL_REGEXP, '[A-Za-z0-9._%+-]+'));
chk('S2.2: the set-list pattern does not start with a repeating part', !str_contains(ACTIVITY_LOG_RETENTION_SETLIST_PATH_REGEXP, '/+setlist'));
chk('S2.3: the email test checks for an at-sign first', str_contains(_activityLogRetentionEmailTest(), "INSTR(CAST(`Details` AS CHAR), '@') > 0"));

$db->query("DROP DATABASE IF EXISTS `{$name}`");
echo "\n" . ($fail === 0 ? 'ALL PASSED' : "{$fail} FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
