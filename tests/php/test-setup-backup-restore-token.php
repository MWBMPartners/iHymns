<?php

declare(strict_types=1);

/**
 * iHymns — Backup and Restore on the Setup page need the page's token
 * ==================================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: open the real Setup page as a global admin. Asking for Backup or
 * Restore without the token the page puts on its own buttons is refused;
 * with it, the request goes through.
 *
 * Each page request is its own PHP process against a throwaway database.
 * Without IHYMNS_TEST_DSN it prints NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-setup-backup-restore-token.php
 *
 * @see appWeb/public_html/manage/setup-database.php
 * @see appWeb/public_html/manage/includes/auth.php  validateCsrfRequest()
 */

ob_start();
$repo = dirname(__DIR__, 2);
$web = $repo . '/appWeb/public_html';

$define = static function (array $o): void {
    foreach (['DB_HOST' => $o['host'], 'DB_PORT' => $o['port'], 'DB_USER' => $o['user'], 'DB_PASS' => $o['pass'], 'DB_NAME' => $o['db']] as $k => $v) {
        define($k, $v);
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
};

/* ---- one Setup page request, in its own process ---- */
if (($argv[1] ?? '') === '--request') {
    [, , $sessionId, $query, $json, $savePath] = $argv;
    $define(json_decode($json, true));
    session_save_path($savePath);
    require_once $web . '/includes/db_mysql.php';
    require_once $web . '/manage/includes/auth.php';
    session_name(SESSION_COOKIE);
    session_id($sessionId);
    initSession();
    $_SESSION['user_id'] = 1;
    $_SESSION['username'] = 'one';
    $_SESSION['csrf_token'] = str_repeat('a', 64);
    parse_str($query, $_GET);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_FILENAME'] = $web . '/manage/setup-database.php';
    register_shutdown_function(static function (): void {
        echo "\nHTTP=" . (http_response_code() ?: 200) . "\n";
    });
    require $web . '/manage/setup-database.php';
    exit(0);
}

$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
$o['db'] = 'ihymns_setup_token_' . getmypid();
$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$o['db']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$sessions = sys_get_temp_dir() . '/ihymns-setup-token-' . getmypid();
mkdir($sessions, 0700);

/* A Backup that is let through writes a file (and prunes old ones), so it is
   only run where there are no backups to lose, and what it wrote is removed. */
$backupDir = $repo . '/appWeb/data_share/backups';
$listBackups = static fn(): array => glob($backupDir . '/ihymns-backup-*') ?: [];
$hadDir = is_dir($backupDir);
$hadBackups = $listBackups() !== [];
register_shutdown_function(static function () use ($o, $sessions, $backupDir, $listBackups, $hadDir, $hadBackups): void {
    $c = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
    $c->query("DROP DATABASE IF EXISTS `{$o['db']}`");
    foreach (glob($sessions . '/*') ?: [] as $f) { unlink($f); }
    rmdir($sessions);
    if (!$hadBackups) {
        foreach ($listBackups() as $f) { unlink($f); }
        if (!$hadDir && is_dir($backupDir)) {
            foreach (glob($backupDir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { unlink($f); } }
            rmdir($backupDir);
        }
    }
});

$db = new mysqli($o['host'], $o['user'], $o['pass'], $o['db'], (int)$o['port']);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$db->query("INSERT INTO tblUsers (Id, Username, DisplayName, PasswordHash, Role) VALUES (1,'one','One','x','global_admin')");

$token = str_repeat('a', 64);
$request = static function (string $query) use ($o, $sessions): string {
    $sid = 's' . bin2hex(random_bytes(8));
    /* PHP (strict mode) only takes a session id it already has a file for. */
    touch($sessions . '/sess_' . $sid);
    $cmd = [PHP_BINARY, '-d', 'error_log=/dev/null', __FILE__, '--request', $sid, $query, json_encode($o), $sessions];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($p);
    return $out;
};
$status = static fn(string $out): int => preg_match('/\nHTTP=(\d+)\s*$/', $out, $m) === 1 ? (int)$m[1] : 0;
$refused = static fn(string $out): bool => $status($out) === 403 && str_contains($out, 'CSRF check failed');

echo "without the token\n";
foreach (['restore', 'restore&file=ihymns-backup-1.sql.gz&confirm=1', 'backup'] as $q) {
    foreach (['' => 'no token', '&csrf_token=wrong' => 'a wrong token'] as $extra => $why) {
        if ($q === 'backup' && $hadBackups) { continue; }
        $out = $request('action=' . $q . $extra);
        chk("{$q} with {$why} is refused", $refused($out), 'status ' . $status($out));
    }
}
$out = $request('action=restore&format=text');
chk('a text request is refused in text', $refused($out) && str_contains($out, 'STATUS: error'), 'status ' . $status($out));
if (!$hadBackups) {
    chk('no refused request made a backup', $listBackups() === []);
}

echo "\nwith the token\n";
$out = $request('action=restore&csrf_token=' . $token);
chk('restore is accepted', $status($out) === 200 && !str_contains($out, 'CSRF check failed'), 'status ' . $status($out));

/* The page's own buttons. */
$page = $request('');
chk('the Run Backup link carries the token', str_contains($page, 'href="?action=backup&amp;csrf_token=' . $token . '"'));
if ($hadBackups) {
    echo "  SKIP  backups already exist here - accepted Backup NOT RUN.\n";
} else {
    $out = $request('action=backup&csrf_token=' . $token);
    chk('backup is accepted', $status($out) === 200 && !str_contains($out, 'CSRF check failed'), 'status ' . $status($out));
    /* The Restore form is only drawn when there is a backup to choose. */
    if (!is_dir($backupDir)) { mkdir($backupDir, 0700, true); }
    if ($listBackups() === []) { touch($backupDir . '/ihymns-backup-20000101-000000.sql.gz'); }
    $page = $request('');
}
if ($listBackups() !== []) {
    preg_match('#<form[^>]*method="get"[^>]*>(?:(?!</form>).)*?name="action" value="restore".*?</form>#s', $page, $form);
    chk('the Restore form carries the token',
        isset($form[0]) && str_contains($form[0], 'name="csrf_token" value="' . $token . '"'));
}

ob_end_flush();
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
