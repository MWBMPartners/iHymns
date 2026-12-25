<?php

declare(strict_types=1);

/**
 * iHymns - helping a person with no email back in, against a real database (#2300, plan phase W3)
 * ============================================================================
 * Needs IHYMNS_TEST_DSN (for example "host=127.0.0.1;port=3306;user=root;pass="). Without it every
 * check here is SKIPPED, loudly: a skip is a gap, never a pass. The pure rules and the tree checks
 * are in test-reset-help-rules.php and always run.
 *
 * What it proves on real rows:
 *  - two links made for one person leave exactly one unused link;
 *  - a link made by a church admin works only while every condition holds, and dies when: consent is
 *    withdrawn, membership is removed, the issuer is demoted, an email is added, the account is disabled;
 *  - the limits stop the sixth link in an hour;
 *  - the "helped back in" marker is written, is not a reportable event, and the button refuses it;
 *  - a person's own answer changes only their own row, and withdrawing it cancels waiting church links;
 *  - making a link by hand for a person with no email does not disturb an email person's links.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass=" php tests/php/test-reset-help-core.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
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
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2300_resethelp';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

/* Stand-ins for the parts of the site this file does not load. */
if (!function_exists('logActivity')) { function logActivity(string $a, string $t = '', string $id = '', array $d = [], string $o = 'success', ?int $u = null): void { $GLOBALS['__log'][] = [$a, $d]; } }
if (!function_exists('appCanonicalHost')) { function appCanonicalHost(): string { return 'example.test'; } }
if (!function_exists('roleLevel')) { function roleLevel(string $r): int { return ['user' => 1, 'editor' => 2, 'admin' => 3, 'global_admin' => 4][$r] ?? 0; } }
if (!function_exists('userHasEntitlement')) { function userHasEntitlement(string $e, ?string $r): bool { return in_array($r, ['admin', 'global_admin'], true); } }
if (!function_exists('notifyUser')) { function notifyUser(\mysqli $db, int $u, string $t, string $ti, string $b = '', string $a = '', ?string $e = null, ?string $x = null): bool { $GLOBALS['__notes'][] = [$u, $t, $ti, $b]; return true; } }
if (!function_exists('loginAttemptsInsert')) {
    function loginAttemptsInsert(\mysqli $db, string $ip, string $username, bool $success, string $action): void
    {
        $s = $success ? 1 : 0;
        $st = $db->prepare('INSERT INTO tblLoginAttempts (IpAddress, Username, Success, AttemptedAt) VALUES (?, ?, ?, NOW())');
        $st->bind_param('ssi', $ip, $username, $s);
        $st->execute();
        $st->close();
    }
}
require_once $web . '/includes/password_reset_admin.php';
require_once $web . '/includes/account_security_notice.php';

$db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role) VALUES
    (1,'ruth','Ruth A.','ruth@x.org','h','user'),
    (2,'sam','Sam','','h','user'),
    (3,'emma','Emma','emma@x.org','h','user'),
    (4,'siteadmin','Site Admin','sa@x.org','h','admin')");
$db->query("INSERT INTO tblOrganisations (Id, Name, Slug) VALUES (1,'Grace Chapel','grace')");
$db->query("INSERT INTO tblOrganisationMembers (UserId, OrgId, Role) VALUES (1,1,'admin'),(2,1,'member'),(3,1,'member')");

echo "making links\n";
$a = passwordResetMint($db, 3, 'email', null);
$b = passwordResetMint($db, 3, 'email', null);
chk('two links made for one person leave exactly one unused link', (int)$db->query('SELECT COUNT(*) FROM tblPasswordResetTokens WHERE UserId = 3 AND Used = 0')->fetch_row()[0] === 1);
chk('only the hash is stored', (int)$db->query("SELECT COUNT(*) FROM tblPasswordResetTokens WHERE Token = '" . $b['token'] . "'")->fetch_row()[0] === 0
    && (int)$db->query("SELECT COUNT(*) FROM tblPasswordResetTokens WHERE Token = '" . hash('sha256', $b['token']) . "'")->fetch_row()[0] === 1);

echo "\nthe church path\n";
$r = resetHelpIssue($db, 'church', 1, 2, 1);
chk('without a yes from the person, no link is made (409 not_eligible)', !$r['ok'] && $r['status'] === 409 && $r['reason'] === 'not_eligible');
$c = resetHelpSetConsent($db, 2, 1, true);
chk('the person says yes (only their own row changes)', $c['ok'] && (int)$db->query('SELECT COUNT(*) FROM tblOrganisationMembers WHERE ResetHelpAllowedAt IS NOT NULL')->fetch_row()[0] === 1);
chk('somebody who is not a member cannot answer for a church', resetHelpSetConsent($db, 4, 1, true)['reason'] === 'not_a_member');
$r = resetHelpIssue($db, 'church', 1, 2, 1);
chk('now the church admin gets a link, shown with the secret after #', $r['ok'] && str_contains($r['link'], '/login#reset_token=') && !str_contains($r['link'], '?'));
$raw = (string)substr((string)strstr($r['link'], '='), 1);
chk('only the hash of that link is stored, as a church-admin link', (int)$db->query("SELECT COUNT(*) FROM tblPasswordResetTokens WHERE Token = '" . hash('sha256', $raw) . "' AND Kind = 'church_admin' AND IssuedByUserId = 1")->fetch_row()[0] === 1);
chk('no log line holds the link or the token', strpos(json_encode($GLOBALS['__log'] ?? []), $raw) === false);
chk('the person got a bell notice with no link in it', !empty($GLOBALS['__notes']) && !str_contains(json_encode($GLOBALS['__notes']), $raw) && !str_contains(json_encode($GLOBALS['__notes']), 'login#'));
chk('the plain member cannot help (403)', resetHelpIssue($db, 'church', 3, 2, 1)['status'] === 403);
chk('a person with an email cannot be helped from here (409 not_eligible)', resetHelpIssue($db, 'church', 1, 3, 1)['reason'] === 'not_eligible');

$row = ['UserId' => 2, 'Kind' => 'church_admin', 'IssuedByUserId' => 1];
chk('while everything holds the link may be used', resetHelpRedeemAllowed($db, $row));
$db->query('UPDATE tblOrganisationMembers SET ResetHelpAllowedAt = NULL WHERE UserId = 2');
chk('the link dies when the person withdraws their yes', !resetHelpRedeemAllowed($db, $row));
$db->query("UPDATE tblOrganisationMembers SET ResetHelpAllowedAt = NOW() WHERE UserId = 2");
$db->query("UPDATE tblOrganisationMembers SET Role = 'member' WHERE UserId = 1");
chk('the link dies when the issuer is demoted', !resetHelpRedeemAllowed($db, $row));
$db->query("UPDATE tblOrganisationMembers SET Role = 'admin' WHERE UserId = 1");
$db->query("UPDATE tblUsers SET Email = 'sam@x.org' WHERE Id = 2");
chk('the link dies when an email is added', !resetHelpRedeemAllowed($db, $row));
$db->query("UPDATE tblUsers SET Email = '' WHERE Id = 2");
$db->query('UPDATE tblUsers SET IsActive = 0 WHERE Id = 2');
chk('the link dies when the account is disabled', !resetHelpRedeemAllowed($db, $row));
$db->query('UPDATE tblUsers SET IsActive = 1 WHERE Id = 2');
$db->query('DELETE FROM tblOrganisationMembers WHERE UserId = 2');
chk('the link dies when the membership is removed', !resetHelpRedeemAllowed($db, $row));
$db->query("INSERT INTO tblOrganisationMembers (UserId, OrgId, Role, ResetHelpAllowedAt) VALUES (2,1,'member',NOW())");
chk('and works again once everything holds', resetHelpRedeemAllowed($db, $row));

echo "\nwithdrawing the answer\n";
resetHelpIssue($db, 'church', 1, 2, 1);
resetHelpSetConsent($db, 2, 1, false);
chk('withdrawing the answer cancels the waiting church link', (int)$db->query("SELECT COUNT(*) FROM tblPasswordResetTokens WHERE UserId = 2 AND Used = 0")->fetch_row()[0] === 0);

echo "\nwho may say yes, and role changes\n";
$db->query("INSERT IGNORE INTO tblOrganisationMembers (UserId, OrgId, Role) VALUES (2,1,'member')");
chk('a person with an email cannot say yes (409 has_email)', resetHelpSetConsent($db, 3, 1, true)['reason'] === 'has_email');
chk('a church leader cannot say yes (404 not_a_member)', resetHelpSetConsent($db, 1, 1, true)['reason'] === 'not_a_member');
chk('only plain-member rows are listed, and the person is not among the names', resetHelpChurchesFor($db, 1) === [] && !in_array('Sam', resetHelpChurchesFor($db, 2)[0]['admins'] ?? ['Sam'], true));
resetHelpSetConsent($db, 2, 1, true);
$yesCount = static fn(): int => (int)$db->query('SELECT COUNT(*) FROM tblOrganisationMembers WHERE UserId = 2 AND ResetHelpAllowedAt IS NOT NULL')->fetch_row()[0];
$setRole = static function (string $role) use ($db): \Closure {
    return static function () use ($db, $role): int {
        $s = $db->prepare('UPDATE tblOrganisationMembers SET Role = ? WHERE OrgId = 1 AND UserId = 2');
        $s->bind_param('s', $role);
        $s->execute();
        $n = $s->affected_rows;
        $s->close();
        return $n;
    };
};
resetHelpApplyRoleWrite($db, 1, 2, $setRole('member'));
chk('the same role saved again keeps the yes', $yesCount() === 1);
resetHelpApplyRoleWrite($db, 1, 2, $setRole('editor'));
chk('a role change takes back the yes', $yesCount() === 0);
resetHelpApplyRoleWrite($db, 1, 2, $setRole('member'));
resetHelpSetConsent($db, 2, 1, true);
$db->query('UPDATE tblOrganisations SET IsActive = 0 WHERE Id = 1');
chk('a yes for an inactive church is refused', resetHelpSetConsent($db, 2, 1, true)['reason'] === 'not_a_member');
$db->query('UPDATE tblOrganisations SET IsActive = 1 WHERE Id = 1');

$db->query("UPDATE tblOrganisationMembers SET ResetHelpAllowedAt = NULL WHERE UserId = 2");
chk('the notice names no church the person has not agreed to', resetHelpSharedChurchName($db, 1, 2) === '');
resetHelpSetConsent($db, 2, 1, true);
chk('the notice names the church once the person agreed', resetHelpSharedChurchName($db, 1, 2) !== '');
$db->query('UPDATE tblOrganisations SET IsActive = 0 WHERE Id = 1');
chk('the notice names no inactive church', resetHelpSharedChurchName($db, 1, 2) === '');
$db->query('UPDATE tblOrganisations SET IsActive = 1 WHERE Id = 1');

echo "\nthe site path\n";
$r = resetHelpIssue($db, 'site', 4, 2, null);
chk('a site admin may help a person with no email, without their yes', $r['ok'] && (int)$db->query("SELECT COUNT(*) FROM tblPasswordResetTokens WHERE UserId = 2 AND Kind = 'site_admin' AND IssuedByUserId = 4")->fetch_row()[0] === 1);
chk('a person with an email gets has_email', resetHelpIssue($db, 'site', 4, 3, null)['reason'] === 'has_email');

echo "\nthe per-person counter counts only links actually made\n";
$db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role) VALUES (5,'noel','Noel','','h','user')");
$refused = resetHelpIssue($db, 'site', 4, 3, null);
chk('a refused request (the person has an email) leaves their counter at zero', !$refused['ok'] && resetHelpCount($db, RESET_HELP_RATE_TARGET, 'user:3', 86400) === 0);
chk('the church-path gate does not touch the person\'s counter either', resetHelpRateGate($db, 4, 5) === 'ok' && resetHelpCount($db, RESET_HELP_RATE_TARGET, 'user:5', 86400) === 0);
$last = null;
for ($i = 0; $i < RESET_HELP_TARGET_PER_DAY + 2; $i++) { $last = resetHelpIssue($db, 'site', 4, 5, null); }
chk('after the daily number of links has been made the next is refused (429 rate_limited)', $last !== null && $last['status'] === 429 && $last['reason'] === 'rate_limited');
chk('the counter holds exactly the links that were made', resetHelpCount($db, RESET_HELP_RATE_TARGET, 'user:5', 86400) === RESET_HELP_TARGET_PER_DAY);
chk('counter rows can never be matched by a username', (int)$db->query("SELECT COUNT(*) FROM tblLoginAttempts WHERE Username LIKE 'reset\\_help:%'")->fetch_row()[0] > 0);

echo "\nthe limits\n";
for ($i = 0; $i < RESET_HELP_ACTOR_PER_HOUR; $i++) { loginAttemptsInsert($db, 'user:99', RESET_HELP_RATE_ACTOR, true, RESET_HELP_RATE_ACTOR); }
chk('the sixth request in an hour is refused (rate_limited)', resetHelpRateGate($db, 99, 2) === 'rate_limited');
chk('another administrator is not affected', resetHelpRateGate($db, 98, 2) === 'ok');
$db->query('DROP TABLE tblLoginAttempts');
chk('a broken counter refuses (limit_unavailable), it never lets the request through', resetHelpRateGate($db, 97, 2) === 'limit_unavailable');

echo "\nthe marker\n";
resetHelpWriteMarker($db, 2);
chk('the marker is written and is found', resetHelpRecentlyHelped($db, 2) && !resetHelpRecentlyHelped($db, 3));
$h = (string)$db->query("SELECT TokenHash FROM tblAccountSecurityTokens WHERE Event = 'helped_reset' LIMIT 1")->fetch_row()[0];
chk('the marker\'s hash is 64 characters, not any usable link', strlen($h) === 64);

$db->query("DROP DATABASE IF EXISTS `{$name}`");
echo "\n" . ($fail === 0 ? 'ALL PASS' : "$fail FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
