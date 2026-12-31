<?php

declare(strict_types=1);

/**
 * iHymns — log lines are kept while the database is down, then moved in (#2497)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: with the database switched off (a closed port), a request's line goes
 * into a private file. The next request that reaches the database moves it into
 * the table with the time it really happened.
 *
 * Runs on a copy of includes/ with its own data_share folder.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-activity-log-pending.php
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
$name = 'ihymns_log_pending_' . getmypid();
$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$root = sys_get_temp_dir() . '/ihymns-log-pending-' . getmypid();
$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (array_diff(scandir($path), ['.', '..']) as $entry) { $remove("$path/$entry"); }
        @rmdir($path);
    } else {
        @unlink($path);
    }
};
register_shutdown_function(static function () use ($admin, $name, $root, $remove): void {
    $admin->query("DROP DATABASE IF EXISTS `{$name}`");
    $remove($root);
});
$db = new mysqli($o['host'], $o['user'], $o['pass'], $name, (int)$o['port']);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$inc = "$root/appWeb/public_html/includes";
mkdir($inc, 0755, true);
foreach (glob("$repo/appWeb/public_html/includes/*.php") as $file) { copy($file, "$inc/" . basename($file)); }
mkdir("$root/appWeb/data_share");

$closed = stream_socket_server('tcp://127.0.0.1:0');
$closedPort = (int)substr((string)strrchr((string)stream_socket_get_name($closed, false), ':'), 1);
fclose($closed);

/* One request per process, through the real recorder. */
file_put_contents("$root/child.php", '<?php
$a = json_decode($argv[1], true);
define("DB_HOST", ' . var_export($o['host'], true) . '); define("DB_USER", ' . var_export($o['user'], true) . ');
define("DB_PASS", ' . var_export($o['pass'], true) . '); define("DB_NAME", ' . var_export($name, true) . ');
define("DB_PORT", $a["up"] ? ' . (int)$o['port'] . ' : ' . $closedPort . ');
$_SERVER = ["REQUEST_METHOD" => "GET", "REQUEST_URI" => "/api?action=" . $a["action"] . "&password=hunter2", "REMOTE_ADDR" => "203.0.113.9", "HTTP_USER_AGENT" => "phone", "SCRIPT_FILENAME" => "api.php"];
$_GET = ["action" => $a["action"]];
require ' . var_export("$inc/request_log_start.php", true) . ';
requestLogStart("api");
require ' . var_export("$inc/db_mysql.php", true) . ';
');
$call = static function (string $action, bool $up) use ($root): string {
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_log=' . escapeshellarg("$root/errors.log") . ' '
        . escapeshellarg("$root/child.php") . ' ' . escapeshellarg(json_encode(['action' => $action, 'up' => $up])) . ' 2>&1');
};
$rows = static fn(): array => $db->query('SELECT *, UNIX_TIMESTAMP(CreatedAt) AS At FROM tblActivityLog ORDER BY CreatedAt, Id')->fetch_all(MYSQLI_ASSOC);
$dir = "$root/appWeb/data_share/activity_log";
$kept = static fn(): array => is_file("$dir/pending.jsonl") ? file("$dir/pending.jsonl") : [];

$began = microtime(true);
$out = $call('one', false) . $call('two', false);
$between = microtime(true);
chk('nothing is printed while the database is down', $out === '', $out);
chk('both lines are kept in the private file', count($kept()) === 2 && $rows() === [], implode('', $kept()) . @file_get_contents("$root/errors.log"));
chk('the kept line is cleaned like a stored one', !str_contains(implode('', $kept()), 'hunter2'), implode('', $kept()));

usleep(1200000);
$call('three', true);
$r = $rows();
chk('the next request moves them into the table', count($r) === 3 && $kept() === [], json_encode($r) . @file_get_contents("$root/errors.log"));
chk('with the times they really happened', count($r) === 3 && (float)$r[0]['At'] >= $began - 1 && (float)$r[1]['At'] <= $between + 0.5 && (float)$r[2]['At'] > (float)$r[1]['At'] + 1, json_encode(array_column($r, 'At')));
chk('and what they said', array_column($r, 'EntityId') === ['one', 'two', 'three'] && $r[0]['IpAddress'] === '203.0.113.9' && $r[0]['EntityType'] === 'api', json_encode($r));
chk('no half-taken file is left', glob("$dir/claimed-*") === []);

/* A batch at a time; an account that has gone; a damaged line; lost lines; a dead request's claim. */
$db->query('DELETE FROM tblActivityLog');
$line = static fn(string $id, ?int $user = null): string => json_encode(['At' => time() - 3600, 'UserId' => $user, 'Action' => 'request.success', 'EntityType' => 'api', 'EntityId' => $id, 'Result' => 'success', 'Unknown`Column' => 'x']) . "\n";
$many = 'not json' . "\n" . $line('gone', 999999);
for ($i = 0; $i < 250; $i++) { $many .= $line('m' . $i); }
file_put_contents("$dir/pending.jsonl", $many);
file_put_contents("$dir/lost.count", '7');
$count = static fn(): int => (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE EntityId LIKE 'm%' OR EntityId = 'gone'")->fetch_row()[0];
$call('next', true);
chk('one request moves at most one batch', $count() === 199 && count($kept()) === 52, $count() . ' moved, ' . count($kept()) . ' left ' . @file_get_contents("$root/errors.log"));
chk('a line for an account that has gone is kept without it', (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE EntityId = 'gone' AND UserId IS NULL")->fetch_row()[0] === 1);
$lost = $db->query("SELECT Result, Details FROM tblActivityLog WHERE Action = 'system.activity_log_lost'")->fetch_all(MYSQLI_ASSOC);
chk('the number of lost lines is logged once', count($lost) === 1 && str_contains($lost[0]['Details'], '7') && !is_file("$dir/lost.count"), json_encode($lost));
rename("$dir/pending.jsonl", "$dir/claimed-dead.jsonl");
touch("$dir/claimed-dead.jsonl", time() - 3600);
$call('after', true);
chk('a file left by a request that died is taken up', $count() === 251 && glob("$dir/claimed-*") === [], (string)$count());

/* A database that answers but cannot list the columns: nothing is renamed. */
$db->query('DELETE FROM tblActivityLog');
file_put_contents("$dir/pending.jsonl", $line('c1'));
$db->query('RENAME TABLE tblActivityLog TO tblActivityLogAway');
$call('x', true); $call('x', true);
chk('a failed column list leaves the waiting file where it is', glob("$dir/claimed-*") === [] && count($kept()) === 1, json_encode(glob("$dir/*")));
$db->query('RENAME TABLE tblActivityLogAway TO tblActivityLog');

/* One failure that ends a transaction: the whole batch is undone and kept, then saved once. */
$n = static fn(string $like): int => (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE EntityId LIKE '{$like}'")->fetch_row()[0];
file_put_contents("$dir/pending.jsonl", $line('t1') . $line('t2') . $line('t-boom') . $line('t3'));
$db->query("CREATE TRIGGER `boom` BEFORE INSERT ON tblActivityLog FOR EACH ROW BEGIN IF NEW.EntityId = 't-boom' THEN SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'deadlock'; END IF; END");
$call('x', true);
chk('a batch that fails part way saves none of it', $n('t%') === 0, (string)$n('t%'));
chk('and all of it waits again', count($kept()) === 4 && glob("$dir/claimed-*") === [], count($kept()) . ' ' . json_encode(glob("$dir/*")));
$db->query('DROP TRIGGER `boom`');
$call('x', true);
chk('then each line is saved exactly once', $n('t%') === 4 && $kept() === [], (string)$n('t%'));

/* A claimed file that cannot be read is not an empty one. */
file_put_contents("$dir/claimed-unread.jsonl", $line('u1'));
touch("$dir/claimed-unread.jsonl", time() - 3600);
chmod("$dir/claimed-unread.jsonl", 0000);
if (@file_get_contents("$dir/claimed-unread.jsonl") !== false) {
    echo "  SKIP  unreadable file: this user can read anything - NOT RUN\n";
    unlink("$dir/claimed-unread.jsonl");
} else {
    $call('x', true);
    $left = glob("$dir/claimed-*");
    chk('a file that cannot be read is kept', count($left) === 1 && $n('u1') === 0, json_encode($left));
    foreach ($left as $f) { chmod($f, 0600); touch($f, time() - 3600); }
    $call('x', true);
    chk('and moved in once it can be read', $n('u1') === 1 && glob("$dir/claimed-*") === [], (string)$n('u1'));
}

/* The lines over the batch cannot be put back: they stay in the claimed file. */
$many = '';
for ($i = 0; $i < 205; $i++) { $many .= $line('w' . $i); }
file_put_contents("$dir/claimed-full.jsonl", $many);
touch("$dir/claimed-full.jsonl", time() - 3600);
mkdir("$dir/pending.jsonl"); /* so nothing can be appended to it */
$call('x', true);
$left = glob("$dir/claimed-*");
chk('lines that cannot be put back are not lost', count($left) === 1 && count(file($left[0])) === 5 && $n('w%') === 200, $n('w%') . ' saved, ' . json_encode($left));
rmdir("$dir/pending.jsonl");
foreach ($left as $f) { touch($f, time() - 3600); }
$call('x', true);
chk('and each is saved once afterwards', $n('w%') === 205 && glob("$dir/claimed-*") === [], (string)$n('w%'));

/* A full file: only the number goes up. */
file_put_contents("$dir/pending.jsonl", str_repeat('x', 5242880));
$call('full', false);
chk('past 5 MB only the number of lost lines grows', filesize("$dir/pending.jsonl") === 5242880 && (string)@file_get_contents("$dir/lost.count") === '1');

/* #2530: a .rest left by a killed request goes once it is old; a new one is someone's work in progress. */
file_put_contents("$dir/claimed-killed.jsonl.rest", "x\n");
touch("$dir/claimed-killed.jsonl.rest", time() - 3600);
file_put_contents("$dir/claimed-working.jsonl.rest", "x\n");
$call('x', true);
chk('an old left-over .rest file is removed', !is_file("$dir/claimed-killed.jsonl.rest"));
chk('a new one is left alone', is_file("$dir/claimed-working.jsonl.rest"));

echo "{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
