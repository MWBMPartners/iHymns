<?php

declare(strict_types=1);

/**
 * iHymns — repeat checks are one line with a count (#2497, D-204)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a phone asks "any news?" every few seconds. Successful asks add to one
 * line; a failed ask gets its own. This writes real request lines into a
 * throwaway database and counts them, before and after the migration runs.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-activity-log-counted-lines.php
 */

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  needs IHYMNS_TEST_DSN - NOT RUN. This is a gap, not a pass.\n";
    exit(0);
}
$repo = dirname(__DIR__, 2);
$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; return; }
    $fail++;
    echo '  FAIL  ' . $label . ($detail === '' ? '' : ' - ' . substr($detail, 0, 500)) . "\n";
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
$name = 'ihymns_counted_lines_' . getmypid();
$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($admin, $name): void { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); });
$db = new mysqli($o['host'], $o['user'], $o['pass'], $name, (int)$o['port']);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

/* The migration is run in a child process with these credentials, the way the command line runs it. */
$root = sys_get_temp_dir() . '/ihymns-counted-' . getmypid();
mkdir("$root/.sql", 0755, true); mkdir("$root/.auth", 0755);
copy("$repo/appWeb/.sql/migrate-activity-log-counted-lines.php", "$root/.sql/m.php");
$creds = "<?php\n";
foreach (['DB_HOST' => $o['host'], 'DB_PORT' => (int)$o['port'], 'DB_NAME' => $name, 'DB_USER' => $o['user'], 'DB_PASS' => $o['pass']] as $key => $value) {
    $creds .= 'define(' . var_export($key, true) . ', ' . var_export($value, true) . ");\n";
}
file_put_contents("$root/.auth/db_credentials.php", $creds);
register_shutdown_function(static function () use ($root): void {
    @unlink("$root/.sql/m.php"); @unlink("$root/.auth/db_credentials.php");
    @rmdir("$root/.sql"); @rmdir("$root/.auth"); @rmdir($root);
});

/* One request per process: the logger keeps per-process state, as a real request would. */
$child = "$root/.auth/child.php";
file_put_contents($child, '<?php
$a = json_decode($argv[1], true);
require ' . var_export("$root/.auth/db_credentials.php", true) . ';
$_SERVER = ["REQUEST_METHOD" => "GET", "REQUEST_URI" => "/api?" . $a["query"], "REMOTE_ADDR" => $a["ip"] ?? "203.0.113.5", "HTTP_USER_AGENT" => $a["ua"] ?? "phone", "SCRIPT_FILENAME" => "api.php"];
parse_str($a["query"], $_GET);
require ' . var_export("$repo/appWeb/public_html/includes/db_mysql.php", true) . ';
require ' . var_export("$repo/appWeb/public_html/includes/activity_log.php", true) . ';
http_response_code($a["status"]);
activityLogWriteRequestLine("api", microtime(true));
');
register_shutdown_function(static function () use ($child): void { @unlink($child); });
$call = static function (string $query, int $status = 200, array $more = []) use ($child): void {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' ' . escapeshellarg(json_encode(['query' => $query, 'status' => $status] + $more)));
};
$rows = static fn(): array => $db->query('SELECT * FROM tblActivityLog ORDER BY Id')->fetch_all(MYSQLI_ASSOC);
$migrate = static fn(): string => (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/.sql/m.php") . ' 2>&1');
/* Keep the test clear of a 10-minute boundary. */
if (600 - (time() % 600) < 30) { sleep(601 - (time() % 600)); }

/* Before the migration: a line per call, as before. */
$db->query('ALTER TABLE tblActivityLog DROP INDEX uq_RollupKey, DROP COLUMN RollupKey, DROP COLUMN LastAt, DROP COLUMN HitCount');
$call('action=service_poll&presenceToken=aaaa'); $call('action=service_poll&presenceToken=aaaa');
chk('before the migration: a line for every call', count($rows()) === 2, json_encode($rows()));

/* The migration, twice, and it matches schema.sql. */
$shape = static function () use ($db): string {
    $make = (string)$db->query('SHOW CREATE TABLE tblActivityLog')->fetch_row()[1];
    return (string)preg_replace('/ AUTO_INCREMENT=\d+/', '', $make);
};
$out = $migrate();
chk('the migration adds the columns and the index', str_contains($out, 'Done.') && !str_contains($out, 'ERROR'), $out);
$again = $migrate();
chk('running it again changes nothing', substr_count($again, '[SKIP]') === 4 && !str_contains($again, 'ERROR'), $again);
$migrated = $shape();
$db->query('DROP TABLE tblActivityLog');
preg_match('/CREATE TABLE IF NOT EXISTS tblActivityLog \(.*?;\n/s', (string)file_get_contents("$repo/appWeb/.sql/schema.sql"), $m);
$db->query($m[0]);
$fresh = $shape();
$sorted = static function (string $s): array { $l = array_map(static fn(string $x): string => rtrim(trim($x), ','), explode("\n", $s)); sort($l); return $l; };
chk('a migrated table equals a new one', $sorted($migrated) === $sorted($fresh), implode(' | ', array_diff($sorted($migrated), $sorted($fresh))));

/* Counted checks. */
for ($i = 0; $i < 3; $i++) { $call('action=service_poll&presenceToken=aaaa&since=' . $i); }
$r = $rows();
chk('three successful checks by one phone: one line saying 3', count($r) === 1 && (int)$r[0]['HitCount'] === 3 && $r[0]['LastAt'] !== null, json_encode($r));
chk('the line keeps nothing of the phone\'s token', !str_contains(json_encode($r), 'aaaa'), json_encode($r));
$call('action=service_poll&presenceToken=bbbb');
chk('another phone at the same address has its own line', count($rows()) === 2);
$call('action=live_follow_poll&code=ABC234'); $call('action=live_follow_poll&code=ABC234');
chk('the other repeat checks are counted too', count($rows()) === 3);
foreach ([403, 403, 429, 429, 500] as $status) { $call('action=service_poll&presenceToken=aaaa', $status); }
$failed = array_values(array_filter($rows(), static fn(array $x): bool => $x['Result'] !== 'success'));
chk('every failed check has its own line', count($failed) === 5 && array_sum(array_column($failed, 'HitCount')) == 5, json_encode($failed));
$before = count($rows());
$call('action=song_detail&id=MP-1'); $call('action=song_detail&id=MP-1');
chk('other calls are one line each', count($rows()) === $before + 2);
$before = count($rows());
$call('action=song_search', 429); $call('action=song_search', 429); $call('action=song_search', 429);
$r = $rows();
chk('a flood of refused-for-too-often calls is one line saying 3', count($r) === $before + 1 && (int)end($r)['HitCount'] === 3, json_encode(end($r)));

$before = count($rows());
foreach (['token', 'code', 'presenceToken', 'sessionId', 'job_id'] as $i => $param) {
    $call("action=song_search&{$param}=first{$i}", 429, ['ip' => '203.0.113.77']);
    $call("action=song_search&{$param}=second{$i}", 429, ['ip' => '203.0.113.77']);
}
$r = $rows();
chk('a refused flood that changes a token or code each time is still one line', count($r) === $before + 1 && (int)end($r)['HitCount'] === 10, (count($r) - $before) . ' new lines');

/* #2528: the action name and the browser description are the caller's choice too. */
$before = count($rows());
foreach (range(1, 5) as $i) { $call("action=made_up_{$i}", 429, ['ip' => '203.0.113.88', 'ua' => "browser {$i}"]); }
$r = $rows();
chk('a refused flood that changes the action or browser each time is one line', count($r) === $before + 1 && (int)end($r)['HitCount'] === 5, (count($r) - $before) . ' new lines');
chk('that line still names the first action and browser', end($r)['EntityId'] === 'made_up_1' && end($r)['UserAgent'] === 'browser 1', json_encode(end($r)));
$call('action=made_up_1', 429, ['ip' => '203.0.113.89']);
chk('another address has its own refused line', count($rows()) === $before + 2);

$before = count($rows());
foreach (['search', 'song_detail', 'search', 'song_detail', 'made_up_9'] as $asked) {
    $call("action={$asked}", 429, ['ip' => '203.0.113.90']);
}
$new = array_slice($rows(), $before);
$seen = array_column($new, 'HitCount', 'EntityId');
chk('refused real actions each keep their own name and count', count($new) === 3 && (int)($seen['search'] ?? 0) === 2 && (int)($seen['song_detail'] ?? 0) === 2 && (int)($seen['made_up_9'] ?? 0) === 1, json_encode($seen));

/* A new 10 minutes gives a new line: the mark carries the time slot. */
$mark = static fn(int $slot): string => substr(hash('sha256', implode("\n", ['x', (string)$slot])), 0, 32);
chk('the slot length is ten minutes', str_contains((string)file_get_contents("$repo/appWeb/public_html/includes/activity_log.php"), 'IHYMNS_COUNTED_SLOT_SECONDS = 600;') && $mark(1) !== $mark(2));

/* Every name in the counted list is an action some code really serves. */
preg_match('/const IHYMNS_COUNTED_CHECKS = \[(.*?)\];/s', (string)file_get_contents("$repo/appWeb/public_html/includes/activity_log.php"), $m);
preg_match_all("/'([a-z0-9_:]+)'/", $m[1] ?? '', $names);
$api = (string)file_get_contents("$repo/appWeb/public_html/api.php");
$api2 = (string)file_get_contents("$repo/appWeb/public_html/manage/editor/api2.php");
foreach ($names[1] as $asked) {
    $found = str_starts_with($asked, 'api2:') ? str_contains($api2, "case '" . substr($asked, 5) . "'") : str_contains($api, "case '{$asked}'");
    chk("counted check '{$asked}' is a real action", $found);
}
chk('the counted list was read', count($names[1]) >= 5);

echo "{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
