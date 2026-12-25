<?php

declare(strict_types=1);

/**
 * iHymns - using a reset link, against a real database (#2300, plan phase W3)
 * ============================================================================
 * Needs IHYMNS_TEST_DSN (for example "host=127.0.0.1;port=3306;user=root;pass="). Without it every
 * check here is SKIPPED, loudly: a skip is a gap, never a pass. This file calls the real
 * resetPassword() and generatePasswordResetToken() (manage/includes/auth.php), which the other
 * real-rows file does not.
 *
 * What it proves on real rows:
 *  - a link made by a church administrator works once: the second use is refused;
 *  - using it writes the "helped back in" marker, and an ordinary email link does not;
 *  - asking for a "forgot password" link leaves a link made by an administrator alone, and makes
 *    nothing at all for an account with no email address.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass=" php tests/php/test-reset-help-flow.php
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
$name = 'ihymns_t2300_resetflow';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

/* The site's own connection helper reads this shared handle, so the real code runs on this database. */
$GLOBALS['_mysqliConnection'] = $db;
$_SERVER['HTTP_HOST'] = 'example.test';
require_once $web . '/manage/includes/auth.php';
require_once $web . '/includes/password_reset_admin.php';

$db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role) VALUES
    (1,'ruth','Ruth A.','ruth@x.org','h','user'),
    (2,'sam','Sam','','h','user'),
    (3,'emma','Emma','emma@x.org','h','user'),
    (4,'siteadmin','Site Admin','sa@x.org','h','admin')");
$db->query("INSERT INTO tblOrganisations (Id, Name, Slug) VALUES (1,'Grace Chapel','grace')");
$db->query("INSERT INTO tblOrganisationMembers (UserId, OrgId, Role) VALUES (1,1,'admin'),(2,1,'member'),(3,1,'member')");

echo "a church link is used once\n";
resetHelpSetConsent($db, 2, 1, true);
$made = resetHelpIssue($db, 'church', 1, 2, 1);
$raw  = $made['ok'] ? (string)substr((string)strstr((string)$made['link'], '='), 1) : '';
chk('the link was made', $made['ok'] && $raw !== '');
chk('the first use works', resetPassword($raw, 'a-new-password-1') === true);
chk('the second use is refused', resetPassword($raw, 'a-new-password-2') === false);
chk('the link is marked used, once', (int)$db->query("SELECT COUNT(*) FROM tblPasswordResetTokens WHERE UserId = 2 AND Used = 1")->fetch_row()[0] === 1);
chk('using it wrote the "helped back in" marker', resetHelpRecentlyHelped($db, 2));

echo "\nan email link\n";
$email = generatePasswordResetToken('emma');
chk('a person with an email gets a link', $email !== null && isset($email['token']));
chk('using it works', $email !== null && resetPassword((string)$email['token'], 'a-new-password-3') === true);
chk('and writes no marker', !resetHelpRecentlyHelped($db, 3));

echo "\nasking for a forgot-password link\n";
$db->query("UPDATE tblOrganisationMembers SET ResetHelpAllowedAt = NULL");
$adminMade = resetHelpIssue($db, 'site', 4, 2, null);
chk('an administrator made a link for the person with no email', $adminMade['ok']);
chk('asking for a forgot-password link for that account makes nothing', generatePasswordResetToken('sam') === null);
chk('and the administrator\'s link is still there', (int)$db->query("SELECT COUNT(*) FROM tblPasswordResetTokens WHERE UserId = 2 AND Used = 0 AND Kind = 'site_admin'")->fetch_row()[0] === 1);

$db->query("DROP DATABASE IF EXISTS `{$name}`");
echo "\n" . ($fail === 0 ? 'ALL PASS' : "$fail FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
