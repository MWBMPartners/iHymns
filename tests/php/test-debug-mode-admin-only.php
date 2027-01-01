<?php

declare(strict_types=1);

/**
 * iHymns — debug output needs a signed-in administrator
 * ======================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: copies of the site named like the Alpha, Beta and live folders are
 * served by PHP's own web server. A small page that goes wrong is asked for with
 * the debug switch by different people; only an administrator may see the error.
 *
 * Without IHYMNS_TEST_DSN it prints NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-debug-mode-admin-only.php
 *
 * @see appWeb/public_html/includes/debug_mode.php
 */

require_once __DIR__ . '/lib/test_server.php';

$repo = dirname(__DIR__, 2);
$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; return; }
    $fail++;
    echo '  FAIL  ' . $label . ($detail === '' ? '' : ' - ' . substr($detail, 0, 300)) . "\n";
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
$name = 'ihymns_debug_admin_' . getmypid();

$root = sys_get_temp_dir() . '/ihymns-debug-admin-' . getmypid();
$site = $root . '/appWeb';
$copy = static function (string $from, string $to) use (&$copy): void {
    if (is_dir($from)) {
        @mkdir($to, 0700, true);
        foreach (array_diff(scandir($from), ['.', '..', '.auth', 'node_modules', 'vendor']) as $entry) {
            $copy("$from/$entry", "$to/$entry");
        }
        return;
    }
    copy($from, $to);
};
/* The folder name is what tells the site which channel it is. */
$channels = ['Alpha' => 'public_html_dev', 'Beta' => 'public_html_beta', 'live' => 'public_html'];
/* A page that raises a warning, then dies, the way a broken page would. */
$probe = "<?php\nrequire __DIR__ . '/includes/debug_mode.php';\nenableDebugModeIfRequested();\n"
    . "echo 'start ';\ntrigger_error('WARNINGDETAIL', E_USER_WARNING);\n"
    . "eval('function FATALDETAIL() {} function FATALDETAIL() {}');\n";
foreach ($channels as $folder) {
    $copy("$repo/appWeb/public_html/includes", "$site/$folder/includes");
    file_put_contents("$site/$folder/probe.php", $probe);
}
$copy("$repo/appWeb/public_html/manage", "$site/public_html_dev/manage");
mkdir("$site/.auth", 0700);

$configure = static function (int $dbPort) use ($site, $o, $name): void {
    $php = "<?php\n";
    foreach (['DB_HOST' => $o['host'], 'DB_PORT' => $dbPort, 'DB_NAME' => $name, 'DB_USER' => $o['user'], 'DB_PASS' => $o['pass']] as $key => $value) {
        $php .= 'define(' . var_export($key, true) . ', ' . var_export($value, true) . ");\n";
    }
    file_put_contents("$site/.auth/db_credentials.php", $php);
};
$configure((int)$o['port']);

$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$servers = [];
register_shutdown_function(static function () use (&$servers, $o, $name, $root): void {
    foreach ($servers as [$process]) { testServerStop($process); }
    $c = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
    $c->query("DROP DATABASE IF EXISTS `{$name}`");
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) { $remove("$path/$entry"); }
            rmdir($path);
        } else {
            unlink($path);
        }
    };
    $remove($root);
});

$db = new mysqli($o['host'], $o['user'], $o['pass'], $name, (int)$o['port']);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

/* name => [role, active, expires] */
$people = [
    'admin'          => ['admin', 1, '2035-01-01'],
    'globaladmin'    => ['global_admin', 1, '2035-01-01'],
    'editor'         => ['editor', 1, '2035-01-01'],
    'user'           => ['user', 1, '2035-01-01'],
    'switchedoff'    => ['global_admin', 0, '2035-01-01'],
    'expiredsignin'  => ['global_admin', 1, '2020-01-01'],
];
$token = [];
foreach ($people as $who => [$role, $active, $expires]) {
    $token[$who] = bin2hex(random_bytes(32));
    $db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role, IsActive) VALUES ('{$who}', '{$who}', 'x', '{$role}', {$active})");
    $db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $token[$who]) . "', {$db->insert_id}, '{$expires}')");
}

/* Admin sign-ins and the "unused too long" rule (D-105): name => [admin last used, made]. */
$idle = [
    'usedrecently'  => ['UTC_TIMESTAMP() - INTERVAL 1 DAY', 'NOW() - INTERVAL 60 DAY'],
    'unusedtoolong' => ['UTC_TIMESTAMP() - INTERVAL 31 DAY', 'NOW() - INTERVAL 60 DAY'],
    'newneverused'  => ['NULL', 'NOW() - INTERVAL 1 DAY'],
    'oldneverused'  => ['NULL', 'NOW() - INTERVAL 31 DAY'],
];
foreach ($idle as $who => [$lastUsed, $made]) {
    $token[$who] = bin2hex(random_bytes(32));
    $db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role, IsActive) VALUES ('{$who}', '{$who}', 'x', 'admin', 1)");
    $db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt, CreatedAt, AdminLastUsedAt) VALUES ('"
        . hash('sha256', $token[$who]) . "', {$db->insert_id}, '2035-01-01', {$made}, {$lastUsed})");
}

foreach ($channels as $channel => $folder) {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    /* display_errors=1 is the worst server setting. */
    $servers[$channel] = [testServerStart(
        [PHP_BINARY, '-d', 'display_errors=1', '-d', 'output_buffering=0', '-d', 'opcache.enable=0', '-d', "error_log=$root/server.log",
            '-S', '127.0.0.1:' . $port, '-t', "$site/$folder"],
        [1 => ['file', "$root/server.out", 'a'], 2 => ['file', "$root/server.out", 'a']]), $port];
    for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(50000); }
}
$get = static function (string $channel, string $path, array $cookies = []) use (&$servers): string {
    $port = $servers[$channel][1];
    $head = "GET $path HTTP/1.0\r\nHost: 127.0.0.1:$port\r\n";
    if ($cookies !== []) {
        $head .= 'Cookie: ' . implode('; ', array_map(static fn($k, $v) => "$k=$v", array_keys($cookies), $cookies)) . "\r\n";
    }
    $s = fsockopen('127.0.0.1', $port);
    fwrite($s, $head . "\r\n");
    $answer = (string)stream_get_contents($s);
    fclose($s);
    return $answer;
};
$quiet = static function (string $what, string $answer): void {
    chk("$what: the page ran", str_contains($answer, 'start '), $answer);
    chk("$what: no error detail", preg_match('/DETAIL|Fatal|Warning:|ihymns-debug|probe\.php:/', $answer) !== 1, $answer);
    chk("$what: not switched on", !str_contains($answer, 'X-Debug-Mode') && !str_contains($answer, 'Set-Cookie: _ihymns_debug=1'), $answer);
};
$loud = static function (string $what, string $answer): void {
    chk("$what: the warning is shown", str_contains($answer, 'WARNINGDETAIL'), $answer);
    chk("$what: the fatal block is shown", str_contains($answer, 'ihymns-debug: fatal error block') && str_contains($answer, 'FATALDETAIL'), $answer);
    chk("$what: switched on", str_contains($answer, 'X-Debug-Mode: on'), $answer);
};
$url = '/probe.php?_debug=1&_dev=1';

foreach (['Alpha', 'Beta'] as $channel) {
    $quiet("$channel, not signed in", $get($channel, $url));
    $quiet("$channel, the debug cookie alone", $get($channel, '/probe.php', ['_ihymns_debug' => '1']));
    $quiet("$channel, a made-up sign-in", $get($channel, $url, ['ihymns_auth' => str_repeat('0', 64)]));
    $quiet("$channel, a sign-in that is not one", $get($channel, $url, ['ihymns_auth' => 'x']));
    foreach (['editor', 'user', 'switchedoff', 'expiredsignin'] as $who) {
        $quiet("$channel, $who", $get($channel, $url, ['ihymns_auth' => $token[$who]]));
    }
    foreach (['admin', 'globaladmin'] as $who) {
        $loud("$channel, $who", $get($channel, $url, ['ihymns_auth' => $token[$who]]));
    }
    $loud("$channel, admin, debug cookie", $get($channel, '/probe.php', ['ihymns_auth' => $token['admin'], '_ihymns_debug' => '1']));
    foreach (['usedrecently', 'newneverused'] as $who) {
        $loud("$channel, admin, $who", $get($channel, $url, ['ihymns_auth' => $token[$who]]));
    }
    foreach (['unusedtoolong', 'oldneverused'] as $who) {
        $quiet("$channel, admin, $who", $get($channel, $url, ['ihymns_auth' => $token[$who]]));
    }
    $quiet("$channel, admin, no switch", $get($channel, '/probe.php', ['ihymns_auth' => $token['admin']]));
}
$quiet('live site, global admin', $get('live', $url, ['ihymns_auth' => $token['globaladmin']]));

/* A real admin page still works when the check has already opened the database. */
$answer = $get('Alpha', '/manage/login.php?_debug=1&_dev=1', ['ihymns_auth' => $token['admin']]);
chk('a real admin page still works with debugging on', str_contains($answer, ' 302 ') && str_contains($answer, 'X-Debug-Mode: on')
    && !str_contains($answer, 'Fatal'), $answer);

/* The admin's own setting shortens the limit. */
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('admin_idle_timeout_minutes', '60')");
$quiet('one-hour limit, last used a day ago', $get('Alpha', $url, ['ihymns_auth' => $token['usedrecently']]));

$configure(1);
$quiet('database away, global admin', $get('Alpha', $url, ['ihymns_auth' => $token['globaladmin']]));

echo "{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
