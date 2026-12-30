<?php

declare(strict_types=1);

/**
 * iHymns — everyone is signed out after a restore (#2375, D-201)
 * ==============================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: give two people sign-ins of every kind, run the sign-out a restore
 * runs, and check none still works; then check an admin page session from
 * before the restore is ended and a new one is kept.
 *
 * Each "page request" is its own PHP process, so sessions behave as on a site.
 * Without IHYMNS_TEST_DSN it prints NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-restore-signout.php
 *
 * @see appWeb/.sql/lib/restore-signout.php
 */

ob_start();
$repo = dirname(__DIR__, 2);
$web = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';

$define = static function (array $o): void {
    foreach (['DB_HOST' => $o['host'], 'DB_PORT' => $o['port'], 'DB_USER' => $o['user'], 'DB_PASS' => $o['pass'], 'DB_NAME' => $o['db']] as $k => $v) {
        define($k, $v);
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
};

/* ---- one admin page request, in its own process ---- */
if (($argv[1] ?? '') === '--request') {
    [, , $sessionId, $what, $json, $savePath] = $argv;
    $define(json_decode($json, true));
    session_save_path($savePath);
    require_once $web . '/includes/db_mysql.php';
    require_once $web . '/manage/includes/auth.php';
    session_name(SESSION_COOKIE);
    session_id($sessionId);
    initSession();
    if ($what === 'sign-in') {
        $_SESSION['user_id'] = 1;
        $_SESSION['username'] = 'one';
    } elseif ($what === 'start-again') {
        /* What a timed-out session does when the sign-in cookie brings it back. */
        $_SESSION = [];
        $_SESSION['user_id'] = 1;
        $_SESSION['username'] = 'one';
    }
    ob_end_clean();
    echo isset($_SESSION['user_id']) ? 'in' : 'out';
    exit(0);
}

$fail = 0; $pass = 0;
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
$o['db'] = 'ihymns_t2375_out_' . getmypid();
$define($o);
$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$o['db']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$sessions = sys_get_temp_dir() . '/ihymns-restore-signout-' . getmypid();
mkdir($sessions, 0700);
register_shutdown_function(static function () use ($o, $sessions): void {
    $c = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
    $c->query("DROP DATABASE IF EXISTS `{$o['db']}`");
    foreach (glob($sessions . '/*') ?: [] as $f) { unlink($f); }
    rmdir($sessions);
});

$db = new mysqli($o['host'], $o['user'], $o['pass'], $o['db'], (int)$o['port']);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$one = static fn(string $sql): int => (int)$db->query($sql)->fetch_row()[0];
$db->query("INSERT INTO tblUsers (Id, Username, DisplayName, PasswordHash, Role) VALUES (1,'one','One','x','admin'), (2,'two','Two','x','user')");
/* Not every site has automatic sign-in keys, device sign-ins or the one sign-out function yet. */
$hasKeys = $db->query("SHOW TABLES LIKE 'tblAccountEnrolKeys'")->num_rows === 1;
$hasDevices = $db->query("SHOW COLUMNS FROM tblApiTokens LIKE 'DeviceInstallId'")->num_rows === 1;
$hasFunction = str_contains((string)@file_get_contents($web . '/includes/api_tokens.php'), 'function apiTokenRevokeAllForUser(');
$fill = static function () use ($db, $hasKeys, $hasDevices): void {
    $db->query('DELETE FROM tblApiTokens');
    if ($hasKeys) { $db->query('DELETE FROM tblAccountEnrolKeys'); }
    $db->query('DELETE FROM tblApnsTokens');
    foreach ([1, 2] as $u) {
        $db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . str_repeat((string)$u, 64) . "', {$u}, '2030-01-01'),
                    ('" . str_repeat((string)($u + 2), 64) . "', {$u}, '2030-01-01')");
        if ($hasDevices) { $db->query("UPDATE tblApiTokens SET DeviceInstallId = 'install-{$u}' WHERE Token = '" . str_repeat((string)($u + 2), 64) . "'"); }
    }
};
$fill();
if ($hasKeys) {
    $db->query("INSERT INTO tblAccountEnrolKeys (UserId, KeyHash, Platform, CreatedAt, ExpiresAt) VALUES (2, '" . str_repeat('a', 64) . "', 'ios', UTC_TIMESTAMP(), '2030-01-01')");
}
$db->query("INSERT INTO tblApnsTokens (UserId, PushToken) VALUES (2, '" . str_repeat('b', 64) . "')");

$request = static function (string $sid, string $what = 'look') use ($o, $sessions): string {
    /* PHP (strict mode) only takes a session id it already has a file for. */
    touch($sessions . '/sess_' . $sid);
    $cmd = [PHP_BINARY, __FILE__, '--request', $sid, $what, json_encode($o), $sessions];
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $out = trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($p);
    return $out;
};

echo "before any restore\n";
$request('before1', 'sign-in');
chk('an admin session stays signed in', $request('before1') === 'in', $request('before1'));

require_once $repo . '/appWeb/.sql/lib/restore-signout.php';
$count = ihymnsRestoreSignEveryoneOut($db, $web . '/includes');

echo "\nafter the sign-out a restore runs\n";
chk('both people are counted', $count === 2, (string)$count);
chk('no sign-in still works', $one('SELECT COUNT(*) FROM tblApiTokens WHERE ExpiresAt > UTC_TIMESTAMP()') === 0);
if ($hasDevices && $hasFunction) {
    chk('a device sign-in leaves its "signed out" note, so the device cannot sign itself back in',
        $one('SELECT COUNT(*) FROM tblApiTokens WHERE DeviceInstallId IS NOT NULL') === 2);
}
if ($hasKeys) {
    chk('automatic sign-in keys are cancelled', $one('SELECT COUNT(*) FROM tblAccountEnrolKeys WHERE RevokedAt IS NULL') === 0);
}
chk('push registrations are removed', $one('SELECT COUNT(*) FROM tblApnsTokens') === 0);
chk('the admin session from before is ended', $request('before1') === 'out');

echo "\nsigning in again\n";
chk('an old session that signs in again', $request('before1', 'sign-in') === 'in' && $request('before1') === 'in');
$request('after1');
$request('after1', 'sign-in');
chk('a new session stays signed in', $request('after1') === 'in');
$request('after1', 'start-again');
chk('and still is after the session is emptied and filled again', $request('after1') === 'in');
ihymnsRestoreSignEveryoneOut($db, $web . '/includes');
chk('a second restore ends it again', $request('after1') === 'out');

/* A site without the one sign-out function (a fresh process is needed, as it is
   loaded here already). Such a site can still share a database that holds
   automatic sign-in keys. */
$alone = static function (string $before) use ($o, $repo): string {
    $code = 'mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT); ' . $before . ' require ' . var_export($repo . '/appWeb/.sql/lib/restore-signout.php', true)
        . '; $c = new mysqli(...' . var_export([$o['host'], $o['user'], $o['pass'], $o['db'], (int)$o['port']], true) . ');'
        . ' echo ihymnsRestoreSignEveryoneOut($c, "/nonexistent");';
    $p = proc_open([PHP_BINARY, '-d', 'error_log=/dev/null', '-r', $code], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $out = trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($p);
    return $out;
};
/* The database is shared: the key table can be there for a site whose code knows nothing of it. */
if (!$hasKeys) {
    $db->query('CREATE TABLE tblAccountEnrolKeys (Id int unsigned AUTO_INCREMENT PRIMARY KEY, UserId int unsigned NOT NULL, KeyHash char(64) NOT NULL,
                Platform varchar(20) NOT NULL, CreatedAt datetime NOT NULL, ExpiresAt datetime NOT NULL, RevokedAt datetime NULL)');
}
$addKey = static function () use ($db): void {
    $db->query("INSERT INTO tblAccountEnrolKeys (UserId, KeyHash, Platform, CreatedAt, ExpiresAt) VALUES (2, '" . str_repeat('c', 64) . "', 'ios', UTC_TIMESTAMP(), '2030-01-01')");
    $db->query("INSERT INTO tblApnsTokens (UserId, PushToken) VALUES (2, '" . str_repeat('d', 64) . "')");
};
$left = static fn(): string => $one('SELECT COUNT(*) FROM tblApiTokens') . ' ' . $one('SELECT COUNT(*) FROM tblAccountEnrolKeys') . ' ' . $one('SELECT COUNT(*) FROM tblApnsTokens');
$mark = static fn(): string => (string)($db->query("SELECT SettingValue FROM tblAppSettings WHERE SettingKey = 'signed_out_by_restore'")->fetch_row()[0] ?? '');

echo "\na site without the sign-out function\n";
$fill();
$addKey();
$old = $mark();
$out = $alone('');
chk('every stored sign-in, key and push registration is removed', $out === '2' && $left() === '0 0 0', $out . ' / ' . $left());
chk('and the admin mark is new', $mark() !== $old && $mark() !== '');

echo "\nwhen the sign-out function fails\n";
$fill();
$addKey();
$old = $mark();
$out = $alone('function apiTokenRevokeAllForUser() { throw new RuntimeException("broken"); }');
chk('every stored sign-in, key and push registration is still removed', $out === '2' && $left() === '0 0 0', $out . ' / ' . $left());
chk('and the admin mark is new', $mark() !== $old);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
