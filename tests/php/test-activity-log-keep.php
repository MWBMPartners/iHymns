<?php

declare(strict_types=1);

/**
 * iHymns — how long the activity log is kept (#2522, D-215, D-219)
 *
 * Builds a throw-away database from schema.sql and checks the clean-up on real
 * rows, then one real request through api.php (the clean-up runs after a page).
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-activity-log-keep.php
 *
 * Without IHYMNS_TEST_DSN the database checks print SKIP (NOT RUN, never a pass).
 * IHYMNS_KEEP_TEST_DB names the throw-away database.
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

$_SERVER['SCRIPT_FILENAME'] = 'test';
define('IHYMNS_RESTORE_PAUSE_PATH', sys_get_temp_dir() . '/ih-keep-pause-' . getmypid());
$core = getenv('IHYMNS_KEEP_GUARD_CORE') ?: $web . '/includes/activity_log_keep.php';
require_once $core;

echo "A. nothing else deletes from the activity log\n";
$deleters = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') { continue; }
    $code = '';
    foreach (token_get_all((string)file_get_contents($f->getPathname())) as $t) {
        $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $t[1]) : $t;
    }
    if (preg_match('/\b(DELETE\s+FROM|TRUNCATE(\s+TABLE)?)\s+`?tblActivityLog`?(?![A-Za-z])/i', $code) === 1) {
        $deleters[] = basename($f->getPathname());
    }
}
chk('only activity_log_keep.php deletes lines', $deleters === ['activity_log_keep.php'], implode(', ', $deleters));
$cleanup = (string)file_get_contents($repo . '/appWeb/.sql/cleanup.php');
chk('cleanup.php uses the same function', str_contains($cleanup, 'activityLogKeepTurn('));
chk('restore.php puts the clean-up off after a restore', str_contains((string)file_get_contents($repo . '/appWeb/.sql/restore.php'), 'activityLogKeepAfterRestore($mysql)'));
$hook = (string)file_get_contents($web . '/includes/request_log_start.php');
chk('the request recorder runs a turn, not while paused', preg_match('/if \(!isMaintenanceMode\(\)\) \{[^}]*activityLogKeepTurn\(/s', $hook) === 1);

echo "B. reading the stored choice\n";
$good = static fn(int $d): string => json_encode(['days' => $d, 'by' => 1, 'at' => '2026-01-01 00:00:00', 'start' => '2026-01-02 00:00:00', 'prev' => 0]);
chk('no row = never chosen', activityLogKeepParse(null)['state'] === 'never');
chk('0 days = for ever', activityLogKeepParse($good(0))['state'] === 'forever');
chk('90 days = a period', activityLogKeepParse($good(90))['state'] === 'period');
foreach (['{', '90', '{"days":90}', '{"days":"90","prev":0,"start":"2026-01-01 00:00:00","at":"2026-01-01 00:00:00"}', $good(29), $good(3651), $good(-5)] as $bad) {
    chk("damaged: $bad", activityLogKeepParse($bad)['state'] === 'damaged');
}
chk('29 and 3651 days may not be saved, 30 and 3650 may', !activityLogKeepValidDays(29) && !activityLogKeepValidDays(3651) && activityLogKeepValidDays(30) && activityLogKeepValidDays(3650));

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail === 0 ? 0 : 1);
}
require_once __DIR__ . '/lib/live_http_harness.php';
$name = getenv('IHYMNS_KEEP_TEST_DB') ?: 'ihymns_t2522_keep';
$lh = lh_boot($name);
if ($lh === null) {
    echo "  SKIP  cannot connect - the real-rows checks did NOT run.\n";
    exit($fail === 0 ? 0 : 1);
}
$db = $lh['db'];
register_shutdown_function(static function () use ($lh): void {
    foreach ($lh['procs'] as $p) { if (is_resource($p)) { proc_terminate($p); proc_close($p); } }
});
$other = new mysqli($lh['dsn']['h'], $lh['dsn']['u'], $lh['dsn']['w'], $name, $lh['dsn']['p']);
ini_set('error_log', '/dev/null');

function one(\mysqli $db, string $sql): mixed { $r = $db->query($sql)->fetch_row(); return $r[0] ?? null; }
function line(\mysqli $db, string $age, string $action = 'test.line', string $extraCols = '', string $extraVals = ''): int
{
    $db->query("INSERT INTO tblActivityLog (Action, CreatedAt{$extraCols}) VALUES ('{$action}', DATE_SUB(NOW(6), INTERVAL {$age}){$extraVals})");
    return (int)$db->insert_id;
}
function has(\mysqli $db, int $id): bool { return (int)one($db, "SELECT COUNT(*) FROM tblActivityLog WHERE Id = {$id}") === 1; }
function setRow(\mysqli $db, string $key, ?string $val): void
{
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = '{$key}'");
    if ($val !== null) {
        $v = $db->real_escape_string($val);
        $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('{$key}', '{$v}')");
    }
}
/* A choice whose 24 hours are over. */
function running(\mysqli $db, int $days): void
{
    setRow($db, 'activity_log_keep', json_encode(['days' => $days, 'by' => 1, 'at' => '2026-01-01 00:00:00', 'start' => '2026-01-01 00:00:00', 'prev' => $days]));
    setRow($db, 'activity_log_keep_turn', null);
}
function turn(\mysqli $db, bool $sent = true, bool $any = false, int $batch = ACTIVITY_LOG_KEEP_BATCH, float $secs = ACTIVITY_LOG_KEEP_SECONDS): array
{
    return activityLogKeepTurn($db, $sent, $any, $batch, $secs);
}
function wipe(\mysqli $db): void
{
    $db->query('DELETE FROM tblActivityLog');
    $db->query('DELETE FROM tblActivityLogRetentionRuns');
}

echo "C. no choice deletes nothing\n";
$db->query("SET time_zone = '+05:00'");   /* the server, database and session clocks differ */
$old = line($db, '3000 DAY');
setRow($db, 'activity_log_keep', null);
foreach ([
    'never chosen' => null,
    'for ever' => json_encode(['days' => 0, 'by' => 1, 'at' => '2026-01-01 00:00:00', 'start' => '2026-01-01 00:00:00', 'prev' => 90]),
    'a damaged value' => '{"days":90',
] as $what => $val) {
    setRow($db, 'activity_log_keep', $val);
    $r = turn($db, true, true);
    chk("$what: nothing is deleted", !$r['ran'] && has($db, $old), json_encode($r));
}
setRow($db, 'activity_log_keep', null);
setRow($db, 'activity_log_retention_days', '30');
$r = turn($db, true, true);
chk('a left-over activity_log_retention_days is not a choice', !$r['ran'] && has($db, $old));
chk('...and is read back as a suggestion', activityLogKeepRead($db)['old'] === '30');

echo "D. choosing, waiting, undo\n";
$start = activityLogKeepChoose($db, 365, 7);
$s = activityLogKeepRead($db);
chk('a first period waits 24 hours', $s['pending'] && abs(strtotime($start . ' UTC') - strtotime($s['now'] . ' UTC') - 86400) <= 2, $start . ' ' . $s['now']);
chk('inside the wait nothing is deleted', !turn($db, true, true)['ran'] && has($db, $old));
chk('saving the same number again keeps the start time', activityLogKeepChoose($db, 365, 7) === $start);
chk('undo goes back to for ever', activityLogKeepUndo($db, 7) && activityLogKeepRead($db)['state'] === 'forever' && has($db, $old));
chk('there is nothing more to undo', !activityLogKeepUndo($db, 7));
running($db, 365);
activityLogKeepChoose($db, 90, 7);
$s = activityLogKeepRead($db);
chk('a shorter period waits, and remembers the one in force', $s['pending'] && $s['days'] === 90 && $s['prev'] === 365);
activityLogKeepChoose($db, 180, 7);
chk('still shorter than the one in force: waits too', activityLogKeepRead($db)['pending'] && activityLogKeepRead($db)['prev'] === 365);
chk('undo goes back to the period in force, at once', activityLogKeepUndo($db, 7) && activityLogKeepRead($db)['days'] === 365 && !activityLogKeepRead($db)['pending']);
activityLogKeepChoose($db, 730, 7);
chk('a longer period applies at once', !activityLogKeepRead($db)['pending'] && activityLogKeepRead($db)['days'] === 730);
activityLogKeepChoose($db, 0, 7);
chk('"for ever" applies at once', activityLogKeepRead($db)['state'] === 'forever');
$threw = false;
try { activityLogKeepChoose($db, 10, 7); } catch (\InvalidArgumentException $e) { $threw = true; }
chk('fewer than 30 days is refused', $threw && activityLogKeepRead($db)['state'] === 'forever');

echo "E. the edge of the period, counted lines, the record, what is never touched\n";
wipe($db);
$in   = line($db, '2158 HOUR');   /* 90 days less 2 hours */
$out  = line($db, '2162 HOUR');   /* 90 days and 2 hours */
$live = line($db, '200 DAY', 'test.counted', ', HitCount, LastAt', ', 5, DATE_SUB(NOW(6), INTERVAL 1 DAY)');
$done = line($db, '200 DAY', 'test.counted', ', HitCount, LastAt', ', 5, DATE_SUB(NOW(6), INTERVAL 100 DAY)');
$db->query("INSERT INTO tblActivityLogRetentionRuns (RunAt, ChangeKind, RuleKey, Reason, OlderThanDays, RowsChanged) VALUES ('2000-01-01 00:00:00', 'ip_shortened', 'country_unknown', 'old run', 90, 1)");
$db->query("INSERT INTO tblSongUsageEvents (KeptSongId, UsedAt) VALUES ('MP-1', '2000-01-01 00:00:00')");
running($db, 90);
$r = turn($db);
chk('a line inside the period stays', has($db, $in));
chk('a line past the period goes', !has($db, $out));
chk('a line still being counted stays', has($db, $live));
chk('a counted line last used before the period goes', !has($db, $done));
chk('the turn says what it removed', $r['ran'] && $r['removed'] === 2, json_encode($r));
chk('one record line says so', (int)one($db, "SELECT RowsChanged FROM tblActivityLogRetentionRuns WHERE ChangeKind = 'keep_time_delete'") === 2);
chk('the last clean-up can be read back', (activityLogKeepLastRun($db)['lines'] ?? 0) === 2);
chk('older run history is unchanged', (int)one($db, "SELECT COUNT(*) FROM tblActivityLogRetentionRuns WHERE Reason = 'old run'") === 1);
chk('licence-usage records are unchanged', (int)one($db, 'SELECT COUNT(*) FROM tblSongUsageEvents') === 1);
chk('the next visit inside the hour does nothing', turn($db)['why'] === 'not_due');

echo "F. lines that are the only copy (D-219)\n";
wipe($db);
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash) VALUES (7, 'u7', 'x')");
$details = json_encode(['songId' => 'MP-1', 'translations' => [['Text' => 'kept words', 'SubmittedBy' => 7, 'ApprovedBy' => null]], 'rows' => [['CreatedBy' => '7', 'Note' => 'made "By": 7 hand']]]);
$ids = [];
foreach (['lyrics.enrichment_orphaned', 'song.merge_not_kept', 'import.language_unrecognised', 'migration.song_language_backfill'] as $action) {
    $ids[$action] = line($db, '200 DAY', $action, ', UserId, Details, IpAddress, UserAgent, RequestId, Method, RequestPath, Referrer, Country',
        ", 7, '" . $db->real_escape_string($details) . "', '203.0.113.9', 'Agent', 'abcd', 'POST', '/api', 'https://e.example/', 'GB'");
}
/* As the lyric writer stores it: no account, no address, only an account number inside the details. */
$bare = line($db, '200 DAY', 'lyrics.enrichment_orphaned', ', Details', ", '" . $db->real_escape_string($details) . "'");
$young = line($db, '1 DAY', 'song.merge_not_kept', ', UserId, IpAddress', ", 7, '203.0.113.9'");
running($db, 90);
$r = turn($db);
chk('the lines are kept', count(array_filter($ids, static fn(int $i): bool => has($db, $i))) === 4 && has($db, $bare), json_encode($r));
foreach ($ids as $action => $id) {
    $row = $db->query("SELECT * FROM tblActivityLog WHERE Id = {$id}")->fetch_assoc();
    chk("$action: account, address, browser and request details are emptied",
        $row['UserId'] === null && $row['IpAddress'] === '' && $row['UserAgent'] === '' && $row['RequestId'] === ''
        && $row['Method'] === '' && $row['RequestPath'] === null && $row['Referrer'] === null && $row['Country'] === null, json_encode($row));
    $d = json_decode((string)$row['Details'], true);
    chk("$action: account numbers in the details go, the words stay",
        !isset($d['translations'][0]['SubmittedBy']) && !isset($d['rows'][0]['CreatedBy'])
        && $d['translations'][0]['Text'] === 'kept words' && $d['rows'][0]['Note'] === 'made "By": 7 hand', (string)$row['Details']);
}
chk('the line with only an account number in its details is cleaned too', !str_contains((string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$bare}"), '"SubmittedBy"'));
chk('a young one is untouched', (int)one($db, "SELECT UserId FROM tblActivityLog WHERE Id = {$young}") === 7);
chk('the blanking is recorded', (int)one($db, "SELECT RowsChanged FROM tblActivityLogRetentionRuns WHERE RuleKey = 'keep_time_only_copy'") === 5);
setRow($db, 'activity_log_keep_turn', null);
turn($db);
chk('a second turn changes nothing', (int)one($db, 'SELECT COUNT(*) FROM tblActivityLogRetentionRuns') === 1);

echo "F2. the database picks exactly the lines PHP would change; numbers keep every digit\n";
foreach (['{"SubmittedBy":7}', '{"ApprovedBy":"7"}', '{"ApprovedBy":-1}', '{"v2By": 9}', '{"a":[{"user_id":3}]}', '{"by":3}', '{"AssignedTo":"12"}',
    '{"standby":5}', '{"Hobby":"3"}', '{"CreatedBy":"7th March"}', '{"CreatedBy":7.5}', '{"CreatedBy":null}', '{"xuserId":2}', '{"note":"made \\"By\\": 7 hand"}', '{"By":""}', '{"t":"By"}'] as $doc) {
    wipe($db);
    line($db, '200 DAY', 'song.merge_not_kept', ', Details', ", '" . $db->real_escape_string($doc) . "'");
    $picked = activityLogKeepCount($db, 90)['blank'] === 1;
    $v = json_decode($doc);
    $changes = _activityLogKeepDropAccounts($v);
    chk("same answer: $doc", $picked === $changes, 'database ' . var_export($picked, true) . ', PHP ' . var_export($changes, true));
}
wipe($db);
$numbers = ['123456789012345678901234567890', '-98765432109876543210', '0.1000000000000000055511151231257827', '1.5e400'];
$doc = '{"SubmittedBy":7,"ApprovedBy":123456789012345678901234567890,"n":[' . implode(',', $numbers) . '],"s":"id 42, \\"5\\""}';
$big = line($db, '200 DAY', 'song.merge_not_kept', ', Details', ", '" . $db->real_escape_string($doc) . "'");
running($db, 90);
$stored = (string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$big}");
turn($db);
$after = (string)one($db, "SELECT Details FROM tblActivityLog WHERE Id = {$big}");
chk('the account numbers went', !str_contains($after, 'SubmittedBy') && !str_contains($after, 'ApprovedBy'), $after);
foreach ($numbers as $n) {
    chk("$n is written back as it was", !str_contains($stored, $n) || str_contains($after, $n), $after);
}
chk('text with digits is unchanged', (json_decode($after)->s ?? '') === 'id 42, "5"', $after);
wipe($db);
for ($i = 0; $i < 450; $i++) { line($db, '200 DAY', 'song.merge_not_kept', ', UserId', ', 7'); }
line($db, '200 DAY');
running($db, 90);
$r = turn($db, false);
chk('when the page cannot be sent first: one batch of 200 in all, blanking included', $r['blanked'] === 200 && $r['removed'] === 0 && $r['more'], json_encode($r));
$db->query('DELETE FROM tblUsers WHERE Id = 7');

echo "G. one site at a time, small batches, a large backlog\n";
wipe($db);
$db->query("INSERT INTO tblActivityLog (Action, CreatedAt) VALUES ('test.bulk', DATE_SUB(NOW(6), INTERVAL 400 DAY))");
for ($i = 0; $i < 17; $i++) {
    $db->query('INSERT INTO tblActivityLog (Action, CreatedAt) SELECT Action, CreatedAt FROM tblActivityLog');
}
$all = (int)one($db, 'SELECT COUNT(*) FROM tblActivityLog');
chk('there are over 100,000 old lines', $all > 100000, (string)$all);
running($db, 90);
$r = turn($db, false);
chk('when the page cannot be sent first: one batch of 200', $r['removed'] === 200 && $r['more'], json_encode($r));
$wait = (int)one($db, "SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), SettingValue) FROM tblAppSettings WHERE SettingKey = 'activity_log_keep_turn'");
chk('with a backlog the next turn is a minute away', $wait > 0 && $wait <= 60, (string)$wait);
chk('the other site does not get a turn meanwhile', turn($other)['why'] === 'not_due');
setRow($db, 'activity_log_keep_turn', '2000-01-01 00:00:00');
chk('a turn is claimed once: the second taker of the same value loses',
    _activityLogKeepClaim($db, '2000-01-01 00:00:00', '2001-01-01 00:00:00') && !_activityLogKeepClaim($other, '2000-01-01 00:00:00', '2001-01-01 00:00:00'));
setRow($db, 'activity_log_keep_turn', null);
$t = microtime(true);
$r = turn($db, true, false, 1000, 0.5);
$took = microtime(true) - $t;
chk('a turn stops at its time limit', $r['more'] && $r['removed'] >= 1000 && $r['removed'] < $all && $took < 4, json_encode($r) . " {$took}s");
chk('one record line for the turn', (int)one($db, "SELECT COUNT(*) FROM tblActivityLogRetentionRuns WHERE ChangeKind = 'keep_time_delete' AND RowsChanged = {$r['removed']}") === 1);
$count = activityLogKeepCount($db, 90);
chk('the card can say how many remain', $count['remove'] === $all - 200 - $r['removed'], json_encode($count));
$db->query('DELETE FROM tblActivityLog');

echo "H. when something is wrong, nothing is deleted and nothing breaks\n";
wipe($db);
$old = line($db, '400 DAY');
running($db, 90);
$db->query('CREATE TABLE tblRestoreInProgress (Token CHAR(32) PRIMARY KEY)');
chk('a restore note: nothing deleted', turn($db)['why'] === 'restore' && has($db, $old));
$db->query('DROP TABLE tblRestoreInProgress');
running($db, 90);
$db->query('RENAME TABLE tblActivityLogRetentionRuns TO x_runs');
chk('no record table: nothing deleted', turn($db)['why'] === 'no_record_table' && has($db, $old));
$db->query('RENAME TABLE x_runs TO tblActivityLogRetentionRuns');
running($db, 90);
$db->query("CREATE TRIGGER t_fail BEFORE DELETE ON tblActivityLog FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'");
$r = turn($db);
chk('a failed delete is caught, and no record is left', $r['why'] === 'error' && has($db, $old) && (int)one($db, 'SELECT COUNT(*) FROM tblActivityLogRetentionRuns') === 0, json_encode($r));
$db->query('DROP TRIGGER t_fail');
running($db, 90);
$raw = activityLogKeepRead($db)['raw'];
activityLogKeepChoose($db, 0, 7);
chk('a choice changed during a turn stops the next batch', !_activityLogKeepStillChosen($db, (string)$raw));
$more = false;
chk('...so a delete started with the old choice removes nothing',
    _activityLogKeepDelete($db, _activityLogKeepColumns($db), 90, (string)$raw, 1000, false, microtime(true) + 1, $more) === 0 && has($db, $old));

echo "H2. a restore or a pause that starts during a turn stops the next batch\n";
foreach (['restore note' => 'note', 'pause file' => 'file', 'the caller\'s own hold' => 'held'] as $what => $kind) {
    foreach (['deleting' => 'test.line', 'blanking' => 'song.merge_not_kept'] as $job => $action) {
        wipe($db);
        for ($i = 0; $i < 30; $i++) { line($db, '400 DAY', $action, ', IpAddress', ", '203.0.113.9'"); }
        running($db, 90);
        $calls = 0;
        $held = static function () use (&$calls, $kind, $other): bool {
            if (++$calls < 2) { return false; }
            if ($kind === 'note') { $other->query('CREATE TABLE IF NOT EXISTS tblRestoreInProgress (Token CHAR(32) PRIMARY KEY)'); }
            if ($kind === 'file') { touch(IHYMNS_RESTORE_PAUSE_PATH); }
            return $kind === 'held';
        };
        $r = activityLogKeepTurn($db, true, true, 10, 5.0, $held);
        chk("$what, $job: one batch, then it stops", $r['removed'] + $r['blanked'] === 10, json_encode($r));
        chk("$what, $job: the answer says it stopped early", $r['stopped'] === true, json_encode($r));
        $db->query('DROP TABLE IF EXISTS tblRestoreInProgress');
        @unlink(IHYMNS_RESTORE_PAUSE_PATH);
    }
}
foreach (['the last batch emptied the list' => 10, 'there was nothing old' => 0] as $what => $lines) {
    wipe($db);
    for ($i = 0; $i < $lines; $i++) { line($db, '400 DAY'); }
    running($db, 90);
    $calls = 0;
    $from = $lines === 0 ? 1 : 2;
    $r = activityLogKeepTurn($db, true, true, 10, 5.0, static function () use (&$calls, $from): bool { return ++$calls >= $from; });
    chk("$what: a hold then is not called stopping early", $r['removed'] === $lines && $r['stopped'] === false, json_encode($r));
}
chk('the request recorder asks about maintenance before each batch, read afresh',
    preg_match('/activityLogKeepTurn\([^;]*held: static fn\(\): bool\s*=> isRestorePause\(\) \|\| getAppSettingStrict\(maintenanceSettingKey\(\'maintenance_mode\'\)/s', $hook) === 1);
chk('cleanup.php says when it stopped early', str_contains($cleanup, "\$kept['stopped']"));
chk('cleanup.php passes its own hold to the turn', str_contains($cleanup, 'ACTIVITY_LOG_KEEP_BATCH, 60.0, '));

wipe($db);
$old = line($db, '400 DAY');

echo "I. after an older backup is restored\n";
running($db, 90);
chk('the clean-up is put off', activityLogKeepAfterRestore($db) && activityLogKeepRead($db)['pending'] && !turn($db, true, true)['ran'] && has($db, $old));
chk('...and there is no "undo" that would delete sooner', !activityLogKeepUndo($db, 7));

echo "I2. a change made while a wait is running never starts sooner\n";
running($db, 365);
activityLogKeepAfterRestore($db);
$held = activityLogKeepRead($db)['start'];
$from = activityLogKeepChoose($db, 730, 7);
chk('a longer period after a restore still waits', $from >= $held && activityLogKeepRead($db)['pending'] && !turn($db, true, true)['ran'] && has($db, $old), "$from $held");
activityLogKeepUndo($db, 7);
chk('...and Undo does not start it sooner either', activityLogKeepRead($db)['pending'] && activityLogKeepRead($db)['start'] >= $held && !turn($db, true, true)['ran'] && has($db, $old), json_encode(activityLogKeepRead($db)));
$from = activityLogKeepChoose($db, 90, 7);
chk('a shorter one waits too', $from >= $held && activityLogKeepRead($db)['pending']);
activityLogKeepChoose($db, 0, 7);
chk('"for ever" still applies at once', activityLogKeepRead($db)['state'] === 'forever' && !activityLogKeepRead($db)['pending']);
running($db, 365);
$first = activityLogKeepChoose($db, 90, 7);
$from = activityLogKeepChoose($db, 730, 7);
$s = activityLogKeepRead($db);
chk('a longer choice while a shorter one waits: not before that wait ends, and Undo offered', $from >= $first && $s['pending'] && $s['days'] === 730 && $s['prev'] === 365, json_encode($s));
chk('...Undo gives the period that was in force, at once', activityLogKeepUndo($db, 7) && activityLogKeepRead($db)['days'] === 365 && !activityLogKeepRead($db)['pending']);

echo "J. a real request (the clean-up runs after the page)\n";
$db->query("SET time_zone = 'SYSTEM'");
wipe($db);
$old = line($db, '400 DAY');
running($db, 90);
$ch = @file_get_contents($lh['servers']['alpha'] . '/api.php?action=app_status', false, stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true]]));
chk('the page still answers', is_string($ch) && str_contains($ch, '{'), substr((string)$ch, 0, 200));
for ($i = 0; $i < 30 && has($db, $old); $i++) { usleep(100000); }
chk('the old line was removed by that visit', !has($db, $old));

echo "K. the Settings card: Global Admins only, count, confirm, undo\n";
$tok = lh_seed($lh);
$db->query("UPDATE tblUsers SET Role = 'global_admin' WHERE Id = 2");
/* manage_configuration given to the ordinary admin role too: it still may not see or save this. */
setRow($db, 'entitlements_overrides', json_encode(['manage_configuration' => ['admin', 'global_admin']]));
setRow($db, 'activity_log_keep', null);
setRow($db, 'activity_log_keep_turn', null);
wipe($db);
$old = line($db, '400 DAY');
$page = static fn(string $token, array $o = []): array => lh_page($lh, 'alpha', '/manage/configuration.php', ['cookie' => $token, 'query' => '?topic=security'] + $o);
$save = ['action' => 'save_activity_log_keep', 'activity_log_keep_choice' => '365'];
$r = $page($tok['token']);
chk('an admin with manage_configuration sees the card without the control', $r['status'] === 200 && str_contains($r['raw'], 'id="activity-log-keep"') && !str_contains($r['raw'], 'name="activity_log_keep_choice"'), (string)$r['status']);
$r = $page($tok['token'], ['post' => $save + ['activity_log_keep_confirm' => '365']]);
chk('...and saving is refused (403), with nothing stored', $r['status'] === 403 && activityLogKeepRead($db)['state'] === 'never', (string)$r['status']);
$r = $page($tok['token2']);
chk('a Global Admin sees the control', $r['status'] === 200 && str_contains($r['raw'], 'name="activity_log_keep_choice"'), (string)$r['status']);
$r = $page($tok['token2'], ['post' => $save]);
chk('the first save only shows what would go', str_contains($r['raw'], 'would remove <strong>1</strong>') && activityLogKeepRead($db)['state'] === 'never');
$r = $page($tok['token2'], ['post' => $save + ['activity_log_keep_confirm' => '365']]);
$s = activityLogKeepRead($db);
chk('confirmed: saved, waiting, with an Undo button', $s['days'] === 365 && $s['pending'] && str_contains($r['raw'], 'value="undo_activity_log_keep"'), json_encode($s));
chk('the change line records the previous period', str_contains((string)one($db, "SELECT Details FROM tblActivityLog WHERE EntityId = 'activity_log_keep'"), '"previous_days"'));
chk('the change is logged', (int)one($db, "SELECT COUNT(*) FROM tblActivityLog WHERE EntityId = 'activity_log_keep'") === 1);
$page($tok['token2'], ['post' => ['action' => 'undo_activity_log_keep']]);
chk('Undo works', activityLogKeepRead($db)['state'] === 'forever' && has($db, $old));
$r = $page($tok['token2'], ['post' => ['action' => 'save_activity_log_keep', 'activity_log_keep_choice' => 'own', 'activity_log_keep_days' => '10']]);
chk('10 days is refused', str_contains($r['raw'], 'from 30 to 3650') && activityLogKeepRead($db)['state'] === 'forever');
$r = lh_page($lh, 'alpha', '/manage/activity-log.php', ['cookie' => $tok['token2']]);
chk('the activity log page shows the setting', $r['status'] === 200 && str_contains($r['raw'], 'id="keep-time"') && str_contains($r['raw'], 'Nothing is deleted.'), (string)$r['status']);

$db->query("DROP DATABASE IF EXISTS `{$name}`");
echo $fail === 0 ? "OK\n" : "FAILED: {$fail}\n";
exit($fail === 0 ? 0 : 1);
