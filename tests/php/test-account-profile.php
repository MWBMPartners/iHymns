<?php

declare(strict_types=1);

/**
 * iHymns - safer email address changes (#2300, plan phase W0, D-035/D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * Checks that the one place that changes a name or email address follows the rules, and that
 * nothing else in the code can change an address behind its back.
 *
 * Detailed (rule #34: lists come from the tree, never typed here)
 *  1. PURE: the rules table in accountProfileDecide(), the address comparison, the log masking.
 *  2. TREE: every UPDATE of tblUsers that sets Email is found by scanning appWeb/; it must be in
 *     includes/account_profile.php and must set EmailVerified = 0 in the SAME statement. The
 *     three callers (account API, admin API, admin page) must go through the core; the account
 *     API must use the shared identity check and the attempt limit; the core must cancel the
 *     waiting links, take a named lock, mask the address in the log and refuse a used address.
 *  3. REAL DATABASE (IHYMNS_TEST_DSN; a SKIP is printed loudly, never a silent pass): a changed
 *     address resets the confirmed state, a used address is refused, the proof is asked for,
 *     waiting links are cancelled, the change is logged. Name-only edits ask for nothing.
 *
 *   php tests/php/test-account-profile.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
require_once $web . '/includes/account_profile.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

echo "the pure rules\n";
chk('same address, different case and spaces, is not a change', !accountProfileEmailChanged('A@x.org', '  a@X.ORG '));
chk('a different address is a change', accountProfileEmailChanged('a@x.org', 'b@x.org'));
chk('adding an address to an account with none is a change', accountProfileEmailChanged('', 'b@x.org'));
$base = ['emailChanged' => true, 'newEmail' => 'new@x.org', 'usedByOther' => false, 'proofRequired' => true, 'proofOk' => true, 'lastSignInMethod' => false];
$d = fn(array $o) => accountProfileDecide($o + $base);
chk('name only asks for nothing', $d(['emailChanged' => false, 'proofOk' => false, 'usedByOther' => true])['ok'] === true);
chk('a changed address with the proof is accepted', $d([])['ok'] === true && $d([])['reason'] === 'email_changed');
chk('a changed address without the proof is refused 401 reauth_required', ($r = $d(['proofOk' => false])) && !$r['ok'] && $r['status'] === 401 && $r['reason'] === 'reauth_required');
chk('an address another account uses is refused 409 email_in_use', ($r = $d(['usedByOther' => true])) && !$r['ok'] && $r['status'] === 409 && $r['reason'] === 'email_in_use');
chk('a malformed address is refused 400 invalid_email', ($r = $d(['newEmail' => 'nope'])) && !$r['ok'] && $r['status'] === 400 && $r['reason'] === 'invalid_email');
chk('removing the last way to sign in is refused 409', ($r = $d(['newEmail' => '', 'lastSignInMethod' => true])) && !$r['ok'] && $r['status'] === 409 && $r['reason'] === 'last_sign_in_method');
chk('an administrator path (no proof asked) still refuses a used address', ($r = $d(['proofRequired' => false, 'proofOk' => false, 'usedByOther' => true])) && !$r['ok'] && $r['reason'] === 'email_in_use');
chk('the log shows only the first letter and the domain', accountProfileMaskEmail('alice@example.org') === 'a***@example.org' && !str_contains(accountProfileMaskEmail('alice@example.org'), 'lice'));

echo "the tree\n";
$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && substr($f->getFilename(), -4) === '.php' && !str_contains($f->getPathname(), '/lib/')) {
        $files[] = $f->getPathname();
    }
}
$setters = [];
foreach ($files as $path) {
    $src = (string)file_get_contents($path);
    if (preg_match_all('/UPDATE\s+`?tblUsers`?\s+SET\b([^;]*?)\bWHERE/is', $src, $m)) {
        foreach ($m[1] as $setClause) {
            if (preg_match('/\bEmail\s*=/i', $setClause)) {
                $setters[] = [str_replace($repo . '/', '', $path), $setClause];
            }
        }
    }
}
chk('the scan found the core\'s UPDATE (so it can find others)', count($setters) >= 1);
/* The core, and the eraser (which blanks the address, with the confirmed flag, when an account is anonymised). */
$allowed = ['appWeb/public_html/includes/account_profile.php', 'appWeb/public_html/includes/account_lifecycle.php'];
$stray = array_values(array_filter($setters, fn($s) => !in_array($s[0], $allowed, true)));
chk('no UPDATE that sets tblUsers.Email exists outside the core and the eraser', $stray === [], $stray ? $stray[0][0] : '');
$bad = array_values(array_filter($setters, fn($s) => !preg_match('/EmailVerified\s*=\s*0/i', $s[1])));
chk('every UPDATE that sets Email also sets EmailVerified = 0 in the same statement', $bad === []);

$core = (string)file_get_contents($web . '/includes/account_profile.php');
chk('the core cancels waiting confirm, reset and sign-in-code links', str_contains($core, 'tblEmailVerificationTokens WHERE UserId') && str_contains($core, 'tblPasswordResetTokens WHERE UserId') && str_contains($core, 'tblEmailLoginTokens WHERE UserId'));
chk('the core takes a named lock around the used-address check and write', str_contains($core, 'GET_LOCK') && str_contains($core, 'RELEASE_LOCK') && strpos($core, 'GET_LOCK') < strpos($core, 'LOWER(Email) = LOWER(?) AND Id <> ?'));
chk('the core logs with the masked address, never the full one', str_contains($core, "accountProfileMaskEmail(\$newEmail)") && !preg_match("/'email'\s*=>\s*\\\$(newEmail|oldEmail)\b/", $core));
chk('the core really reads whether another account uses the address', str_contains($core, '$usedByOther = $stmt->get_result()->fetch_row() !== null;') && str_contains($core, "'usedByOther' => \$usedByOther"));
chk('the core asks for the proof before looking at other accounts', strpos($core, '$reauth()') < strpos($core, 'GET_LOCK'));

$api = (string)file_get_contents($web . '/api.php');
$caseStart = strpos($api, "case 'auth_update_profile':");
$caseEnd = strpos($api, "case 'auth_update_avatar_service':", $caseStart);
$case = substr($api, $caseStart, $caseEnd - $caseStart);
chk('the account API goes through the core', str_contains($case, 'accountProfileApply('));
chk('the account API uses the one shared identity check', str_contains($case, '_accountDeleteReauth('));
chk('the account API applies the attempt limit and records wrong proofs', str_contains($case, 'accountProfileRateLimited(') && str_contains($case, 'accountProfileRecordFailure('));
chk('the account API contains no SQL write of its own to tblUsers', !preg_match('/UPDATE\s+tblUsers/i', $case));
chk('the account API answers with a machine reason', str_contains($case, "'reason' => \$result['reason']"));
$adminStart = strpos($api, 'updateUserProfile($targetId');
chk('the admin API calls the shared function', $adminStart !== false);
$users = (string)file_get_contents($web . '/manage/users.php');
chk('the admin page calls the shared function and tells the person about confirming', str_contains($users, 'updateUserProfile($targetId') && str_contains($users, 'must be confirmed'));
$auth = (string)file_get_contents($web . '/manage/includes/auth.php');
$fs = strpos($auth, 'function updateUserProfile(');
$fe = strpos($auth, 'function ', $fs + 10);
chk('updateUserProfile() delegates to the core and holds no SQL', str_contains(substr($auth, $fs, $fe - $fs), 'accountProfileApply(') && !preg_match('/UPDATE\s+tblUsers/i', substr($auth, $fs, $fe - $fs)));
chk('the notice to the old address has both templates (now the W4 security notice)', is_file($web . '/includes/email-templates/account-security-notice.txt.php') && is_file($web . '/includes/email-templates/account-security-notice.html.php'));
$docs = (string)file_get_contents($web . '/api-docs.yaml');
$ds = strpos($docs, 'action=auth_update_profile:');
$de = strpos($docs, 'action=auth_change_password:', $ds);
$docCase = substr($docs, $ds, $de - $ds);
chk('api-docs.yaml documents the proof fields and the reasons', str_contains($docCase, 'password:') && str_contains($docCase, 'email_in_use') && str_contains($docCase, 'reauth_required'));
$js = (string)file_get_contents($web . '/js/modules/settings.js');
chk('the page branches on the reason word, not the sentence, and says the new address must be confirmed', str_contains($js, "result.reason === 'reauth_required'") && str_contains($js, 'must be confirmed'));

echo "a real database\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail === 0 ? 0 : 1);
}
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($hh, $us, $pw, '', $pt);
if ($db->connect_errno) {
    echo "  SKIP  cannot connect - the real-rows checks did NOT run.\n";
    exit($fail === 0 ? 0 : 1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2300_profile';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$schema = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
$db->multi_query($schema);
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
if (!function_exists('logActivity')) {
    function logActivity(string $a, string $t, string $id, array $d = [], string $o = 'success', ?int $u = null): void { $GLOBALS['__log'][] = [$a, $d]; }
}
$GLOBALS['__log'] = [];
$db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, EmailVerified, PasswordHash, Role) VALUES (1,'u1','One','one@x.org',1,'h','user'),(2,'u2','Two','two@x.org',1,'h','user')");
$db->query("INSERT INTO tblEmailVerificationTokens (TokenHash, UserId, Email, ExpiresAt) VALUES (REPEAT('a',64),1,'one@x.org',NOW() + INTERVAL 1 DAY)");
$db->query("INSERT INTO tblPasswordResetTokens (Token, UserId, ExpiresAt) VALUES (REPEAT('b',64),1,NOW() + INTERVAL 1 DAY)");
$yes = fn(): array => ['ok' => true];
$no  = fn(): array => ['ok' => false, 'status' => 401, 'reason' => 'wrong_password'];
$one = fn() => $db->query('SELECT Email, EmailVerified, DisplayName FROM tblUsers WHERE Id = 1')->fetch_assoc();

$r = accountProfileApply($db, 1, 'Renamed', 'ONE@x.org', ['reauth' => $no]);
chk('name only (same address, other case) asks for nothing', $r['ok'] && $one()['DisplayName'] === 'Renamed' && (int)$one()['EmailVerified'] === 1);
$r = accountProfileApply($db, 1, 'One', 'new@x.org', ['reauth' => $no]);
chk('a wrong proof refuses the change and leaves the address', !$r['ok'] && $one()['Email'] === 'ONE@x.org' || $one()['Email'] === 'one@x.org');
$r = accountProfileApply($db, 1, 'One', 'two@x.org', ['reauth' => $yes]);
chk('an address another account uses is refused 409', !$r['ok'] && $r['status'] === 409 && $r['reason'] === 'email_in_use');
$r = accountProfileApply($db, 1, 'One', 'new@x.org', ['reauth' => $yes]);
$row = $one();
chk('the change is accepted, and the new address is NOT confirmed', $r['ok'] && $row['Email'] === 'new@x.org' && (int)$row['EmailVerified'] === 0);
chk('waiting confirm and reset links were cancelled', (int)$db->query('SELECT COUNT(*) FROM tblEmailVerificationTokens WHERE UserId = 1')->fetch_row()[0] === 0 && (int)$db->query('SELECT COUNT(*) FROM tblPasswordResetTokens WHERE UserId = 1')->fetch_row()[0] === 0);
$logged = array_filter($GLOBALS['__log'], fn($l) => $l[0] === 'user.profile_edit' && in_array('Email', $l[1]['fields'] ?? [], true));
chk('the change was logged, without the full address', count($logged) === 1 && !str_contains(json_encode($logged), 'new@x.org'));
$db->query("DROP DATABASE `{$name}`");
exit($fail === 0 ? 0 : 1);
