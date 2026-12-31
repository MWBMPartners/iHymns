<?php

declare(strict_types=1);

/**
 * iHymns - deleting an account after 30 days: the real database steps (#2300, plan phase W10)
 * ============================================================================
 *
 * ELI5
 * ----
 * Builds a real copy of the database from schema.sql and runs the real steps on real rows: asking for the
 * 30-day deletion, the daily run, the one-account erase check, the fallback, the move-ahead after a long
 * gap and the administrator's cancel. The rules themselves are in test-account-deletion-rules.php; this
 * file proves the SQL really does what those rules say.
 *
 * Detailed (rule #34): each check was broken on purpose once and watched going red (the mutation list is in
 * the commit that added this file).
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-account-deletion-core.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0 (a gap, never a quiet pass): NOT RUN.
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
$name = 'ihymns_t2300_deletion_core';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

/* The site's own connection helper reads this shared handle, so the real code runs on this database. */
$GLOBALS['_mysqliConnection'] = $db;
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
/* Erasing notes the account in data_share (#2491): keep that out of the repository's own folder. */
define('IHYMNS_DATA_SHARE_DIR', sys_get_temp_dir() . '/ihymns-deletion-core-' . getmypid());
mkdir(IHYMNS_DATA_SHARE_DIR, 0700);
register_shutdown_function(static function (): void {
    @unlink(IHYMNS_DATA_SHARE_DIR . '/erased-accounts.txt');
    @rmdir(IHYMNS_DATA_SHARE_DIR);
});
require_once $web . '/includes/account_deletion_gate.php';
require_once $web . '/includes/maintenance.php';
require_once $web . '/includes/api_tokens.php';
/* Set AFTER the requires: loading db_mysql.php resets the shared handle to null. */
$GLOBALS['_mysqliConnection'] = $db;

/** Make one account with the given deletion state (days relative to now; null = nothing waiting). */
function mk(\mysqli $db, int $id, ?int $requestedDaysAgo, ?int $dueInDays, string $role = 'user', ?string $lastLoginSql = null): void
{
    $req = $requestedDaysAgo === null ? 'NULL' : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$requestedDaysAgo} DAY)";
    $due = $dueInDays === null ? 'NULL' : "DATE_ADD(UTC_TIMESTAMP(), INTERVAL {$dueInDays} DAY)";
    $login = $lastLoginSql ?? 'NULL';
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive, DeletionRequestedAt, DeletionDueAt, LastLoginAt)
                VALUES ({$id}, 'u{$id}', 'User {$id}', 'u{$id}@example.test', 'h', '{$role}', 1, {$req}, {$due}, {$login})");
}
function row(\mysqli $db, int $id): array
{
    return $db->query("SELECT Status, IsActive, DeletionRequestedAt, DeletionDueAt, DeletionReminderSentAt FROM tblUsers WHERE Id = {$id}")->fetch_assoc() ?: [];
}
function setLastRun(\mysqli $db, ?string $sqlExpr): void
{
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = '" . ACCOUNT_DELETION_LAST_RUN_KEY . "'");
    if ($sqlExpr !== null) {
        $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('" . ACCOUNT_DELETION_LAST_RUN_KEY . "', DATE_FORMAT({$sqlExpr}, '%Y-%m-%d %H:%i:%s'))");
    }
}
function reset_users(\mysqli $db): void
{
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    $db->query('DELETE FROM tblApiTokens');
    $db->query('DELETE FROM tblUsers');
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
}

chk('the three deletion columns exist in this database', accountDeletionColumnsReady($db));

echo "\naccountDeletionPurgeOne()\n";
reset_users($db);
mk($db, 1, 31, -1);
chk('an account that is due and idle is erased', accountDeletionPurgeOne($db, 1) === 'erased');
$r = row($db, 1);
chk('...it is a tombstone with nothing waiting', ($r['Status'] ?? '') === 'deleted' && $r['DeletionDueAt'] === null && $r['DeletionRequestedAt'] === null);

reset_users($db);
mk($db, 2, 5, 25);
chk('an account that is not due is skipped and untouched', accountDeletionPurgeOne($db, 2) === 'skipped' && row($db, 2)['DeletionDueAt'] !== null && row($db, 2)['Status'] === 'active');

reset_users($db);
mk($db, 3, 31, -1);
chk('a run that saw a different date than the row now has skips it', accountDeletionPurgeOne($db, 3, '2001-01-01 00:00:00') === 'skipped' && row($db, 3)['Status'] === 'active');

reset_users($db);
mk($db, 4, 31, -1);
$tok = apiTokenMint($db, 4, null, 'password');   /* the sign-in itself cancels a waiting deletion; set the dates again after it */
$db->query("UPDATE tblUsers SET DeletionRequestedAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 31 DAY), DeletionDueAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE Id = 4");
chk('a live sign-in cancels the deletion instead of erasing', accountDeletionPurgeOne($db, 4) === 'cancelled');
chk('...and nothing is waiting any more, the account is intact', row($db, 4)['DeletionDueAt'] === null && row($db, 4)['Status'] === 'active');

reset_users($db);
mk($db, 5, 31, -1, 'user', 'UTC_TIMESTAMP()');
chk('a sign-in after the request cancels the deletion', accountDeletionPurgeOne($db, 5) === 'cancelled' && row($db, 5)['DeletionDueAt'] === null);

reset_users($db);
mk($db, 6, 31, -1, 'global_admin');
chk('the last global administrator is held, not erased', accountDeletionPurgeOne($db, 6) === 'held');
chk('...and is untouched', row($db, 6)['Status'] === 'active' && row($db, 6)['DeletionDueAt'] !== null);

reset_users($db);
mk($db, 7, 31, -1);
$other = new mysqli($hh, $us, $pw, $name, $pt);
$lockName = ACCOUNT_DELETION_ADMIN_LOCK;
$other->query("SELECT GET_LOCK('{$lockName}', 0)")->free();
chk('without the last-administrator lock nothing is touched (answer lock_busy)', accountDeletionPurgeOne($db, 7) === 'lock_busy');
chk('...and is untouched', row($db, 7)['Status'] === 'active' && row($db, 7)['DeletionDueAt'] !== null);
$other->query("SELECT RELEASE_LOCK('{$lockName}')")->free();
$other->close();

echo "\naccountDeletionRunBatch()\n";
reset_users($db);
mk($db, 10, 31, -1);          /* due */
mk($db, 11, 5, 25);           /* waiting, not due */
mk($db, 12, 31, -1);          /* due */
setLastRun($db, 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
$out = accountDeletionRunBatch($db);
chk('the run erases the due accounts only', $out['erased'] === 2 && row($db, 10)['Status'] === 'deleted' && row($db, 12)['Status'] === 'deleted' && row($db, 11)['Status'] === 'active', json_encode($out));
chk('the run records its time', accountDeletionLastRunTs() !== null && abs(accountDeletionLastRunTs() - time()) < 600);

reset_users($db);
mk($db, 20, 31, -1);          /* overdue */
mk($db, 21, 28, 2);           /* due within 7 days */
mk($db, 22, 5, 25);           /* far away */
setLastRun($db, 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 DAY)');
$out = accountDeletionRunBatch($db);
chk('after a long gap nothing is erased', $out['erased'] === 0 && row($db, 20)['Status'] === 'active' && row($db, 21)['Status'] === 'active', json_encode($out));
chk('...every deletion due within the next 7 days is moved to 7 days from now, overdue ones included', $out['gap'] === 2);
$moved = (int)$db->query('SELECT TIMESTAMPDIFF(HOUR, UTC_TIMESTAMP(), DeletionDueAt) FROM tblUsers WHERE Id = 21')->fetch_row()[0];
chk('...so the date is about 7 days ahead', $moved >= 166 && $moved <= 168, (string)$moved);
$far = (int)$db->query('SELECT TIMESTAMPDIFF(DAY, UTC_TIMESTAMP(), DeletionDueAt) FROM tblUsers WHERE Id = 22')->fetch_row()[0];
chk('...and a date further away is left alone', $far >= 24, (string)$far);

reset_users($db);
mk($db, 30, 31, -1);
setLastRun($db, null);
$out = accountDeletionRunBatch($db);
chk('a run with no earlier run erases nothing', $out['erased'] === 0 && row($db, 30)['Status'] === 'active');

reset_users($db);
mk($db, 31, 31, -1);
setLastRun($db, 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
$out = accountDeletionRunBatch($db, 5, true);
chk('a reminders-only run erases nothing', $out['erased'] === 0 && row($db, 31)['Status'] === 'active', json_encode($out));

echo "\naccountDeletionFallbackRun()\n";
reset_users($db);
mk($db, 40, 31, -1);
setLastRun($db, 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 HOUR)');
$fb = accountDeletionFallbackRun($db);
chk('the fallback ran when the last run was over 26 hours ago', is_array($fb), json_encode($fb));
chk('the fallback never erases', row($db, 40)['Status'] === 'active' && ($fb['erased'] ?? 0) === 0);
setLastRun($db, 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
chk('the fallback does nothing when the last run was recent', accountDeletionFallbackRun($db) === null);
setLastRun($db, null);
chk('the fallback never starts the clock', accountDeletionFallbackRun($db) === null);

function setFallbackKey(\mysqli $db, ?string $sqlExpr): void
{
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = '" . ACCOUNT_DELETION_FALLBACK_KEY . "'");
    if ($sqlExpr !== null) {
        $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('" . ACCOUNT_DELETION_FALLBACK_KEY . "', DATE_FORMAT({$sqlExpr}, '%Y-%m-%d %H:%i:%s'))");
    }
}
function lastRunText(\mysqli $db): string
{
    return (string)($db->query("SELECT SettingValue FROM tblAppSettings WHERE SettingKey = '" . ACCOUNT_DELETION_LAST_RUN_KEY . "'")->fetch_row()[0] ?? '');
}
reset_users($db);
mk($db, 41, 31, 2);
setLastRun($db, 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 HOUR)');
setFallbackKey($db, null);
$before = lastRunText($db);
$fb1 = accountDeletionFallbackRun($db);
chk('a fallback run leaves the daily run\'s time unchanged', is_array($fb1) && lastRunText($db) === $before, json_encode($fb1));
chk('...and takes its own turn instead', (string)$db->query("SELECT SettingValue FROM tblAppSettings WHERE SettingKey = '" . ACCOUNT_DELETION_FALLBACK_KEY . "'")->fetch_row()[0] !== '');
chk('a second fallback in the same day does not run', accountDeletionFallbackRun($db) === null && lastRunText($db) === $before);
setFallbackKey($db, 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 HOUR)');
accountDeletionFallbackRun($db);
chk('...and a later one still leaves the daily run\'s time unchanged', lastRunText($db) === $before);

reset_users($db);
mk($db, 42, 40, -1);
mk($db, 43, 5, 3);
setLastRun($db, 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 8 DAY)');
$dueBefore = (string)row($db, 43)['DeletionDueAt'];
setFallbackKey($db, null);
$fbGap = accountDeletionFallbackRun($db);
setFallbackKey($db, 'DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 HOUR)');
$fbGap2 = accountDeletionFallbackRun($db);
chk('with the daily job stopped for 8 days the fallback does nothing and moves no date', $fbGap === null && $fbGap2 === null && (string)row($db, 43)['DeletionDueAt'] === $dueBefore && row($db, 42)['Status'] === 'active');
$real = accountDeletionRunBatch($db);
chk('then a real run triggers the long-gap guard and erases nothing', $real['gap'] >= 1 && $real['erased'] === 0 && row($db, 42)['Status'] === 'active', json_encode($real));

echo "\naccountDeletionGraceFlow()\n";
reset_users($db);
mk($db, 50, null, null);
$g = accountDeletionGraceFlow($db, 50);
chk('asking for 30 days schedules it', $g['status'] === 200 && $g['new'] === true && ($g['body']['scheduled'] ?? false) === true && row($db, 50)['DeletionDueAt'] !== null, json_encode($g));
$days = (int)$db->query('SELECT TIMESTAMPDIFF(DAY, UTC_TIMESTAMP(), DeletionDueAt) FROM tblUsers WHERE Id = 50')->fetch_row()[0];
chk('...about 30 days ahead', $days >= 29 && $days <= 30, (string)$days);
$g2 = accountDeletionGraceFlow($db, 50);
chk('asking again keeps the same date and is not new', $g2['status'] === 200 && $g2['new'] === false && $g2['body']['deletionDueAt'] === $g['body']['deletionDueAt']);
chk('nothing is erased by asking', row($db, 50)['Status'] === 'active');
chk('no sign-in is left after asking', (int)$db->query('SELECT COUNT(*) FROM tblApiTokens WHERE UserId = 50')->fetch_row()[0] === 0);

echo "\naccountDeletionAdminCancel() and the move-ahead helpers\n";
reset_users($db);
mk($db, 60, 5, 25);
mk($db, 61, null, null);
$c = accountDeletionAdminCancel($db, 60, 1, 'asked by the person');
chk('the administrator cancel clears a waiting deletion', $c['ok'] && $c['cancelled'] && row($db, 60)['DeletionDueAt'] === null, json_encode($c));
chk('a missing reason is refused', accountDeletionAdminCancel($db, 60, 1, 'x')['status'] === 400);
chk('an account with nothing waiting answers 409', accountDeletionAdminCancel($db, 61, 1, 'asked by the person')['status'] === 409);
chk('an unknown account answers 404', accountDeletionAdminCancel($db, 999, 1, 'asked by the person')['status'] === 404);

reset_users($db);
mk($db, 70, 5, 25);
chk('move-everything-back moves every waiting date to 30 days from now', accountDeletionPushAllBack($db) === 1);

$db->query("DROP DATABASE IF EXISTS `{$name}`");
echo "\n" . ($fail === 0 ? 'ALL PASS' : "$fail FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
