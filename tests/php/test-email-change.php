<?php

declare(strict_types=1);

/**
 * test-email-change.php — changing the email address on an account
 * ================================================================
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * Runs the REAL api.php against a REAL database: loads schema.sql into a
 * scratch database, serves api.php with PHP's built-in server and makes the
 * requests a client would make. Mail uses the `log` driver, so nothing is sent.
 *
 *   IHYMNS_TEST_DSN='host=127.0.0.1;port=3306;user=root;pass=' \
 *       php tests/php/test-email-change.php
 *
 * SKIPS, loudly, when no MySQL/MariaDB server is reachable (same rule as
 * test-schema-installs.php). CI provides one.
 */

$root = dirname(__DIR__, 2);

$dsn = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', (string)getenv('IHYMNS_TEST_DSN')) as $kv) {
    [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
    if (isset($dsn[$k])) { $dsn[$k] = $v; }
}

$db = null;
try {
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = @new mysqli($dsn['host'], $dsn['user'], $dsn['pass'], '', (int)$dsn['port']);
    if ($db->connect_errno) { $db = null; }
} catch (\Throwable $e) {
    $db = null;
}
if ($db === null) {
    echo "  SKIP  no MySQL/MariaDB reachable — the email-change checks did not run.\n";
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? "  PASS  " : "  FAIL  ") . $label . "\n";
    if (!$cond) {
        $fail++;
        if ($detail !== '') { echo "        $detail\n"; }
    }
}

/* ---- scratch database ---------------------------------------------------- */
$name = 'ihymns_email_probe_' . substr(hash('sha256', (string)getmypid()), 0, 8);
$db->query("DROP DATABASE IF EXISTS `$name`");
$db->query("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);

$server = null;
$router = tempnam(sys_get_temp_dir(), 'ihymns_router_');
$log    = tempnam(sys_get_temp_dir(), 'ihymns_server_');
register_shutdown_function(static function () use (&$server, $db, $name, $router, $log): void {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try { $db->query("DROP DATABASE IF EXISTS `$name`"); } catch (\Throwable $_e) {}
    @unlink($router);
    @unlink($log);
});

foreach (preg_split('/;\s*\n/', (string)file_get_contents($root . '/appWeb/.sql/schema.sql')) as $chunk) {
    $keep = [];
    foreach (explode("\n", $chunk) as $line) {
        if ($keep === [] && (trim($line) === '' || str_starts_with(trim($line), '--'))) { continue; }
        $keep[] = $line;
    }
    if (trim(implode("\n", $keep)) !== '') { $db->query(implode("\n", $keep)); }
}
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('email_service', 'log')
            ON DUPLICATE KEY UPDATE SettingValue = 'log'");

/* ---- serve the real api.php ---------------------------------------------- */
$api = $root . '/appWeb/public_html/api.php';
file_put_contents($router, "<?php\n"
    . "define('DB_HOST', " . var_export($dsn['host'], true) . ");\n"
    . "define('DB_PORT', " . (int)$dsn['port'] . ");\n"
    . "define('DB_USER', " . var_export($dsn['user'], true) . ");\n"
    . "define('DB_PASS', " . var_export($dsn['pass'], true) . ");\n"
    . "define('DB_NAME', " . var_export($name, true) . ");\n"
    . "require " . var_export($api, true) . ";\n");

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr((string)stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", $router],
    [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
    $pipes
);
for ($i = 0; $i < 100; $i++) {
    $probe = @fsockopen('127.0.0.1', $port);
    if ($probe) { fclose($probe); break; }
    usleep(50000);
}

/** @return array{0:int,1:array} status and decoded body */
function call(int $port, string $action, ?array $body, ?string $token = null): array
{
    $headers = "Content-Type: application/json\r\nX-Requested-With: XMLHttpRequest\r\n";
    if ($token !== null) { $headers .= "Authorization: Bearer $token\r\n"; }
    $raw = file_get_contents("http://127.0.0.1:$port/api.php?action=$action", false, stream_context_create(['http' => [
        'method'        => $body === null ? 'GET' : 'POST',
        'header'        => $headers,
        'content'       => $body === null ? '' : json_encode($body),
        'ignore_errors' => true,
    ]]));
    preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0], $m);
    return [(int)$m[1], json_decode((string)$raw, true) ?: ['raw' => $raw]];
}

/* ---- fixtures ------------------------------------------------------------- */
function makeUser(\mysqli $db, string $username, string $email, string $password, string $role = 'user'): array
{
    $hash = $password === '' ? '' : password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    $stmt = $db->prepare('INSERT INTO tblUsers (Username, Email, EmailVerified, PasswordHash, DisplayName, Role) VALUES (?, ?, 1, ?, ?, ?)');
    $stmt->bind_param('sssss', $username, $email, $hash, $username, $role);
    $stmt->execute();
    $id = (int)$db->insert_id;
    $stmt->close();
    $token = bin2hex(random_bytes(32));
    $db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $token) . "', $id, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY))");
    return ['id' => $id, 'token' => $token];
}
function row(\mysqli $db, int $id): array
{
    return $db->query("SELECT DisplayName, Email, EmailVerified FROM tblUsers WHERE Id = $id")->fetch_assoc();
}
function num(\mysqli $db, string $sql): int
{
    return (int)$db->query($sql)->fetch_row()[0];
}
function loginCode(\mysqli $db, int $userId, string $email, string $code): void
{
    $db->query("INSERT INTO tblEmailLoginTokens (Email, UserId, Token, Code, ExpiresAt)
                VALUES ('$email', $userId, '" . hash('sha256', bin2hex(random_bytes(24))) . "', '$code', DATE_ADD(NOW(), INTERVAL 10 MINUTE))");
}
function sentTo(\mysqli $db, string $template, string $email): int
{
    $hash = substr(hash('sha256', $email), 0, 12);
    return num($db, "SELECT COUNT(*) FROM tblActivityLog WHERE Action = 'email.send'
        AND JSON_UNQUOTE(JSON_EXTRACT(Details, '$.template')) = '$template'
        AND JSON_UNQUOTE(JSON_EXTRACT(Details, '$.to_hash')) = '$hash'");
}

$alice = makeUser($db, 'alice', 'alice@example.org', 'correct horse');
$bob   = makeUser($db, 'bob', 'bob@example.org', '');
$carol = makeUser($db, 'carol', 'carol@example.org', 'carol pass 1');
$admin = makeUser($db, 'boss', 'boss@example.org', 'boss pass 12', 'global_admin');
$A = $alice['id'];
$B = $bob['id'];

echo "1 — the display name alone needs nothing new\n";
[$s, $r] = call($port, 'auth_me', null, $alice['token']);
ok('auth_me reports the current address', $s === 200 && ($r['user']['email'] ?? null) === 'alice@example.org', "$s " . json_encode($r));
foreach ([['no email field', []], ['same address, other case', ['email' => 'ALICE@example.org']], ['empty email', ['email' => '']]] as [$label, $extra]) {
    [$s, $r] = call($port, 'auth_update_profile', ['display_name' => 'Alice A'] + $extra, $alice['token']);
    $now = row($db, $A);
    ok("$label: saved, address and verification untouched",
        $s === 200 && $now['DisplayName'] === 'Alice A' && $now['Email'] === 'alice@example.org' && (int)$now['EmailVerified'] === 1,
        "$s " . json_encode([$r, $now]));
}

echo "2 — changing the address (account with a password)\n";
[$s, $r] = call($port, 'auth_update_profile', ['display_name' => 'Alice A', 'email' => 'new@example.org'], $alice['token']);
ok('without the password: refused and nothing changed',
    $s === 403 && ($r['confirm'] ?? '') === 'password' && row($db, $A)['Email'] === 'alice@example.org', "$s " . json_encode($r));
[$s] = call($port, 'auth_update_profile', ['display_name' => 'Alice A', 'email' => 'new@example.org', 'current_password' => 'nope'], $alice['token']);
ok('wrong password: refused and nothing changed', $s === 403 && row($db, $A)['Email'] === 'alice@example.org', (string)$s);
[$s, $r] = call($port, 'auth_update_profile', ['display_name' => 'Alice A', 'email' => 'Carol@example.org', 'current_password' => 'correct horse'], $alice['token']);
ok("another account's address: refused with the sign-up wording",
    $s === 409 && ($r['error'] ?? '') === 'That email address is already registered.' && row($db, $A)['Email'] === 'alice@example.org', "$s " . json_encode($r));

loginCode($db, $A, 'alice@example.org', '111111');
$db->query("INSERT INTO tblPasswordResetTokens (Token, UserId, ExpiresAt) VALUES ('" . str_repeat('a', 64) . "', $A, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))");
[$s, $r] = call($port, 'auth_update_profile', ['display_name' => 'Alice A', 'email' => 'New@Example.org', 'current_password' => 'correct horse'], $alice['token']);
$now = row($db, $A);
ok('right password: stored, unverified',
    $s === 200 && $now['Email'] === 'new@example.org' && (int)$now['EmailVerified'] === 0
    && ($r['user']['email_verified'] ?? null) === false && ($r['verification_email_sent'] ?? null) === true, "$s " . json_encode([$r, $now]));
ok('a verification token exists for the new address',
    num($db, "SELECT COUNT(*) FROM tblEmailVerificationTokens WHERE UserId = $A AND Email = 'new@example.org' AND Used = 0") === 1);
ok('verification went to the new address', sentTo($db, 'email-verification', 'new@example.org') === 1);
ok('a notice went to the previous address', sentTo($db, 'email-changed', 'alice@example.org') === 1);
ok('the outstanding sign-in code was retired', num($db, "SELECT COUNT(*) FROM tblEmailLoginTokens WHERE UserId = $A AND Used = 0") === 0);
ok('the outstanding password-reset link was removed', num($db, "SELECT COUNT(*) FROM tblPasswordResetTokens WHERE UserId = $A") === 0);

echo "3 — a sign-in code works only while the account keeps that address\n";
loginCode($db, $A, 'alice@example.org', '222222');
[$s] = call($port, 'auth_email_login_verify', ['email' => 'alice@example.org', 'code' => '222222']);
ok('code for an address the account no longer has is refused', $s === 401, (string)$s);
ok('and the new address stays unverified', (int)row($db, $A)['EmailVerified'] === 0);

echo "4 — changing the address (account without a password)\n";
[$s, $r] = call($port, 'auth_update_profile', ['display_name' => 'bob', 'email' => 'bob2@example.org'], $bob['token']);
ok('without a code: refused, asks for an emailed code', $s === 403 && ($r['confirm'] ?? '') === 'email_code', "$s " . json_encode($r));
[$s] = call($port, 'auth_update_profile', ['display_name' => 'bob', 'email' => 'bob2@example.org', 'current_password' => 'anything'], $bob['token']);
ok('a password does not stand in for the code', $s === 403 && row($db, $B)['Email'] === 'bob@example.org', (string)$s);
[$s] = call($port, 'auth_update_profile', ['display_name' => 'bob', 'remove_email' => true], $bob['token']);
ok('the only way in cannot be removed', $s === 409 && row($db, $B)['Email'] === 'bob@example.org', (string)$s);
[$s] = call($port, 'auth_email_login_request', ['email' => 'bob@example.org']);
$code = (string)$db->query("SELECT Code FROM tblEmailLoginTokens WHERE UserId = $B AND Used = 0")->fetch_row()[0];
[$s, $r] = call($port, 'auth_update_profile', ['display_name' => 'bob', 'email' => 'bob2@example.org', 'email_code' => $code], $bob['token']);
ok('with the code sent to the current address: stored, unverified',
    $s === 200 && row($db, $B)['Email'] === 'bob2@example.org' && (int)row($db, $B)['EmailVerified'] === 0, "$s " . json_encode($r));

echo "5 — removing the address (account with a password)\n";
[$s] = call($port, 'auth_update_profile', ['display_name' => 'carol', 'remove_email' => true], $carol['token']);
ok('without the password: refused', $s === 403 && row($db, $carol['id'])['Email'] === 'carol@example.org', (string)$s);
[$s] = call($port, 'auth_update_profile', ['display_name' => 'carol', 'remove_email' => true, 'current_password' => 'carol pass 1'], $carol['token']);
ok('with the password: removed and unverified', $s === 200 && row($db, $carol['id'])['Email'] === '' && (int)row($db, $carol['id'])['EmailVerified'] === 0, (string)$s);

echo "6 — the admin paths follow the same rules\n";
$dave = makeUser($db, 'dave', 'dave@example.org', 'dave pass 12');
$D = $dave['id'];
$send = static fn(int $id, array $extra) => call($port, 'admin_user_update', ['user_id' => $id, 'display_name' => 'x'] + $extra, $admin['token']);
[$s] = $send($D, []);
ok('admin: no email field leaves the address alone', $s === 200 && row($db, $D)['Email'] === 'dave@example.org' && (int)row($db, $D)['EmailVerified'] === 1, (string)$s);
[$s] = $send($D, ['email' => 'bob2@example.org']);
ok("admin: another account's address is refused", $s === 409 && row($db, $D)['Email'] === 'dave@example.org', (string)$s);
loginCode($db, $D, 'dave@example.org', '333333');
[$s] = $send($D, ['email' => 'dave2@example.org']);
ok('admin: a changed address is unverified', $s === 200 && row($db, $D)['Email'] === 'dave2@example.org' && (int)row($db, $D)['EmailVerified'] === 0, (string)$s);
ok('admin: verification and notice are sent', sentTo($db, 'email-verification', 'dave2@example.org') === 1 && sentTo($db, 'email-changed', 'dave@example.org') === 1);
ok('admin: the old sign-in code is retired', num($db, "SELECT COUNT(*) FROM tblEmailLoginTokens WHERE UserId = $D AND Used = 0") === 0);
[$s] = $send($admin['id'], ['email' => 'boss2@example.org']);
ok('admin: your own address is changed from account settings, not here', $s === 403 && row($db, $admin['id'])['Email'] === 'boss@example.org', (string)$s);
[$s, $r] = call($port, 'admin_user_create', ['username' => 'erin', 'password' => 'erin pass 12', 'role' => 'user', 'email' => 'bob2@example.org'], $admin['token']);
ok('admin: cannot create a second account with an address in use', $s === 409, "$s " . json_encode($r));

echo "7 — attempts are limited\n";
$last = 0;
for ($i = 0; $i < 11; $i++) {
    [$last] = call($port, 'auth_update_profile', ['display_name' => 'x', 'email' => 'z@example.org', 'current_password' => 'wrong'], $dave['token']);
}
ok('repeated attempts are refused with 429', $last === 429, (string)$last);

if ($fail > 0) {
    echo "\n--- server log (tail) ---\n" . substr((string)file_get_contents($log), -3000) . "\n";
    echo "$fail assertion(s) failed.\n";
    exit(1);
}
echo "\nAll email-change assertions passed.\n";
