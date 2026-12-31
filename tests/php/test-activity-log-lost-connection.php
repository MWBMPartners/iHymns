<?php

declare(strict_types=1);

/**
 * iHymns — a log line is not kept for later while its change is being undone (#2441, #2497)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: if the database connection drops in the middle of an "all or nothing"
 * change, the change is undone. A log line saying it happened must not be put
 * aside and written later. Outside such a change, lines are still kept.
 *
 * Runs on a copy of includes/ with its own data_share folder; each case is one
 * process whose own connection is really closed by the server (KILL).
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-activity-log-lost-connection.php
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
$name = 'ihymns_log_lost_conn_' . getmypid();
$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$root = sys_get_temp_dir() . '/ihymns-log-lost-conn-' . getmypid();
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
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('AA', 'A', 1, 0)");
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'one', 'x', 'admin', 1)");
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language, LyricsPublicDomain) VALUES ('AA-1', 1, 'One', 'AA', 'en', 1)");

$inc = "$root/appWeb/public_html/includes";
mkdir($inc, 0755, true);
foreach (glob("$repo/appWeb/public_html/includes/*.php") as $file) { copy($file, "$inc/" . basename($file)); }
mkdir("$root/appWeb/data_share");

file_put_contents("$root/child.php", '<?php
define("DB_HOST", ' . var_export($o['host'], true) . '); define("DB_USER", ' . var_export($o['user'], true) . ');
define("DB_PASS", ' . var_export($o['pass'], true) . '); define("DB_NAME", ' . var_export($name, true) . ');
define("DB_PORT", ' . (int)$o['port'] . ');
$_SERVER = ["REQUEST_METHOD" => "POST", "REQUEST_URI" => "/api?action=x", "REMOTE_ADDR" => "203.0.113.9", "SCRIPT_FILENAME" => "api.php"];
require ' . var_export("$inc/db_mysql.php", true) . ';
require ' . var_export("$inc/activity_log.php", true) . ';
require ' . var_export("$inc/pd_confirm.php", true) . ';
/* Closes its own connection, from a second one, just before a chosen statement. */
final class Dropping extends mysqli {
    public ?string $dropAt = null;
    public function drop(): void {
        (new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT))->query("KILL " . $this->thread_id);
        usleep(100000);
    }
    public function prepare(string $query): mysqli_stmt|false {
        if ($this->dropAt !== null && str_contains($query, $this->dropAt)) { $this->dropAt = null; $this->drop(); }
        return parent::prepare($query);
    }
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new Dropping(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
$db->set_charset("utf8mb4");
$GLOBALS["_mysqliConnection"] = $db;
switch ($argv[1]) {
    case "before":      $db->begin_transaction(); $db->drop(); logActivity("t.before", "test", "1"); break;
    case "at-insert":   $db->begin_transaction(); $db->dropAt = "INSERT INTO tblActivityLog"; logActivity("t.at-insert", "test", "1"); break;
    case "confirm":     $db->dropAt = "INSERT INTO tblActivityLog"; echo json_encode(pdConfirmRunOp($db, "confirm", ["song_ids" => ["AA-1"], "which" => "lyrics"], 7001)); break;
    case "outside":     $db->dropAt = "INSERT INTO tblActivityLog"; logActivity("t.outside", "test", "1"); break;
    case "left-open":   $db->begin_transaction(); $db->drop(); activityLogRollbackLeftOpen(); logActivity("t.left-open", "test", "1", [], "success", null, null, true); break;
}
');
$pending = "$root/appWeb/data_share/activity_log/pending.jsonl";
$case = static function (string $which) use ($root, $pending): array {
    @unlink($pending);
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_log=' . escapeshellarg("$root/errors.log") . ' '
        . escapeshellarg("$root/child.php") . ' ' . escapeshellarg($which) . ' 2>&1');
    return [$out, is_file($pending) ? (string)file_get_contents($pending) : ''];
};
$why = static fn(string $out): string => $out . (string)@file_get_contents("$root/errors.log");

[$out, $kept] = $case('before');
chk('connection lost inside a transaction, before the line: not kept', $kept === '', $kept . $why($out));
[$out, $kept] = $case('at-insert');
chk('connection lost inside a transaction, as the line is written: not kept', $kept === '', $kept . $why($out));
[$out, $kept] = $case('confirm');
chk('a confirmation that was undone leaves no "confirmed" line waiting', $kept === '' && str_contains($out, '"ok":false')
    && $db->query('SELECT LyricsPdConfirmedAt FROM tblSongs')->fetch_row()[0] === null, $kept . $why($out));
[$out, $kept] = $case('outside');
chk('connection lost outside a transaction: the line is still kept', str_contains($kept, 't.outside'), $why($out));
[$out, $kept] = $case('left-open');
$written = (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE Action = 't.left-open'")->fetch_row()[0];
chk('a lost transaction left open does not cost the request its own line', $written === 1 || str_contains($kept, 't.left-open'), $kept . $why($out));

echo "{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
