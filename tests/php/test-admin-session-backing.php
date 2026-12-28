<?php
/**
 * #2395 / D-105 / D-106 - the admin browser session must be backed by a live sign-in, and the
 * "Admin sign-in length" setting must really make people type their password again.
 *
 * Security review findings S1 (the setting never asked for a password: the 30-day cookie silently
 * signed people straight back in) and S2 (the admin session never checked the sign-in still existed,
 * so signing out in the public app, "sign out everywhere" or a password change left it alive for 24
 * hours). Real database: a SKIP is printed loudly and is a gap, never a pass.
 *
 * Usage: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-admin-session-backing.php
 */
$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
ob_start();                                   /* so session_start() / setcookie() never trip "headers already sent" */
session_save_path(sys_get_temp_dir());
require_once $web . '/manage/includes/auth.php';

$fail = 0;
function say(string $s): void { fwrite(STDOUT, $s); }
function chk(string $l, bool $c): void { global $fail; say(($c ? '  PASS  ' : '  FAIL  ') . $l . "\n"); if (!$c) { $fail++; } }

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') { say("  SKIP  no database - NOTHING here ran (a gap, not a pass).\n"); exit(0); }
$p = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $p[$k] = $v; }
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($p['host'], $p['user'], $p['pass'], '', (int)$p['port']);
if ($db->connect_errno) { say("  SKIP  database unreachable\n"); exit(0); }
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2395_backing';
$db->query("DROP DATABASE IF EXISTS `$name`");
$db->query("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name); $db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$GLOBALS['_mysqliConnection'] = $db;          /* getDbMysqli() hands back this handle */

$hash = password_hash('correct horse', PASSWORD_DEFAULT);
$stmt = $db->prepare("INSERT INTO tblUsers (Id, Username, Email, PasswordHash, DisplayName, Role, IsActive) VALUES
  (1,'ann','ann@example.test',?,'Ann','global_admin',1),(2,'bob','bob@example.test',?,'Bob','admin',1)");
$stmt->bind_param('ss', $hash, $hash); $stmt->execute(); $stmt->close();

function mkToken(int $uid, ?int $adminLastAgo, int $createdAgo = 0): string {
    global $db;
    $raw = bin2hex(random_bytes(32)); $h = hash('sha256', $raw);
    $exp = gmdate('Y-m-d H:i:s', time() + 20 * 86400);
    $created = gmdate('Y-m-d H:i:s', time() - $createdAgo);
    $last = $adminLastAgo === null ? null : gmdate('Y-m-d H:i:s', time() - $adminLastAgo);
    $s = $db->prepare('INSERT INTO tblApiTokens (UserId, Token, ExpiresAt, CreatedAt, AdminLastUsedAt) VALUES (?,?,?,?,?)');
    $s->bind_param('issss', $uid, $h, $exp, $created, $last); $s->execute(); $s->close();
    return $raw;
}
function setting(?int $minutes): void {
    global $db;
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = 'admin_idle_timeout_minutes'");
    if ($minutes !== null) { $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('admin_idle_timeout_minutes', '" . (int)$minutes . "')"); }
}
function fresh(?string $cookie): void {
    initSession();
    $_SESSION = [];
    unset($_COOKIE['ihymns_auth']);
    if ($cookie !== null) { $_COOKIE['ihymns_auth'] = $cookie; }
}
function signedInSession(int $uid, string $cookie, int $checkedAgo = 120): void {
    fresh($cookie);
    $_SESSION['user_id'] = $uid; $_SESSION['username'] = $uid === 1 ? 'ann' : 'bob';
    $_SESSION['last_activity'] = time(); $_SESSION['admin_idle_limit'] = 30 * 86400;
    $_SESSION['admin_token_checked'] = time() - $checkedAgo;
    $_SESSION['csrf_token'] = 'formcode';
}
function adminLast(string $raw): ?string {
    global $db; $h = hash('sha256', $raw);
    $s = $db->prepare('SELECT AdminLastUsedAt FROM tblApiTokens WHERE Token = ?'); $s->bind_param('s', $h); $s->execute();
    $r = $s->get_result()->fetch_row(); $s->close(); return $r[0] ?? null;
}

say("S1 - the sign-in length setting is honoured when the cookie tries to sign someone back in\n");
setting(null);
$t = mkToken(1, null, 0);
fresh($t);
chk('a fresh sign-in is adopted', isAuthenticated() && ($_SESSION['user_id'] ?? 0) === 1);
chk('adoption keeps the browser cookie as the sign-in behind the session', ($_COOKIE['ihymns_auth'] ?? '') === $t && !isset($_SESSION['admin_token_hash']));
chk('adoption stamps the last-used time', adminLast($t) !== null && abs(strtotime(adminLast($t) . ' UTC') - time()) < 5);

setting(60);
$t = mkToken(1, 2 * 86400);
fresh($t);
chk('limit 1 hour, last used 2 days ago: NOT adopted (password needed)', !isAuthenticated() && empty($_SESSION['user_id']));
$t = mkToken(1, 600);
fresh($t);
chk('limit 1 hour, last used 10 minutes ago: adopted (setting honoured at adoption)', isAuthenticated() && ($_SESSION['user_id'] ?? 0) === 1);
$t = mkToken(1, null, 2 * 86400);
fresh($t);
chk('limit 1 hour, never used for admin, created 2 days ago: NOT adopted (creation time counts)', !isAuthenticated());
setting(null);
$t = mkToken(1, 10 * 86400);
fresh($t);
chk('default (30 days), last used 10 days ago: adopted', isAuthenticated());
$t = mkToken(1, 31 * 86400);
fresh($t);
chk('default (30 days), last used 31 days ago: NOT adopted', !isAuthenticated());
setting(100000);
$t = mkToken(1, 31 * 86400);
fresh($t);
chk('a number above 30 days is capped at 30 days, never longer than the sign-in itself', !isAuthenticated());
chk('the cap is a pure function', adminIdleLimitFromSetting('100000') === 30 * 86400 && adminIdleLimitFromSetting('525600') === 30 * 86400);
setting(60);
$t = mkToken(1, 600);
signedInSession(1, $t);
$_SESSION['last_activity'] = time() - 7200; $_SESSION['admin_idle_limit'] = 3600;
$db->query("UPDATE tblApiTokens SET AdminLastUsedAt = '" . gmdate('Y-m-d H:i:s', time() - 7200) . "' WHERE Token = '" . hash('sha256', $t) . "'");
chk('a session that sat unused past the limit is NOT silently signed back in', !isAuthenticated() && empty($_SESSION['user_id']));
setting(null);

say("S1b - form code kept only for the SAME person\n");
$t1 = mkToken(1, 600);
signedInSession(1, $t1);
$_SESSION['last_activity'] = time() - 7200; $_SESSION['admin_idle_limit'] = 3600;
chk('stale session, same person re-adopted: form code kept', isAuthenticated() && ($_SESSION['csrf_token'] ?? '') === 'formcode');
$t2 = mkToken(2, 600);
signedInSession(1, $t1);
$_SESSION['last_activity'] = time() - 7200; $_SESSION['admin_idle_limit'] = 3600;
$_COOKIE['ihymns_auth'] = $t2;
chk('stale session, cookie belongs to someone else: they get THEIR own session and NOT the first form code',
    isAuthenticated() && ($_SESSION['user_id'] ?? 0) === 2 && ($_SESSION['csrf_token'] ?? '') !== 'formcode');

say("S2 - the session dies when its sign-in is gone\n");
$t = mkToken(1, 3600);
signedInSession(1, $t);
chk('live sign-in: still signed in, last-used time refreshed', isAuthenticated() && abs(strtotime(adminLast($t) . ' UTC') - time()) < 5);
$db->query("DELETE FROM tblApiTokens WHERE Token = '" . hash('sha256', $t) . "'");
signedInSession(1, $t);
chk('sign-in deleted (signed out in the public app): the admin session is wiped', !isAuthenticated() && empty($_SESSION['user_id']));
$t = mkToken(1, 10);
signedInSession(1, $t);
apiTokenRevokeAllForUser($db, 1, null, 'test');
chk('"sign out everywhere" / password change ends it too', !isAuthenticated() && empty($_SESSION['user_id']));
signedInSession(1, mkToken(1, 10));
unset($_COOKIE['ihymns_auth']);
chk('cookie missing: wiped', !isAuthenticated() && empty($_SESSION['user_id']));
$ta = mkToken(1, 10); $tb = mkToken(2, 10);
signedInSession(1, $ta);
$_COOKIE['ihymns_auth'] = $tb;
chk('cookie belongs to someone else: the first person\'s session is not kept', isAuthenticated() && ($_SESSION['user_id'] ?? 0) === 2);
$t = mkToken(1, 10);
signedInSession(1, $t, 10);
$db->query("DELETE FROM tblApiTokens WHERE Token = '" . hash('sha256', $t) . "'");
chk('checked less than a minute ago: not asked again (throttled)', isAuthenticated());
$t = mkToken(1, 10);
signedInSession(1, $t);
$db->query("UPDATE tblUsers SET IsActive = 0 WHERE Id = 1");
chk('account switched off: wiped', !isAuthenticated());
$db->query("UPDATE tblUsers SET IsActive = 1 WHERE Id = 1");

say("Login\n");
fresh(null);
$u = attemptLogin('ann', 'correct horse');
chk('attemptLogin signs in', $u !== null && ($_SESSION['user_id'] ?? 0) === 1);
chk('attemptLogin sets the idle limit for this session', (int)($_SESSION['admin_idle_limit'] ?? 0) >= 300);
chk('attemptLogin sets last_activity', abs((int)($_SESSION['last_activity'] ?? 0) - time()) < 5);
$h = hash('sha256', (string)($_COOKIE['ihymns_auth'] ?? ''));
chk('attemptLogin records the new sign-in (the cookie the browser will send)', preg_match('/^[a-f0-9]{64}$/', $h) === 1);
$s = $db->prepare('SELECT AdminLastUsedAt FROM tblApiTokens WHERE Token = ?'); $s->bind_param('s', $h); $s->execute();
$row = $s->get_result()->fetch_row(); $s->close();
chk('attemptLogin stamps the last-used time on that sign-in', ($row[0] ?? null) !== null);

say("Not yet migrated\n");
$db->query('ALTER TABLE tblApiTokens DROP COLUMN AdminLastUsedAt');
if (function_exists('adminTokenColumnReady')) { adminTokenColumnReady($db, true); }
$t = bin2hex(random_bytes(32)); $hh = hash('sha256', $t);
$exp = gmdate('Y-m-d H:i:s', time() + 86400);
$s = $db->prepare('INSERT INTO tblApiTokens (UserId, Token, ExpiresAt) VALUES (1,?,?)'); $s->bind_param('ss', $hh, $exp); $s->execute(); $s->close();
fresh($t);
chk('without the column the site behaves as before (adopts, no error)', isAuthenticated() && ($_SESSION['user_id'] ?? 0) === 1);

$db->query("DROP DATABASE `$name`");
exit($fail ? 1 : 0);
