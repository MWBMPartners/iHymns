<?php
/**
 * #2395 / D-105 — the maintenance-page bypass must read the 30-day sign-in cookie
 * WITHOUT starting an admin session. (It used to call isAuthenticated(), which starts
 * the PHP session and, once the idle rule applied, could wipe it.)
 *
 *  Part 1 (always): the bypass function never calls isAuthenticated / initSession /
 *                   session_start / getCurrentUser, and does call the cookie reader.
 *  Part 2 (needs IHYMNS_TEST_DSN, else loud SKIP): the reader, against real rows,
 *                   returns the role for a live token and nothing for an expired token,
 *                   a deactivated user, a malformed token or an unknown one.
 * Usage: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-maintenance-bypass-no-session.php
 */
$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/manage/includes/auth.php';
require_once $web . '/includes/maintenance.php';

$fail = 0;
function chk(string $l, bool $c): void { global $fail; echo ($c ? '  PASS  ' : '  FAIL  ') . $l . "\n"; if (!$c) { $fail++; } }
function stripc(string $src): string {
    $o = '';
    foreach (token_get_all($src) as $t) { if (is_array($t)) { if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; } $o .= $t[1]; } else { $o .= $t; } }
    return $o;
}
$m = stripc((string)file_get_contents($web . '/includes/maintenance.php'));
preg_match('/function maintenanceUserMayBypass\(\)[^{]*\{(.*?)\n\}\n/s', $m, $mm);
$body = $mm[1] ?? '';
chk('found maintenanceUserMayBypass()', $body !== '');
foreach (['isAuthenticated', 'initSession', 'session_start', 'getCurrentUser', 'adoptApiTokenSession'] as $bad) {
    chk("bypass does not call $bad()", !preg_match('/\b' . $bad . '\s*\(/', $body));
}
chk('bypass reads the cookie through adminUserFromAuthCookie()', str_contains($body, 'adminUserFromAuthCookie('));
chk('the PHP session is still not started', session_status() === PHP_SESSION_NONE);

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') { echo "  SKIP  no database - part 2 did NOT run (a gap, not a pass).\n"; exit($fail ? 1 : 0); }
$p = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $p[$k] = $v; }
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($p['host'], $p['user'], $p['pass'], '', (int)$p['port']);
if ($db->connect_errno) { echo "  SKIP  database unreachable\n"; exit($fail ? 1 : 0); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2395_maint';
$db->query("DROP DATABASE IF EXISTS `$name`"); $db->query("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name); $db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$db->query("INSERT INTO tblUsers (Id, Username, Email, PasswordHash, DisplayName, Role, IsActive) VALUES
  (1,'ga','ga@example.test','x','GA','global_admin',1),(2,'off','off@example.test','x','Off','admin',0)");
$live = str_repeat('a', 64); $old = str_repeat('b', 64); $offTok = str_repeat('c', 64);
$ins = $db->prepare('INSERT INTO tblApiTokens (UserId, Token, ExpiresAt) VALUES (?, ?, ?)');
foreach ([[1, $live, gmdate('Y-m-d H:i:s', time() + 86400)], [1, $old, gmdate('Y-m-d H:i:s', time() - 5)], [2, $offTok, gmdate('Y-m-d H:i:s', time() + 86400)]] as [$u, $t, $e]) {
    $h = hash('sha256', $t); $ins->bind_param('iss', $u, $h, $e); $ins->execute();
}
chk('live token → the role', (adminUserFromAuthCookie($db, $live)['role'] ?? '') === 'global_admin');
chk('expired token → nothing', adminUserFromAuthCookie($db, $old) === null);
chk('deactivated user → nothing', adminUserFromAuthCookie($db, $offTok) === null);
chk('unknown token → nothing', adminUserFromAuthCookie($db, str_repeat('d', 64)) === null);
chk('malformed token → nothing', adminUserFromAuthCookie($db, 'nope') === null && adminUserFromAuthCookie($db, '') === null);
chk('still no PHP session after all of that', session_status() === PHP_SESSION_NONE);
$db->query("DROP DATABASE `$name`");
exit($fail ? 1 : 0);
