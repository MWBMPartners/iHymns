<?php

declare(strict_types=1);

/**
 * iHymns - helping a person with no email back in: the rules (#2300, plan phase W3, D-042)
 * ============================================================================
 *
 * ELI5
 * ----
 * Checks who may make a reset link for whom, and that links are made, used and shown safely.
 *
 * Detailed (rule #34: lists come from the tree; every check was broken once and watched going red)
 *  1. PURE truth tables for resetHelpDecide() (making a link) and resetHelpRedeemDecide() (using it):
 *     one case per condition, a missing fact refuses, the person with no consent is never helped,
 *     and the church path gives ONE answer for every reason about the person.
 *  2. PURE: the limit verdict, the wording of the notices (no link, no token), the link shape.
 *  3. TREE: only passwordResetMint() inserts a reset link; a link is claimed with one conditional
 *     UPDATE that must change one row, in the same transaction as the password; the facts are read
 *     inside the row lock; making a link for an account with no email address never happens from
 *     the forgot-password path; links shown to administrators put the secret after "#" and use
 *     appCanonicalHost(); no log or notice call receives the link, the token or its hash; the
 *     marker event is the same word in both files and the "This wasn't me" button refuses it.
 *
 *   php tests/php/test-reset-help-rules.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
require_once $web . '/includes/password_reset_admin.php';
require_once $web . '/includes/account_security_notice.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}
function stripc(string $src): string
{
    $o = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) { $o .= in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($t[1], "\n")) : $t[1]; } else { $o .= $t; }
    }
    return $o;
}
/** True only when every needle is present and they appear in the given order. */
function inorder(string $s, string ...$needles): bool
{
    $at = -1;
    foreach ($needles as $n) {
        $p = strpos($s, $n, $at + 1);
        if ($p === false) { return false; }
        $at = $p;
    }
    return true;
}
function body(string $src, string $fn): string
{
    $a = strpos($src, 'function ' . $fn . '(');
    if ($a === false) { return ''; }
    $b = strpos($src, "\nfunction ", $a + 10);
    return substr($src, $a, ($b === false ? strlen($src) : $b) - $a);
}

/* ---------- 1. truth tables ---------- */
echo "1. who may make a link\n";
$church = [
    'path' => 'church', 'actor_id' => 10, 'target_id' => 20,
    'actor_active' => true, 'actor_org_role' => 'admin', 'org_active' => true, 'target_member_role' => 'member', 'target_consent' => true,
    'target_active' => true, 'target_has_email' => false, 'target_site_role' => 'user', 'target_admin_elsewhere' => false,
];
$d = resetHelpDecide($church);
chk('a church admin may help a consenting, active, no-email member of their church', $d['ok'] === true && $d['status'] === 200);
$d = resetHelpDecide(['actor_org_role' => 'owner'] + $church);
chk('a church owner may too', $d['ok'] === true);
foreach ([
    'a plain member cannot' => ['actor_org_role' => 'member'],
    'a person with no row in that church cannot' => ['actor_org_role' => ''],
    'an inactive church cannot be used' => ['org_active' => false],
    'helping yourself is refused' => ['target_id' => 10],
    'a disabled administrator account cannot' => ['actor_active' => false],
] as $label => $over) {
    $d = resetHelpDecide($over + $church);
    chk($label, $d['ok'] === false && $d['status'] === 403 && $d['reason'] === 'not_allowed', json_encode($d));
}
foreach ([
    'no consent -> not eligible' => ['target_consent' => false],
    'has an email -> not eligible' => ['target_has_email' => true],
    'not a plain member of that church -> not eligible' => ['target_member_role' => 'admin'],
    'no row in that church -> not eligible' => ['target_member_role' => ''],
    'disabled account -> not eligible' => ['target_active' => false],
    'site role is not plain user -> not eligible' => ['target_site_role' => 'editor'],
    'leads a church somewhere -> not eligible' => ['target_admin_elsewhere' => true],
] as $label => $over) {
    $d = resetHelpDecide($over + $church);
    chk($label . ' (one answer for every reason: 409 not_eligible)', $d['ok'] === false && $d['status'] === 409 && $d['reason'] === 'not_eligible', json_encode($d));
}
foreach (array_keys($church) as $missing) {
    $f = $church; unset($f[$missing]);
    $d = resetHelpDecide($f);
    chk("a missing fact refuses: $missing", $d['ok'] === false);
}
foreach (array_keys($church) as $nulled) {
    $f = ['x' => 1] + $church; $f[$nulled] = null;
    chk("an unknown (null) fact refuses: $nulled", resetHelpDecide($f)['ok'] === false);
}
chk('an unknown path refuses', resetHelpDecide(['path' => 'elsewhere'] + $church)['ok'] === false);

$site = [
    'path' => 'site', 'actor_id' => 1, 'target_id' => 20, 'target_active' => true, 'target_has_email' => false,
    'actor_active' => true, 'actor_entitled' => true, 'actor_is_global' => false, 'actor_level' => 3, 'target_level' => 1,
];
chk('a site admin with the entitlement may help an active no-email person below them', resetHelpDecide($site)['ok'] === true);
chk('no entitlement refuses', resetHelpDecide(['actor_entitled' => false] + $site)['reason'] === 'not_allowed');
chk('an inactive actor refuses', resetHelpDecide(['actor_active' => false] + $site)['ok'] === false);
chk('a person at or above their own level refuses', resetHelpDecide(['target_level' => 3] + $site)['reason'] === 'not_allowed' && resetHelpDecide(['target_level' => 4] + $site)['ok'] === false);
chk('a global admin may help someone at their level (the existing rank rule)', resetHelpDecide(['actor_is_global' => true, 'target_level' => 4, 'actor_level' => 4] + $site)['ok'] === true);
chk('the person with an email gets "has_email"', resetHelpDecide(['target_has_email' => true] + $site)['reason'] === 'has_email');
chk('a disabled target is not eligible', resetHelpDecide(['target_active' => false] + $site)['reason'] === 'not_eligible');
chk('helping yourself is refused on the site path too', resetHelpDecide(['target_id' => 1] + $site)['ok'] === false);
foreach (array_keys($site) as $missing) {
    $f = $site; unset($f[$missing]);
    chk("site path, a missing fact refuses: $missing", resetHelpDecide($f)['ok'] === false);
}
chk('the site path does not need the person\'s consent', !array_key_exists('target_consent', $site) && resetHelpDecide($site)['ok'] === true);

echo "\n2. whether an existing link may still be used\n";
$rc = [
    'kind' => 'church_admin', 'issuer_id' => 10, 'target_id' => 20, 'target_active' => true, 'target_has_email' => false,
    'issuer_active' => true, 'issuer_org_role' => 'admin', 'org_active' => true, 'target_member_role' => 'member', 'target_consent' => true,
    'target_site_role' => 'user', 'target_admin_elsewhere' => false,
];
chk('a church link works while every condition holds', resetHelpRedeemDecide($rc)['ok'] === true);
foreach ([
    'consent withdrawn' => ['target_consent' => false], 'membership removed' => ['target_member_role' => ''],
    'issuer demoted' => ['issuer_org_role' => 'member'], 'issuer left' => ['issuer_org_role' => ''],
    'an email was added' => ['target_has_email' => true], 'account disabled' => ['target_active' => false],
    'issuer account disabled' => ['issuer_active' => false],
    'church inactive' => ['org_active' => false], 'person now leads a church' => ['target_admin_elsewhere' => true],
    'person is now staff' => ['target_site_role' => 'admin'],
] as $label => $over) {
    chk("a church link dies when: $label", resetHelpRedeemDecide($over + $rc)['ok'] === false);
}
$rs = ['kind' => 'site_admin', 'issuer_id' => 1, 'target_id' => 20, 'target_active' => true, 'target_has_email' => false,
    'issuer_active' => true, 'issuer_entitled' => true, 'issuer_is_global' => false, 'issuer_level' => 3, 'target_level' => 1];
chk('a site link works while the issuer still has the entitlement', resetHelpRedeemDecide($rs)['ok'] === true);
chk('a site link dies when: the issuer lost the entitlement', resetHelpRedeemDecide(['issuer_entitled' => false] + $rs)['ok'] === false);
chk('a site link dies when: the issuer is disabled', resetHelpRedeemDecide(['issuer_active' => false] + $rs)['ok'] === false);
chk('a site link dies when: an email was added', resetHelpRedeemDecide(['target_has_email' => true] + $rs)['ok'] === false);
chk('a site link dies when: the person was promoted above the issuer', resetHelpRedeemDecide(['target_level' => 3] + $rs)['ok'] === false);
chk('an email link needs nothing more', resetHelpRedeemDecide(['kind' => 'email'])['ok'] === true);
chk('an unknown or missing kind is refused', resetHelpRedeemDecide(['kind' => 'other'])['ok'] === false && resetHelpRedeemDecide([])['ok'] === false);
foreach (array_keys($rc) as $missing) {
    $f = $rc; unset($f[$missing]);
    chk("church link, a missing fact refuses: $missing", resetHelpRedeemDecide($f)['ok'] === false);
}

echo "\n3. limits, wording, link shape\n";
chk('the limits are 5 an hour, 20 a day for the actor and 3 a day for the person', RESET_HELP_ACTOR_PER_HOUR === 5 && RESET_HELP_ACTOR_PER_DAY === 20 && RESET_HELP_TARGET_PER_DAY === 3);
chk('under every limit goes on', resetHelpLimitVerdict(4, 19, 2, 4) === 'ok');
chk('the hourly actor limit stops it', resetHelpLimitVerdict(5, 5, 0, 0) === 'rate_limited');
chk('the daily actor limit stops it', resetHelpLimitVerdict(0, 20, 0, 0) === 'rate_limited');
chk('the per-person daily limit stops it', resetHelpLimitVerdict(0, 0, 3, 0) === 'rate_limited');
chk('too many wrong identity proofs stops it', resetHelpLimitVerdict(0, 0, 0, 5) === 'rate_limited');
$made = resetHelpMadeNoticeWords('Grace Chapel');
chk('the "made" notice names the church and the way to cancel', str_contains($made['body'], 'Grace Chapel') && str_contains($made['body'], 'Settings > Security'));
chk('no notice wording contains a link', !preg_match('~https?://|reset_token|login#~i', $made['body'] . resetHelpUsedNoticeWords('Grace Chapel')['body'] . resetHelpMadeNoticeWords('')['body']));
chk('the used notice names the same church as the made notice', str_contains(resetHelpUsedNoticeWords('Grace Chapel')['body'], 'Grace Chapel'));
chk('both notices say the same general words when there is no church', str_contains(resetHelpMadeNoticeWords('')['body'], 'An iHymns administrator') && str_contains(resetHelpUsedNoticeWords('')['body'], 'an iHymns administrator'));
chk('neither notice takes an administrator\'s own name (each wording function has one argument, the church)',
    (new ReflectionFunction('resetHelpMadeNoticeWords'))->getNumberOfParameters() === 1 && (new ReflectionFunction('resetHelpUsedNoticeWords'))->getNumberOfParameters() === 1);
chk('the link lasts one hour', RESET_HELP_LINK_SECONDS === 3600);
chk('the three kinds', RESET_HELP_KINDS === ['email', 'church_admin', 'site_admin']);

/* ---------- 4. the tree ---------- */
echo "\n4. the code\n";
$core = stripc((string)file_get_contents($web . '/includes/password_reset_admin.php'));
$auth = stripc((string)file_get_contents($web . '/manage/includes/auth.php'));
$sec  = stripc((string)file_get_contents($web . '/includes/account_security_notice.php'));

$inserters = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS)) as $f) {
    $p = $f->getPathname();
    if (!str_ends_with($p, '.php') || str_contains($p, '/private_html/lib/') || str_contains($p, '/vendor/')) { continue; }
    if (preg_match('/INSERT\s+(?:IGNORE\s+)?INTO\s+tblPasswordResetTokens/i', stripc((string)file_get_contents($p)))) {
        $inserters[] = substr($p, strlen($repo) + 1);
    }
}
chk('only the one core inserts a reset link (tree-derived)', $inserters === ['appWeb/public_html/includes/password_reset_admin.php'], implode(', ', $inserters));
chk('inside the core only passwordResetMint inserts', substr_count($core, 'INTO tblPasswordResetTokens') === 2 && str_contains(body($core, 'passwordResetMint'), 'INTO tblPasswordResetTokens'));
chk('making a link replaces the old unused one under a row lock',
    str_contains(body($core, 'passwordResetMint'), 'FOR UPDATE') && str_contains(body($core, 'passwordResetMint'), 'DELETE FROM tblPasswordResetTokens WHERE UserId = ? AND Used = 0'));
chk('a nested transaction is never opened inside another', str_contains(body($core, 'passwordResetMint'), '$alreadyInTransaction'));
chk('only the hash is stored', str_contains(body($core, 'passwordResetMint'), "hash('sha256', \$token)"));
chk('generatePasswordResetToken uses the shared mint', str_contains(body($auth, 'generatePasswordResetToken'), 'passwordResetMint('));
$gen = body($auth, 'generatePasswordResetToken');
$posEmpty = strpos($gen, "trim((string)(\$user['Email'] ?? '')) === ''");
$posMint  = strpos($gen, 'passwordResetMint(');
chk('the forgot-password path makes nothing for an account with no email address', $posEmpty !== false && $posMint !== false && $posEmpty < $posMint);

$rp = body($auth, 'resetPassword');
chk('a link is claimed with one conditional UPDATE that must change exactly one row', str_contains($rp, 'SET Used = 1 WHERE Token = ? AND Used = 0 AND ExpiresAt > ?') && str_contains($rp, 'affected_rows === 1'));
chk('the claim and the password change are in one transaction', inorder($rp, 'begin_transaction', 'SET Used = 1', 'UPDATE tblUsers SET PasswordHash', '$db->commit()'));
chk('the link row is read under a lock', str_contains($rp, 'FOR UPDATE'));
chk('signing out every device happens after the commit', inorder($rp, '$db->commit()', 'apiTokenRevokeAllForUser'));
chk('a failed sign-out is tried once more and then reported loudly', str_contains($rp, '$try < 2') && str_contains($rp, 'URGENT'));
chk('an administrator-made link is checked again when used', str_contains($rp, 'resetHelpRedeemAllowed('));
chk('the helped-back-in marker is written inside the transaction', inorder($rp, 'resetHelpWriteMarker', '$db->commit()'));

$issue = body($core, 'resetHelpIssue');
chk('the facts are read after the row lock and before the decision', inorder($issue, 'FOR UPDATE', 'resetHelpFactsForIssue(', 'resetHelpDecide('));
chk('the decision comes before the link is made, and the commit after', inorder($issue, 'resetHelpDecide(', 'passwordResetMint(', '$db->commit()'));
chk('the log and the notice come after the commit', inorder($issue, '$db->commit()', 'resetHelpLog(', 'notifyUser('));
chk('the link is built from the canonical host with the secret after "#"', str_contains(body($core, 'resetHelpLinkFor'), 'appCanonicalHost()') && str_contains(body($core, 'resetHelpLinkFor'), "/login#reset_token="));
chk('the link is never built from the request host', !str_contains($core, 'HTTP_HOST') && !str_contains($core, 'SERVER_NAME'));
$leaks = [];
foreach ([$core, $auth] as $src) {
    if (preg_match_all('/(?:logActivity|resetHelpLog|notifyUser|error_log)\s*\((?:[^;]|\n)*?;/', $src, $mm)) {
        foreach ($mm[0] as $call) {
            if (preg_match('/\$(?:link|token|made|hashed|hashedToken|raw)\b|\[\'token\'\]/', $call) && !str_contains($call, 'token_prefix')) {
                $leaks[] = trim(preg_replace('/\s+/', ' ', substr($call, 0, 100)));
            }
        }
    }
}
chk('no log, notice or error line receives a link, a token or its hash', $leaks === [], implode(' | ', $leaks));
chk('the limit counter is read strictly (an error refuses, it never lets requests through)',
    !str_contains(body($core, 'resetHelpCount'), 'catch') && str_contains(body($core, 'resetHelpRateGate'), "return 'limit_unavailable'") && !str_contains($core, 'checkRateLimit('));

chk('the marker word is the same in both files', RESET_HELP_MARKER_EVENT === ACCOUNT_SECURITY_INTERNAL_EVENTS[0] && str_contains($sec, "Event <> 'helped_reset'"));
chk('the marker is not one of the reportable events', !in_array(RESET_HELP_MARKER_EVENT, ACCOUNT_SECURITY_EVENTS, true) && count(ACCOUNT_SECURITY_EVENTS) === 4);
chk('the "This wasn\'t me" button refuses the marker (the claim excludes it)', str_contains(body($sec, 'accountSecurityReport'), "Event <> 'helped_reset'"));
chk('the marker does not count towards the hourly notice cap', str_contains(body($sec, 'accountSecurityNoticeAllowed'), "Event NOT IN ('helped_reset', 'deletion_request', 'deletion_cancelled')"));
chk('the marker lasts seven days and stores a hash whose raw value is thrown away', RESET_HELP_MARKER_DAYS === 7 && str_contains(body($core, 'resetHelpWriteMarker'), "hash('sha256', random_bytes(32))"));

echo "\n5. the four API actions and the shared identity check\n";
$apiSrc  = stripc((string)file_get_contents($web . '/api.php'));
$reauth  = stripc((string)file_get_contents($web . '/includes/account_reauth.php'));
$docs    = (string)file_get_contents($web . '/api-docs.yaml');
$caseOf  = static function (string $name) use ($apiSrc): string {
    $a = strpos($apiSrc, "case '$name':");
    if ($a === false) { return ''; }
    $b = strpos($apiSrc, "\n        case '", $a + 10);
    $c = strpos($apiSrc, "\n        /* ---", $a + 10);
    $e = min($b === false ? PHP_INT_MAX : $b, $c === false ? PHP_INT_MAX : $c);
    return substr($apiSrc, $a, ($e === PHP_INT_MAX ? 6000 : $e - $a));
};
foreach (['org_admin_member_reset_link', 'admin_user_reset_link', 'account_reset_help', 'account_reset_link_cancel'] as $act) {
    /* the two link actions share ONE body: the first case label falls through to the second */
    $c = $caseOf($act === 'org_admin_member_reset_link' ? 'admin_user_reset_link' : $act);
    chk("$act: is a case, POST only, never cached, checks the same-origin rule and a signed-in person",
        $c !== '' && str_contains($c, "REQUEST_METHOD'] !== 'POST'") && str_contains($c, "Cache-Control: no-store")
        && str_contains($c, 'validateCsrfRequest(null)') && str_contains($c, 'getAuthenticatedUser()'));
    chk("$act: is documented in api-docs.yaml", str_contains($docs, "/api.php?action=$act:"));
}
$both = $caseOf('admin_user_reset_link');
chk('both link actions share one case body (the first label falls through to the second)', str_contains($apiSrc, "case 'org_admin_member_reset_link':\n        case 'admin_user_reset_link':"));
chk('the link actions ask the one core (no second server path)', str_contains($both, 'resetHelpApiIssue('));
chk('the site action needs the edit_users entitlement, the same key the users page uses', str_contains($both, "userHasEntitlement('edit_users'") && str_contains((string)file_get_contents($web . '/manage/users.php'), "'reset_password' => 'edit_users'"));
chk('the church action does not use the site-admin shortcut (userCanActOnOrg)', !str_contains($both, 'userCanActOnOrg'));
$helpCase = $caseOf('account_reset_help');
chk('only the signed-in person answers: the answer is written for the caller\'s own id, never a posted user id', str_contains($helpCase, "resetHelpSetConsent(\$rhDb, \$rhUid,") && !str_contains($helpCase, "\$rhBody['user_id']"));
chk('cancelling goes through the one core deleter', str_contains($caseOf('account_reset_link_cancel'), 'resetHelpCancelWaiting('));

$apiIssue = body($core, 'resetHelpApiIssue');
chk('limits come first, then the identity check, then the decision', inorder($apiIssue, 'resetHelpRateGate(', '_accountDeleteReauth(', 'resetHelpIssue('));
chk('a broken limit counter answers 503, not "carry on"', str_contains($apiIssue, "'limit_unavailable'"));
chk('the "type DELETE" shortcut is not accepted for helping someone else', str_contains($apiIssue, "unset(\$body['confirm'])"));
chk('a wrong proof is counted on its own counter, not the delete counter', str_contains($apiIssue, 'resetHelpRecordReauthFailure(') && !str_contains($apiIssue, '_accountDeleteRecordFailure('));
chk('the response carries the link only on success', substr_count($apiIssue, "'link' =>") === 1);

chk('the identity check lives in includes/account_reauth.php', str_contains($reauth, 'function _accountDeleteReauth(') && str_contains($reauth, 'function _accountDeleteReauthSiwa('));
chk('api.php no longer defines it a second time', !str_contains($apiSrc, 'function _accountDeleteReauth') && str_contains($apiSrc, "includes' . DIRECTORY_SEPARATOR . 'account_reauth.php"));
chk('a church administrator\'s link is limited per administrator and per person', str_contains($core, 'RESET_HELP_RATE_ACTOR') && str_contains($core, 'RESET_HELP_RATE_TARGET'));
chk('the person\'s answer is read from the database inside the row lock when a link is made', str_contains(body($core, 'resetHelpFactsForIssue'), 'resetHelpReadMembership('));
chk('withdrawing the answer cancels waiting church links', inorder(body($core, 'resetHelpSetConsent'), 'ResetHelpAllowedAt = NULL', 'resetHelpCancelWaiting('));

echo "\n6. limits count only what happened (W3 review)\n";
$gateBody  = body($core, 'resetHelpRateGate');
$issueBody = body($core, 'resetHelpIssue');
$apiBody   = body($core, 'resetHelpApiIssue');
foreach ([RESET_HELP_RATE_ACTOR, RESET_HELP_RATE_TARGET, RESET_HELP_RATE_REAUTH] as $counterName) {
    chk("counter name '$counterName' can never be a username (it holds a colon; usernames do not)",
        str_contains($counterName, ':') && !preg_match('/^[A-Za-z0-9_.\-]+$/', $counterName));
}
chk('the identity-check gate never writes the per-person counter', !str_contains($gateBody, 'resetHelpHit($db, RESET_HELP_RATE_TARGET'));
chk('the gate counts under a named lock per administrator, released in finally', inorder($gateBody, 'GET_LOCK', 'resetHelpCount(', 'resetHelpHit(', 'finally', 'RELEASE_LOCK'));
chk('a lock that cannot be taken refuses (limit_unavailable)', inorder($gateBody, '$got !== 1', "'limit_unavailable'"));
chk('the per-person counter is read under the row lock, then written only after the link exists, before the commit',
    inorder($issueBody, 'FOR UPDATE', 'resetHelpCount($db, RESET_HELP_RATE_TARGET', 'passwordResetMint(', 'resetHelpHit($db, RESET_HELP_RATE_TARGET', '$db->commit()'));
chk('a church caller who does not lead that church is refused before any counter is touched', inorder($apiBody, 'resetHelpActorLeadsChurch(', 'if (!$leads)', "return \$reply(403, 'not_allowed')", 'resetHelpRateGate('));
chk('a limit refusal is logged', inorder($apiBody, "=== 'rate_limited'", "resetHelpLog('account.reset_help.issue'", "return \$reply(429"));
chk('the limit verdict still refuses at the limits (target)', resetHelpLimitVerdict(0, 0, RESET_HELP_TARGET_PER_DAY, 0) === 'rate_limited');

echo "\n7. a disabled administrator account is never enough (W3 review)\n";
chk('the facts for making a church link include the administrator\'s own active flag', inorder(body($core, 'resetHelpFactsForIssue'), "if (\$path === 'church')", "'actor_active'", '} else {'));
chk('the facts for using a church link include the issuer\'s own active flag', inorder(body($core, 'resetHelpRedeemAllowed'), 'RESET_HELP_KIND_CHURCH', "'issuer_active'", 'foreach ($orgIds'));

echo "\n8. the church answer does not depend on whether the person exists or belongs (W3 review)\n";
chk('whether the church is active is read from the administrator\'s own row only',
    str_contains(body($core, 'resetHelpFactsForIssue'), "'org_active']              = \$am['active'];")
    && str_contains(body($core, 'resetHelpRedeemAllowed'), "\$f['org_active']          = \$im['active'];")
    && !preg_match('/\$tm\[.active.\]\s*[;&)]/', preg_replace('/\$f\[.org_active.\]\s*=\s*[^;]*;/', '', body($core, 'resetHelpFactsForIssue') . body($core, 'resetHelpRedeemAllowed'))));

echo "\n9. who may be asked and who may say yes (W3 review)\n";
$churches = body($core, 'resetHelpChurchesFor');
chk('only plain-member rows are listed for the person', str_contains($churches, "m.Role = 'member'"));
chk('the person is left out of the administrators\' names', str_contains($churches, 'm.UserId <> ?') && str_contains($churches, "bind_param('ii', \$orgId, \$userId)"));
$consent = body($core, 'resetHelpSetConsent');
chk('a yes is accepted only from a plain member of an active church, and not from a person with an email',
    inorder($consent, 'if ($allowed)', "'member'", "'IsActive'", "'not_a_member'", "'Email'", "'has_email'", 'ResetHelpAllowedAt = ?'));
chk('taking a yes back is never refused for those reasons', inorder($consent, 'if ($allowed) {', "'has_email'", '$now = gmdate', '} else {', 'ResetHelpAllowedAt = NULL'));
/* Every place that changes a person's role in a church takes back their yes (one shared helper). Derived from the tree. */
$roleWrites = 0; $uncleared = [];
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($rii as $fi) {
    if (!str_ends_with((string)$fi, '.php') || str_contains((string)$fi, '/vendor/')) { continue; }
    $text = stripc((string)file_get_contents((string)$fi));
    if (basename((string)$fi) === 'password_reset_admin.php') { continue; }
    if (preg_match_all('/UPDATE tblOrganisationMembers SET Role|INSERT INTO tblOrganisationMembers \(UserId, OrgId, Role\)[^;]{0,200}?ON DUPLICATE KEY UPDATE Role/s', $text, $mm, PREG_OFFSET_CAPTURE)) {
        foreach ($mm[0] as [$hit, $off]) {
            $roleWrites++;
            $before = substr($text, max(0, $off - 700), min(700, $off));
            $after  = substr($text, $off, 600);
            /* Inside the one unit that also clears the yes, and counting the rows it really changed. */
            if (!str_contains($before, 'resetHelpApplyRoleWrite(') || !str_contains($after, 'affected_rows')) {
                $uncleared[] = str_replace($web . '/', '', (string)$fi) . '@' . substr_count(substr($text, 0, $off), "\n");
            }
        }
    }
}
chk('the tree has the role-changing places (a floor, so the scan cannot go quiet)', $roleWrites >= 7, (string)$roleWrites);
chk('every role-changing place runs inside the one unit and counts the rows it changed', $uncleared === [], implode(', ', $uncleared));
$shared = body($core, 'resetHelpSharedChurchName');
chk('the shared church named in a notice is an active one the person agreed to', str_contains($shared, 'o.IsActive = 1') && str_contains($shared, 't.ResetHelpAllowedAt IS NOT NULL') && inorder($shared, 'resetHelpColumnExists(', "return '';", 'o.IsActive = 1'));
chk('the helper does nothing where the column is missing', inorder(body($core, 'resetHelpClearConsentOnRoleChange'), 'resetHelpColumnExists(', 'return;', 'ResetHelpAllowedAt = NULL'));
chk('the yes is taken back only when a role really changed', inorder(body($core, 'resetHelpClearConsentOnRoleChange'), '$changedRows <= 0', 'return;', 'ResetHelpAllowedAt = NULL'));
chk('the role write and the taking back are one unit, undone together on a fault', inorder(body($core, 'resetHelpApplyRoleWrite'), 'begin_transaction', '$write()', 'resetHelpClearConsentOnRoleChange($db, $orgId, $userId, $changed)', 'commit()', 'rollback()', 'throw $e'));
$allCalls = [];
foreach ($rii as $fi2) {
    if (!str_ends_with((string)$fi2, '.php') || str_contains((string)$fi2, '/vendor/')) { continue; }
    $tx = stripc((string)file_get_contents((string)$fi2));
    if (preg_match_all('/(?<!function )resetHelpClearConsentOnRoleChange\(([^;]*);/', $tx, $cm)) {
        foreach ($cm[1] as $args) { $allCalls[] = basename((string)$fi2) . ': ' . $args; }
    }
}
$badCalls = array_filter($allCalls, static fn(string $c): bool => !str_contains($c, '$changed'));
chk('every direct call passes the number of changed rows', $badCalls === [], implode(' | ', $badCalls));

echo "\n10. order and robustness in the reset flow (W3 review)\n";
$rpBody = body($auth, 'resetPassword');
chk('a missing or expired link is refused before the slow password hash and before the transaction', inorder($rpBody, 'validatePasswordResetToken(', 'return false;', 'password_hash(', 'begin_transaction'));
chk('no part of a link\'s hash is logged unless the link is known to be an emailed one', str_contains($rpBody, 'if ($emailedKind)') && substr_count($rpBody, "\$emailedKind = ") === 2 && !str_contains($rpBody, 'withPrefix') && !preg_match('/\\$failLog\\([^)]*,/', $rpBody) && inorder($rpBody, "\$emailedKind = false;", 'validatePasswordResetToken(', "\$failLog('invalid_or_expired_token')", "\$emailedKind = \$kind === RESET_HELP_KIND_EMAIL", "\$failLog('link_no_longer_allowed')", "\$failLog('try_again')"));
chk('the used notice takes the church from the one shared lookup, never an administrator\'s name', inorder($rpBody, 'resetHelpSharedChurchName(', 'resetHelpUsedNoticeWords(') && !str_contains($rpBody, "['Username']") && !str_contains($rpBody, "['DisplayName']"));
$issueAfter = substr($issueBody, (int)strpos($issueBody, "\$church = '';"));
chk('after the commit every read and log call is guarded, so the link is always returned', substr_count($issueAfter, 'try {') >= 2 && substr_count($issueAfter, 'catch (\Throwable') >= 2 && !str_contains($issueAfter, 'logActivity(') && str_contains($issueAfter, "return ['ok' => true"));
chk('the one logging helper never lets a log fault escape', inorder(body($core, 'resetHelpLog'), 'try {', 'logActivity(', 'catch (\Throwable'));
chk('the two link actions answer 503 if anything escapes, rather than losing a made link silently', inorder($caseOf('admin_user_reset_link'), 'try {', 'resetHelpApiIssue(', 'catch (\Throwable', "'try_again'"));

echo "\n11. 'Delete now' waits after a helped reset (D-049)\n";
$delCase = $caseOf('account_delete');
chk('account_delete refuses with 409 and the reason word, after the identity check and before the last-administrator guard',
    inorder($delCase, '_accountDeleteReauth(', "if (\$deleteWhen === 'now')", 'resetHelpRecentlyHelped(', 'RESET_HELP_RECENT_REASON', '], 409)', "'global_admin'"));
chk('a marker that cannot be read answers 503 try_again and erases nothing; a missing table counts as "not recently helped"', (bool)preg_match('/try \{\s*\$recentlyHelped = resetHelpRecentlyHelped\([^;]*;\s*\} catch \(\\\\Throwable[^}]*try_again/s', $delCase));
$jsConsts = (string)file_get_contents($web . '/js/constants.js');
chk('the reason word is the same in PHP and in the browser constants (rule #35)', RESET_HELP_RECENT_REASON === 'recent_account_help' && str_contains($jsConsts, "ACCOUNT_DELETE_RECENT_HELP_REASON = '" . RESET_HELP_RECENT_REASON . "'"));
chk('the marker lookup refuses nothing when its table is missing (returns false) and counts only unexpired rows', inorder(body($core, 'resetHelpRecentlyHelped'), 'accountSecurityTableReady', 'return false;', 'ExpiresAt > ?'));
chk('api-docs.yaml documents the 409 reason', str_contains($docs, 'recent_account_help'));

echo "\n" . ($fail === 0 ? 'ALL PASS' : "$fail FAILED") . "\n";
exit($fail === 0 ? 0 : 1);
