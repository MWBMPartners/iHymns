<?php
/**
 * #2395 / D-106 - the Opus re-check of the admin session fixes. Real database: a SKIP is a gap, never a pass.
 *
 *  1. (pure half is in test-admin-signed-out-response.php)
 *  3. A sign-in whose new token row could not be saved must not bounce the person straight back out.
 *  4. The migration gives existing sign-ins a last-used time so daily admins are not asked once.
 *  5. Adopting a sign-in drops the form code made for nobody.
 *  6. An admin resetting their OWN password stays signed in in this browser.
 *  7. A person switching under an open session is told who they are now.
 *  8. Both ended-session reasons are written to the activity log.
 *  9. A password sign-in KEEPS the same person's live sign-in (the browser and the public app share it), and renews it.
 *  #2408 (final re-check, 12 small items): 1 password-only window ends on sign out everywhere, 2 reuse renews, 3 one time-out one row,
 *      5 migration marker-only on an existing column, 10 return address.
 * 14. A database error does not sign people out; a dropped session gets a new session id.
 *
 * Usage: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-admin-recheck-2395.php
 */
$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
ob_start();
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
$name = 'ihymns_t2395_recheck';
$db->query("DROP DATABASE IF EXISTS `$name`");
$db->query("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name); $db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$GLOBALS['_mysqliConnection'] = $db;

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
function tokenExists(string $raw): bool {
    global $db; $h = hash('sha256', $raw);
    $s = $db->prepare('SELECT 1 FROM tblApiTokens WHERE Token = ? AND ExpiresAt > UTC_TIMESTAMP()'); $s->bind_param('s', $h); $s->execute();
    $r = $s->get_result()->fetch_row(); $s->close(); return $r !== null;
}
function logged(string $action, string $needle = ''): int {
    global $db;
    $s = $db->prepare('SELECT COUNT(*) FROM tblActivityLog WHERE Action = ? AND (? = \'\' OR Details LIKE ?)');
    $like = '%' . $needle . '%';
    $s->bind_param('sss', $action, $needle, $like); $s->execute();
    $n = (int)$s->get_result()->fetch_row()[0]; $s->close(); return $n;
}

say("3 - a sign-in whose token row cannot be saved\n");
fresh(null);
$db->query('RENAME TABLE tblApiTokens TO tblApiTokens_gone');
$u = attemptLogin('ann', 'correct horse');
$db->query('RENAME TABLE tblApiTokens_gone TO tblApiTokens');
chk('the correct password still signs in', $u !== null && ($_SESSION['user_id'] ?? 0) === 1);
chk('the session is marked password-only with a short end time', ($_SESSION['admin_password_only_until'] ?? 0) > time() && ($_SESSION['admin_password_only_until'] ?? 0) <= time() + 4 * 3600);
$_SESSION['admin_token_checked'] = time() - 600;
chk('the next page after the minute is NOT bounced out for want of a token', isAuthenticated() && ($_SESSION['user_id'] ?? 0) === 1);
$_SESSION['admin_password_only_until'] = time() - 1; $_SESSION['admin_token_checked'] = time() - 600;
chk('...but once the short life is over the missing sign-in ends the session', !isAuthenticated());

chk('the password-only window is EXACTLY two hours', ADMIN_PASSWORD_ONLY_SECONDS === 7200);
say("3b - password-only: a changed password ends the session (round 3, item 5, 7, 6)\n");
fresh(null);
$okRows = logged('auth.login', 'password_only_no_token');
$allRows = (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE Action = 'auth.login' AND Result = 'success'")->fetch_row()[0];
$db->query('RENAME TABLE tblApiTokens TO tblApiTokens_gone');
attemptLogin('ann', 'correct horse');
$db->query('RENAME TABLE tblApiTokens_gone TO tblApiTokens');
chk('exactly ONE success row for a password-only sign-in', (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE Action = 'auth.login' AND Result = 'success'")->fetch_row()[0] === $allRows + 1);
chk('...and it carries the password-only reason', logged('auth.login', 'password_only_no_token') === $okRows + 1);
$_SESSION['admin_token_checked'] = time() - 600;
chk('same password a minute later: still signed in', adminSessionBacked(time()) === true);
$newHash = password_hash('another', PASSWORD_DEFAULT);
$db->query("UPDATE tblUsers SET PasswordHash = '" . $db->real_escape_string($newHash) . "' WHERE Id = 1");
$_SESSION['admin_token_checked'] = time() - 600;
chk('password changed elsewhere: the password-only session ends', adminSessionBacked(time()) === false);
$db->query("UPDATE tblUsers SET PasswordHash = '" . $db->real_escape_string($hash) . "' WHERE Id = 1");
fresh(null);
attemptLogin('ann', 'correct horse');
chk('a sign-in that minted fine leaves no password-only marker', !isset($_SESSION['admin_password_only_until']));

say("#2408-1 - sign out everywhere also ends a password-only session\n");
fresh(null);
$db->query('RENAME TABLE tblApiTokens TO tblApiTokens_gone');
attemptLogin('ann', 'correct horse');
$db->query('RENAME TABLE tblApiTokens_gone TO tblApiTokens');
chk('#2408-1: this is a password-only session', ($_SESSION['admin_password_only_until'] ?? 0) > time());
$_SESSION['admin_password_only_since'] = time() - 100;   /* it began a while ago */
$_SESSION['admin_token_checked'] = time() - 600;
chk('#2408-1: before any sign-out it stays alive', adminSessionBacked(time()) === true);
apiTokenRevokeAllForUser($db, 1, null, 'test');
$_SESSION['admin_token_checked'] = time() - 600;
chk('#2408-1: after "sign out everywhere" the password-only session ends', adminSessionBacked(time()) === false);
fresh(null);
$db->query('RENAME TABLE tblApiTokens TO tblApiTokens_gone');
attemptLogin('ann', 'correct horse');
$db->query('RENAME TABLE tblApiTokens_gone TO tblApiTokens');
$_SESSION['admin_token_checked'] = time() - 600;
chk('#2408-1: a sign-out that happened BEFORE this sign-in does not end it', adminSessionBacked(time()) === true);

say("#2408-2 - reusing the same person's live sign-in renews it\n");
$reuse = mkToken(1, 10);
$db->query("UPDATE tblApiTokens SET ExpiresAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 DAY) WHERE Token = '" . hash('sha256', $reuse) . "'");
fresh($reuse);
attemptLogin('ann', 'correct horse');
$exp = strtotime($db->query("SELECT ExpiresAt FROM tblApiTokens WHERE Token = '" . hash('sha256', $reuse) . "'")->fetch_row()[0] . ' UTC');
chk('#2408-2: the reused sign-in got a fresh 30 days', $exp - time() > 29 * 86400);
$ended = mkToken(1, 10);
$db->query("UPDATE tblApiTokens SET ExpiresAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE Token = '" . hash('sha256', $ended) . "'");
fresh($ended);
attemptLogin('ann', 'correct horse');
chk('#2408-2: an ended sign-in is never brought back to life', !tokenExists($ended));

say("#2408-3 - one time-out writes one activity row\n");
$sess = ['login_stale_logged' => true];
chk('#2408-3: the idle check already logged it: the sign-in page does not log again', adminStaleLoginShouldLog($sess, 7) === false);
chk('#2408-3: ...and a refresh of the sign-in page still does not', adminStaleLoginShouldLog($sess, 7) === false);
$sess2 = [];
chk('#2408-3: a refused cookie nobody logged yet is logged once', adminStaleLoginShouldLog($sess2, 7) === true && adminStaleLoginShouldLog($sess2, 7) === false);

say("#2408-10 - the page to return to\n");
chk('#2408-10: a posted form keeps its safe query string', adminRememberPageTarget(['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_MODE' => 'navigate', 'REQUEST_URI' => '/manage/users?id=5&x=1'], ['id' => '5', 'x' => '1']) === '/manage/users?id=5&x=1');
chk('#2408-10: a posted form with ?action= returns by path only', adminRememberPageTarget(['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_MODE' => 'navigate', 'REQUEST_URI' => '/manage/users?action=save&id=5'], ['action' => 'save', 'id' => '5']) === '/manage/users');
chk('#2408-10: a POST from a browser that sends no fetch header is not remembered', adminRememberPageTarget(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/manage/users'], []) === null);

say("14 - a database error does not sign people out\n");
$t = mkToken(1, 10);
signedInSession(1, $t);
$db->query('RENAME TABLE tblApiTokens TO tblApiTokens_gone');
$still = adminSessionBacked(time());
$db->query('RENAME TABLE tblApiTokens_gone TO tblApiTokens');
chk('the check fails on a database error and the session is KEPT', $still === true && ($_SESSION['user_id'] ?? 0) === 1);

say("14 - a dropped session gets a new session id\n");
$t = mkToken(1, 10);
signedInSession(1, $t);
$before = session_id();
$db->query("DELETE FROM tblApiTokens WHERE Token = '" . hash('sha256', $t) . "'");
$ok = isAuthenticated();
chk('the dead sign-in ends the session', !$ok && empty($_SESSION['user_id']));
chk('...and the session id was changed', session_id() !== '' && session_id() !== $before);

say("8 - both ended-session reasons are logged\n");
chk('sign-in ended is logged', logged('auth.session_ended', 'sign_in_ended') >= 1);
$t = mkToken(1, 600);
signedInSession(1, $t);
$_SESSION['last_activity'] = time() - 7200; $_SESSION['admin_idle_limit'] = 3600;
$db->query("DELETE FROM tblApiTokens WHERE Token = '" . hash('sha256', $t) . "'");
$timeouts = logged('auth.session_timeout');
isAuthenticated();
chk('timed out and could not be re-adopted is logged', logged('auth.session_timeout') === $timeouts + 1);

say("5 - adopting drops the form code made for nobody\n");
$t = mkToken(1, 10);
fresh($t);
$_SESSION['csrf_token'] = 'made-for-nobody.0';
chk('adopted', isAuthenticated() && ($_SESSION['user_id'] ?? 0) === 1);
chk('the stale code is gone', ($_SESSION['csrf_token'] ?? '') !== 'made-for-nobody.0');

say("7 - switching person under an open session says so\n");
$ta = mkToken(1, 10); $tb = mkToken(2, 10);
signedInSession(1, $ta);
$_COOKIE['ihymns_auth'] = $tb;
chk('switched to bob', isAuthenticated() && ($_SESSION['user_id'] ?? 0) === 2);
chk('a notice names the new person', str_contains((string)($_SESSION['admin_notice'] ?? ''), 'You are now signed in as bob'));
signedInSession(1, $ta);
isAuthenticated();
chk('no notice when it is the same person', empty($_SESSION['admin_notice']));

say("9 - a password sign-in KEEPS the same person's live sign-in (browser and public app share it)\n");
$old = mkToken(1, 10); $other = mkToken(2, 10);
$db->query("UPDATE tblApiTokens SET AdminLastUsedAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 40 DAY) WHERE Token = '" . hash('sha256', $old) . "'");
$before = (int)$db->query("SELECT COUNT(*) FROM tblApiTokens WHERE UserId = 1")->fetch_row()[0];
fresh($old);
$u = attemptLogin('ann', 'correct horse');
chk('signed in', $u !== null);
chk("the same person's old sign-in still works (the public app's Bearer token is not ended)", tokenExists($old));
chk('...and no extra sign-in was made', (int)$db->query("SELECT COUNT(*) FROM tblApiTokens WHERE UserId = 1")->fetch_row()[0] === $before);
chk('...and the browser still carries it', ($_COOKIE['ihymns_auth'] ?? '') === $old);
$stamp = $db->query("SELECT AdminLastUsedAt FROM tblApiTokens WHERE Token = '" . hash('sha256', $old) . "'")->fetch_row()[0];
chk('...and it was stamped as used in the admin area just now', $stamp !== null && abs(strtotime($stamp . ' UTC') - time()) < 10);
$_SESSION['admin_token_checked'] = time() - 600;
chk('the next page after the minute stays signed in', adminSessionBacked(time()) === true);
fresh($other);
$u = attemptLogin('ann', 'correct horse');
chk("someone else's cookie sign-in is left alone", $u !== null && tokenExists($other));
chk("...and Ann got her own new sign-in", ($_COOKIE['ihymns_auth'] ?? '') !== $other && tokenExists((string)($_COOKIE['ihymns_auth'] ?? '')));
fresh(null);
attemptLogin('ann', 'correct horse');
chk('no cookie at all: a new sign-in is made', tokenExists((string)($_COOKIE['ihymns_auth'] ?? '')));
say("9b - S2: signing out everywhere still ends the admin session\n");
$t = mkToken(1, 10);
signedInSession(1, $t);
apiTokenRevokeAllForUser($db, 1, null, 'test');
chk('the session is no longer backed', adminSessionBacked(time()) === false);

say("6 - an admin resetting their own password stays signed in\n");
$t = mkToken(1, 10);
signedInSession(1, $t);
changeUserPassword(1, 'a brand new password');
chk('the old sign-in is ended', !tokenExists($t));
$h = hash('sha256', (string)($_COOKIE['ihymns_auth'] ?? ''));
chk('this browser has a fresh sign-in recorded', preg_match('/^[a-f0-9]{64}$/', $h) === 1 && $h !== hash('sha256', $t));
$_SESSION['admin_token_checked'] = time() - 600;
chk('the next page is not signed out', adminSessionBacked(time()) === true);

say("4 - the migration fills existing rows\n");
$db->query("ALTER TABLE tblApiTokens DROP COLUMN AdminLastUsedAt");
$tt = bin2hex(random_bytes(32)); $hh = hash('sha256', $tt);
$exp = gmdate('Y-m-d H:i:s', time() + 86400); $seen = gmdate('Y-m-d H:i:s', time() - 3600);
$s = $db->prepare('INSERT INTO tblApiTokens (UserId, Token, ExpiresAt, LastSeenAt) VALUES (1,?,?,?)'); $s->bind_param('sss', $hh, $exp, $seen); $s->execute(); $s->close();
/* Round 3, item 13: run the REAL migration script (not a copy of its SQL) against this database. */
define('DB_HOST', $p['host']); define('DB_USER', $p['user']); define('DB_PASS', $p['pass']);
define('DB_NAME', $name); define('DB_PORT', (int)$p['port']);
$migFile = $repo . '/appWeb/.sql/migrate-admin-token-last-used.php';
$sentinel = static function () use ($db): bool {
    return $db->query("SELECT 1 FROM tblAppSettings WHERE SettingKey = 'admin_token_backfill_done'")->fetch_row() !== null;
};
/* a failed backfill must be reported and must NOT count as done */
$db->query('RENAME TABLE tblAppSettings TO tblAppSettings_gone');
ob_start(); include $migFile; $out = (string)ob_get_clean();
$db->query('RENAME TABLE tblAppSettings_gone TO tblAppSettings');
chk('a failed backfill is reported as an ERROR, not as complete', str_contains($out, 'ERROR') && !str_contains($out, 'Migration complete'));
chk('...and is not recorded as done', !$sentinel());
/* #2408-5: the "backfill owed" note is written before the column, so a failed run adds nothing and a re-run does both. */
chk('a failed run leaves the column unadded (the re-run will add it AND backfill)', $db->query("SHOW COLUMNS FROM tblApiTokens LIKE 'AdminLastUsedAt'")->num_rows === 0);
/* a re-run does the backfill */
ob_start(); include $migFile; $out = (string)ob_get_clean();
chk('a re-run completes', str_contains($out, 'Migration complete') && !str_contains($out, 'ERROR'));
$r = $db->query("SELECT AdminLastUsedAt FROM tblApiTokens WHERE Token = '$hh'")->fetch_row();
chk('an existing sign-in gets its last-seen time as the admin last-used time', ($r[0] ?? null) !== null && abs(strtotime($r[0] . ' UTC') - strtotime($seen . ' UTC')) < 5);
chk('...and it is recorded as done', $sentinel());
/* real data is never rewritten by a further run */
$db->query("UPDATE tblApiTokens SET AdminLastUsedAt = '2020-01-01 00:00:00' WHERE Token = '$hh'");
ob_start(); include $migFile; ob_end_clean();
chk('a further run does not rewrite existing values', $db->query("SELECT AdminLastUsedAt FROM tblApiTokens WHERE Token = '$hh'")->fetch_row()[0] === '2020-01-01 00:00:00');

/* #2408-5: the column already exists and was never given the marker (an older site): only the marker is written;
   a sign-in never used in admin must NOT be given an admin last-used time. */
$db->query("DELETE FROM tblAppSettings WHERE SettingKey IN ('admin_token_backfill_done','admin_token_backfill_started')");
$nu = bin2hex(random_bytes(32)); $nh = hash('sha256', $nu);
$exp2 = gmdate('Y-m-d H:i:s', time() + 86400);
$s = $db->prepare('INSERT INTO tblApiTokens (UserId, Token, ExpiresAt, LastSeenAt, AdminLastUsedAt) VALUES (1,?,?,UTC_TIMESTAMP(),NULL)'); $s->bind_param('ss', $nh, $exp2); $s->execute(); $s->close();
ob_start(); include $migFile; $out = (string)ob_get_clean();
chk('#2408-5: an existing column + no marker: completes', str_contains($out, 'Migration complete') && !str_contains($out, 'ERROR'));
chk('#2408-5: a never-used-in-admin sign-in is NOT given an admin last-used time', $db->query("SELECT AdminLastUsedAt FROM tblApiTokens WHERE Token = '$nh'")->fetch_row()[0] === null);
chk('#2408-5: ...and the marker is written', $sentinel());

$db->query("DROP DATABASE `$name`");
exit($fail ? 1 : 0);
