<?php

declare(strict_types=1);

/**
 * iHymns — calls to other services and command-line runs leave a line (#2497)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a script run from a terminal writes one "cli.run" line; a call this site
 * makes elsewhere writes one "outbound" line with no address or content.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-activity-log-outbound-cli.php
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
$name = 'ihymns_outbound_cli_' . getmypid();
$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$root = sys_get_temp_dir() . '/ihymns-outbound-cli-' . getmypid();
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

/* A copy under another web folder name, as on the dev site (rule #41). */
$inc = "$root/appWeb/public_html_dev/includes";
mkdir($inc, 0755, true); mkdir("$root/appWeb/.sql"); mkdir("$root/appWeb/.auth");
foreach (glob("$repo/appWeb/public_html/includes/*.php") as $file) { copy($file, "$inc/" . basename($file)); }
copy("$repo/appWeb/.sql/cli-run-log.php", "$root/appWeb/.sql/cli-run-log.php");
@mkdir("$root/appWeb/.sql/lib", 0700, true);
copy("$repo/appWeb/.sql/lib/site-folder.php", "$root/appWeb/.sql/lib/site-folder.php");
$creds = "<?php\n";
foreach (['DB_HOST' => $o['host'], 'DB_PORT' => (int)$o['port'], 'DB_NAME' => $name, 'DB_USER' => $o['user'], 'DB_PASS' => $o['pass']] as $key => $value) {
    $creds .= 'define(' . var_export($key, true) . ', ' . var_export($value, true) . ");\n";
}
file_put_contents("$root/appWeb/.auth/db_credentials.php", $creds);

/* The two lines every script carries, taken from a real one. */
preg_match('/^.*cli-run-log\.php.*$/m', (string)file_get_contents("$repo/appWeb/.sql/cleanup.php"), $m);
$head = "<?php\ndeclare(strict_types=1);\n" . ($m[0] ?? '') . "\n";
$run = static function (string $script, string $body) use ($root, $head): string {
    file_put_contents("$root/appWeb/.sql/$script.php", $head . $body);
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d error_log=' . escapeshellarg("$root/errors.log") . ' -d display_errors=stderr '
        . escapeshellarg("$root/appWeb/.sql/$script.php") . ' 2>/dev/null');
};
$rows = static fn(): array => $db->query('SELECT * FROM tblActivityLog ORDER BY Id')->fetch_all(MYSQLI_ASSOC);

/* A first install: no table yet. */
$out = $run('first-install', "echo \"installing\\n\";\n");
chk('before the table exists, the script runs and says only its own words', $out === "installing\n", $out . @file_get_contents("$root/errors.log"));

$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$cases = [
    'good'    => ["echo \"  [OK]   done\\n\";\n", 'success'],
    'printed' => ["echo \"ERROR: no good\\n\";\n", 'error'],
    'bracket' => ["echo \"  [FAIL] no good\\n\"; exit(1);\n", 'error'],
    'crash'   => ["throw new \\RuntimeException('boom');\n", 'error'],
    'said'    => ["activityLogOutcome('failure', 'gates_failed');\n", 'failure'],
    'word'    => ["echo \"0 errors. Nothing FAILED to load.\\n\";\n", 'success'],
];
foreach ($cases as $script => [$body, $expect]) {
    $db->query('DELETE FROM tblActivityLog');
    $run($script, $body);
    $r = $rows();
    chk("run '{$script}': one line, {$expect}", count($r) === 1 && $r[0]['Action'] === 'cli.run' && $r[0]['EntityType'] === 'cli'
        && $r[0]['EntityId'] === $script && $r[0]['Result'] === $expect, json_encode($r) . @file_get_contents("$root/errors.log"));
}

/* Included by something else (the setup page, a test): not a run of its own. */
$db->query('DELETE FROM tblActivityLog');
file_put_contents("$root/outer.php", "<?php\nrequire " . var_export("$root/appWeb/.sql/good.php", true) . ";\n");
shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/outer.php"));
chk('a script included by another program writes no line', $rows() === [], json_encode($rows()));

/* A call made to another service: service, status and time. Nothing else can be passed. */
$run('calls', 'require_once ' . var_export("$inc/request_log_start.php", true) . ';
require_once ' . var_export("$inc/activity_log.php", true) . ';

activityLogOutbound("email", 202, microtime(true));
activityLogOutbound("webhook", 500, microtime(true));
activityLogOutbound("qr", 0, microtime(true));
activityLogOutbound("email", 0, microtime(true), false, true);
for ($i = 0; $i < 3; $i++) { activityLogOutbound("apple_push", 200, microtime(true), true); }
activityLogOutbound("apple_push", 410, microtime(true), true);
');
$out = $db->query("SELECT * FROM tblActivityLog WHERE EntityType = 'outbound' ORDER BY Id")->fetch_all(MYSQLI_ASSOC);
chk('each call has its line and result', array_map(static fn(array $x): string => "{$x['Action']} {$x['Result']} {$x['HitCount']}", $out)
    === ['outbound.email success 1', 'outbound.webhook failure 1', 'outbound.qr failure 1', 'outbound.email success 1', 'outbound.apple_push success 3', 'outbound.apple_push failure 1'], json_encode($out));
chk('a line holds only the status and time', $out !== [] && array_keys((array)json_decode($out[0]['Details'], true)) === ['status', 'duration_ms'], $out[0]['Details'] ?? '');

echo "{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
