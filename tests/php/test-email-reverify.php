<?php

declare(strict_types=1);

/**
 * test-email-reverify.php — the one-off "ask for proof again" admin page
 * =====================================================================
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * Real /manage/email-reverify over a real database (see lib/email_probe.php).
 *
 *   IHYMNS_TEST_DSN='host=127.0.0.1;port=3306;user=root;pass=' \
 *       php tests/php/test-email-reverify.php
 *
 * SKIPS, loudly, when no MySQL/MariaDB server is reachable.
 */

$root = dirname(__DIR__, 2);
require __DIR__ . '/lib/email_probe.php';
probeStart($root);
require $root . '/appWeb/public_html/manage/includes/auth.php';
require $root . '/appWeb/public_html/includes/email_reverify.php';

$old = '2030-01-01 00:00:00';
$db->query("DELETE FROM tblActivityLog");

$boss   = makeUser('boss', 'boss@example.org', 'boss pass 12', 'global_admin');
$other  = makeUser('adm', 'adm@example.org', 'adm pass 123', 'admin');
$link   = makeUser('bylink', 'bylink@example.org', 'pass 123456');
$code   = makeUser('bycode', 'bycode@example.org', '');
$apple  = makeUser('byapple', 'byapple@example.org', '');
$moved  = makeUser('moved', 'moved@example.org', 'pass 123456');
$plain  = makeUser('plain', 'plain@example.org', 'pass 123456');
$only   = makeUser('codeonly', 'codeonly@example.org', '');
$relay  = makeUser('relay', 'abc@privaterelay.appleid.com', 'pass 123456');
$weak   = makeUser('weak', 'weak@example.org', 'pass 123456');
$early  = makeUser('early', 'early@example.org', 'pass 123456');
$never  = makeUser('never', 'never@example.org', 'pass 123456', 'user', 0);

/* The log begins after `early` was created, and before everyone else. */
$db->query("UPDATE tblUsers SET CreatedAt = '2020-01-01 00:00:00' WHERE Id = {$early['id']}");
$db->query("UPDATE tblUsers SET CreatedAt = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE Id <> {$early['id']}");

$used = static function (int $id, string $email) use ($db): void {
    $db->query("INSERT INTO tblEmailVerificationTokens (TokenHash, UserId, Email, ExpiresAt, Used)
                VALUES ('" . hash('sha256', "$id $email") . "', $id, '$email', NOW(), 1)");
};
$signIn = static function (int $id, string $email, string $result = 'success') use ($db): void {
    $json = json_encode(['mode' => 'code', 'email' => $email]);
    $db->query("INSERT INTO tblActivityLog (UserId, Action, Result, Details) VALUES ($id, 'auth.login_email_verify', '$result', '$json')");
};
$provider = static function (int $id, string $email, bool $verified) use ($db): void {
    $json = json_encode(['email_verified' => $verified]);
    $db->query("INSERT INTO tblUserAuthProviders (UserId, Provider, Subject, Email, IdentityJson)
                VALUES ($id, 'apple', 'sub$id', '$email', '$json')");
};
$used($link['id'], 'bylink@example.org');
$signIn($code['id'], 'bycode@example.org');
$provider($apple['id'], 'byapple@example.org', true);
/* None of these prove the CURRENT address. */
$used($moved['id'], 'before@example.org');
$signIn($moved['id'], 'before@example.org');
$signIn($moved['id'], 'moved@example.org', 'failure');
$provider($weak['id'], 'weak@example.org', false);
loginCode($plain['id'], 'plain@example.org', '111111');
$db->query("UPDATE tblEmailLoginTokens SET Used = 1");   /* replaced by a newer code: proof of nothing */
loginCode($plain['id'], 'plain@example.org', '222222');
$pending = emailConfirmIssue($db, $plain['id'], 'plain@example.org');
$signup  = (string)generateEmailVerificationToken($moved['id'])['token'];

$verified = static fn(array $u): int => (int)row($u['id'])['EmailVerified'];
$get = static function (string $path, string $cookie, ?array $post = null): array {
    $c = probeRequest($path, [$cookie], $post === null ? null : http_build_query($post));
    $raw = (string)curl_exec($c);
    return [(int)curl_getinfo($c, CURLINFO_RESPONSE_CODE), $raw];
};

echo "1 — only a global admin\n";
foreach (['nobody' => 'X: y', 'an admin' => "Cookie: ihymns_auth={$other['token']}"] as $who => $header) {
    [$s, $page] = $get('/manage/email-reverify', $header);
    ok("$who is turned away", $s !== 200 && !str_contains($page, 'codeonly@example.org'), (string)$s);
}

echo "2 — the preview\n";
$cookie = "Cookie: ihymns_auth={$boss['token']}";
[$s, $page] = $get('/manage/email-reverify', $cookie);
preg_match('/Set-Cookie: (ihymns_manage_session=[^;]+)/i', $page, $sess);
$cookie .= '; ' . ($sess[1] ?? '');
preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $page, $csrf);
$token = $csrf[1] ?? '';
ok('the page opens', $s === 200 && $token !== '', (string)$s);
$ticked = static function (array $u) use (&$page): ?bool {
    if (!preg_match('/value="' . $u['id'] . '"[^>]*>/', $page, $m)) { return null; }
    return str_contains($m[0], 'checked');
};
ok('proof by link, by sign-in or by provider is not listed', $ticked($link) === null && $ticked($code) === null && $ticked($apple) === null);
ok('unproven accounts are listed and ticked', $ticked($moved) === true && $ticked($plain) === true && $ticked($weak) === true);
ok('those who need a look are listed unticked', $ticked($only) === false && $ticked($other) === false && $ticked($relay) === false && $ticked($early) === false,
    json_encode([$ticked($only), $ticked($other), $ticked($relay), $ticked($early)]));
ok('your own account cannot be picked', $ticked($boss) === false && (bool)preg_match('/value="' . $boss['id'] . '"[^>]*disabled/', $page));
ok('already unverified accounts are not listed', $ticked($never) === null);
ok('opening the page changed nothing', num('SELECT COUNT(*) FROM tblUsers WHERE EmailVerified = 0') === 1);
$mailBefore = count(glob("$mailDir/*") ?: []);

echo "3 — applying needs the form token and the confirmation\n";
$ids = [$moved['id'], $plain['id'], $link['id'], $boss['id']];
$get('/manage/email-reverify', $cookie, ['action' => 'apply', 'confirm' => 'yes', 'ids' => $ids]);
$get('/manage/email-reverify', $cookie, ['action' => 'apply', 'confirm' => 'yes', 'ids' => $ids, 'csrf_token' => str_repeat('0', 64)]);
$get('/manage/email-reverify', $cookie, ['action' => 'apply', 'ids' => $ids, 'csrf_token' => $token]);
ok('without them nothing changes', $verified($moved) === 1 && $verified($plain) === 1);

[$s, $page] = $get('/manage/email-reverify', $cookie, ['action' => 'apply', 'confirm' => 'yes', 'ids' => $ids, 'csrf_token' => $token]);
ok('with them the chosen unproven accounts are marked unverified', $verified($moved) === 0 && $verified($plain) === 0 && str_contains($page, '2 account(s) marked unverified'), (string)$s);
ok('a proven account and your own are left alone, even if posted', $verified($link) === 1 && $verified($boss) === 1);
ok('unchosen accounts are left alone', $verified($weak) === 1 && $verified($only) === 1);
ok('no mail is sent', count(glob("$mailDir/*") ?: []) === $mailBefore);
ok('unused links and codes of a changed account stop working',
    num("SELECT COUNT(*) FROM tblEmailVerificationTokens WHERE UserId IN ({$moved['id']}, {$plain['id']}) AND Used = 0") === 0
    && num("SELECT COUNT(*) FROM tblEmailLoginTokens WHERE Used = 0") === 0);
[$s1] = call('auth_verify_email', ['token' => $signup]);
[$s2] = call('auth_verify_email', ['token' => $pending, 'confirm' => true], $plain['token']);
ok('so a link sent earlier cannot mark it verified again', $s1 === 400 && $s2 === 400 && $verified($moved) === 0 && $verified($plain) === 0, "$s1 $s2");
call('auth_email_login_request', ['email' => 'plain@example.org']);
ok('and no sign-in code is issued for it', num("SELECT COUNT(*) FROM tblEmailLoginTokens WHERE Used = 0") === 0);
call('auth_request_email_verification', [], $plain['token']);
$again = linkTo('plain@example.org');
[$s] = call('auth_verify_email', ['token' => $again, 'confirm' => true]);
ok('a new link does nothing for somebody who is not signed in to the account', $again !== '' && $s === 403 && $verified($plain) === 0, (string)$s);

echo "4 — twice is safe, and it can be undone\n";
$r = emailReverifyApply($db, $ids, $boss['id']);
ok('a second run changes nothing and records nothing', $r['changed'] === 0 && $r['run'] === '' && count(emailReverifyRuns($db)) === 1, json_encode($r));
$run = (string)array_key_first(emailReverifyRuns($db));
ok('the record holds no address', !str_contains((string)$db->query("SELECT SettingValue FROM tblAppSettings WHERE SettingKey LIKE 'email_reverify_run_%'")->fetch_row()[0], '@'));
$db->query("UPDATE tblUsers SET Email = 'moved2@example.org' WHERE Id = {$moved['id']}");
[$s, $page] = $get('/manage/email-reverify', $cookie, ['action' => 'undo', 'run' => $run, 'csrf_token' => $token]);
ok('undo restores an account still on the same address', $verified($plain) === 1 && str_contains($page, '1 account(s) marked verified again'), (string)$s);
ok('but not one that has since moved', $verified($moved) === 0);
ok('undoing twice changes nothing more', emailReverifyUndo($db, $run) === 0 && $verified($never) === 0);
ok('an unknown run name does nothing', emailReverifyUndo($db, 'email_service') === 0);

echo "5 — pruned logs\n";
probeSetting('activity_log_retention_days', '30');
ok('the page is told the log is pruned', emailReverifyPreview($db, $boss['id'])['pruning'] === true);

probeFinish('email re-verification');
