<?php

declare(strict_types=1);

/**
 * test-email-change.php — changing and confirming the address on an account
 * ========================================================================
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * Real api.php, real database, overlapping requests (see lib/email_probe.php).
 *
 *   IHYMNS_TEST_DSN='host=127.0.0.1;port=3306;user=root;pass=' \
 *       php tests/php/test-email-change.php
 *
 * SKIPS, loudly, when no MySQL/MariaDB server is reachable.
 */

$root = dirname(__DIR__, 2);
require __DIR__ . '/lib/email_probe.php';
probeStart($root);
require $root . '/appWeb/public_html/manage/includes/auth.php';
require $root . '/appWeb/public_html/includes/email_change.php';

$alice = makeUser('alice', 'alice@example.org', 'correct horse');
$bob   = makeUser('bob', 'bob@example.org', '');
$carol = makeUser('carol', 'carol@example.org', 'carol pass 1');
$admin = makeUser('boss', 'boss@example.org', 'boss pass 12', 'global_admin');
$A = $alice['id'];
$B = $bob['id'];

$change = static fn(array $u, string $email, array $extra = []) =>
    call('auth_update_profile', ['display_name' => $u['username'], 'email' => $email] + $extra, $u['token']);
$confirm = static fn(string $link, ?string $token, bool $yes = true) =>
    call('auth_verify_email', ['token' => $link] + ($yes ? ['confirm' => true] : []), $token);
$unused = static fn(int $id) => num("SELECT COUNT(*) FROM tblEmailVerificationTokens WHERE UserId = $id AND Used = 0");

echo "1 — the display name alone needs nothing new\n";
[$s, $r] = call('auth_me', null, $alice['token']);
ok('auth_me reports the address and whether it is verified',
    $s === 200 && ($r['user']['email'] ?? null) === 'alice@example.org' && ($r['user']['email_verified'] ?? null) === true, "$s " . json_encode($r));
foreach ([['no email field', []], ['same address, other case', ['email' => 'ALICE@example.org']], ['empty email', ['email' => '']]] as [$label, $extra]) {
    [$s, $r] = call('auth_update_profile', ['display_name' => 'Alice A'] + $extra, $alice['token']);
    $now = row($A);
    ok("$label: saved, address and verification untouched",
        $s === 200 && $now['DisplayName'] === 'Alice A' && $now['Email'] === 'alice@example.org' && (int)$now['EmailVerified'] === 1,
        "$s " . json_encode([$r, $now]));
}

echo "2 — asking to change the address (account with a password)\n";
[$s, $r] = $change($alice, 'new@example.org');
ok('without the password: refused', $s === 403 && ($r['confirm'] ?? '') === 'password', "$s " . json_encode($r));
[$s] = $change($alice, 'new@example.org', ['current_password' => 'nope']);
ok('wrong password: refused', $s === 403 && $unused($A) === 0, (string)$s);
ok('the refusal is logged', num("SELECT COUNT(*) FROM tblActivityLog WHERE Action = 'auth.email_change' AND Result = 'failure' AND UserId = $A") === 1);
[$s, $r] = $change($alice, 'Carol@example.org', ['current_password' => 'correct horse']);
ok("another account's address: refused with the sign-up wording",
    $s === 409 && ($r['error'] ?? '') === 'That email address is already registered.', "$s " . json_encode($r));

[$s, $r] = $change($alice, 'New@Example.org', ['current_password' => 'correct horse']);
$now = row($A);
ok('right password: the account KEEPS its address, still verified',
    $s === 200 && $now['Email'] === 'alice@example.org' && (int)$now['EmailVerified'] === 1
    && ($r['pending_email'] ?? null) === 'new@example.org' && ($r['user']['email'] ?? null) === 'alice@example.org', "$s " . json_encode([$r, $now]));
$firstLink = linkTo('new@example.org');
$mail = mailTo('new@example.org')[0] ?? '';
ok('the new address gets a link, and is told what confirming does',
    $firstLink !== '' && str_contains($mail, 'move the iHymns account') && str_contains($mail, 'alice') && str_contains($mail, 'signed in'), $mail);
ok('the current address is told a change was requested',
    str_contains(mailTo('alice@example.org')[0] ?? '', 'Nothing changes until') && !str_contains(mailTo('alice@example.org')[0] ?? '', 'new@example.org'));

echo "3 — confirming\n";
[$s, $r] = call("auth_verify_email&token=$firstLink", null);
ok('opening the link signed out: asks for sign-in, changes nothing',
    $s === 403 && ($r['signin_required'] ?? null) === true && row($A)['Email'] === 'alice@example.org', "$s " . json_encode($r));
[$s] = $confirm($firstLink, null);
ok('posting it signed out: refused', $s === 403 && row($A)['Email'] === 'alice@example.org', (string)$s);
[$s] = $confirm($firstLink, $carol['token']);
ok('signed in to another account: refused', $s === 403 && row($A)['Email'] === 'alice@example.org' && row($carol['id'])['Email'] === 'carol@example.org', (string)$s);
[$s, $r] = call("auth_verify_email&token=$firstLink", null, $alice['token']);
ok('opening it signed in only asks',
    $s === 200 && ($r['confirm_required'] ?? null) === true && ($r['username'] ?? '') === 'alice' && row($A)['Email'] === 'alice@example.org', "$s " . json_encode($r));
[$s] = $confirm($firstLink, $alice['token'], false);
ok('posting without the yes only asks', $s === 200 && row($A)['Email'] === 'alice@example.org');
foreach (['1', 'true'] as $yes) {
    [$s, $r] = call("auth_verify_email&token=$firstLink&confirm=$yes", null, $alice['token']);
    ok("a yes in the address itself (confirm=$yes) only asks too",
        $s === 200 && ($r['confirm_required'] ?? null) === true && row($A)['Email'] === 'alice@example.org', "$s " . json_encode($r));
}

/* A link past its time: refused at each of the three places it is looked at. */
$old  = makeUser('olive', 'olive@example.org', 'olive pass 1');
$late = emailConfirmIssue($db, $old['id'], 'olive2@example.org');
$db->query("UPDATE tblEmailVerificationTokens SET ExpiresAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE UserId = {$old['id']}");
[$s] = call("auth_verify_email&token=$late", null, $old['token']);
ok('an expired link is not offered', $s === 400, (string)$s);
[$s] = $confirm($late, $old['token']);
ok('nor accepted', $s === 400 && row($old['id'])['Email'] === 'olive@example.org', (string)$s);
ok('looking it up finds nothing', emailConfirmFind($db, $late) === null);
ok('and applying it does nothing', emailConfirmApply($db, $late, $old['id'])['status'] === 'invalid' && row($old['id'])['Email'] === 'olive@example.org');

/* Asking again replaces the earlier link. */
$change($alice, 'newer@example.org', ['current_password' => 'correct horse']);
$link = linkTo('newer@example.org');
[$s] = $confirm($firstLink, $alice['token']);
ok('an earlier link stops working when a newer one is asked for', $s === 400 && row($A)['Email'] === 'alice@example.org', (string)$s);

loginCode($A, 'alice@example.org', '111111');
loginCode(null, 'newer@example.org', '121212');
$db->query("INSERT INTO tblPasswordResetTokens (Token, UserId, ExpiresAt) VALUES ('" . str_repeat('a', 64) . "', $A, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))");
[$s, $r] = $confirm($link, $alice['token']);
$now = row($A);
ok('confirming moves the account and marks the address verified',
    $s === 200 && $now['Email'] === 'newer@example.org' && (int)$now['EmailVerified'] === 1, "$s " . json_encode([$r, $now]));
ok('sign-in codes for the account and for the new address alone are retired', num("SELECT COUNT(*) FROM tblEmailLoginTokens WHERE Used = 0") === 0);
ok('the password-reset link is removed', num("SELECT COUNT(*) FROM tblPasswordResetTokens WHERE UserId = $A") === 0);
ok('the previous address is told', count(mailTo('alice@example.org')) === 3 && str_contains(mailTo('alice@example.org')[2], 'was changed'));
[$s] = $confirm($link, $alice['token']);
ok('a link works once', $s === 400, (string)$s);

echo "4 — a new password cancels a request that has not been confirmed\n";
$change($carol, 'carol2@example.org', ['current_password' => 'carol pass 1']);
$link = linkTo('carol2@example.org');
[$s] = call('auth_change_password', ['current_password' => 'carol pass 1', 'new_password' => 'carol pass 22'], $carol['token']);
[$s2] = $confirm($link, $carol['token']);
ok('after a password change the link is dead', $s === 200 && $s2 === 400 && row($carol['id'])['Email'] === 'carol@example.org', "$s $s2");
foreach (['resetPassword', 'changeUserPassword'] as $n => $how) {
    $u = makeUser("pw$n", "pw$n@example.org", 'pw pass 1234');
    emailConfirmIssue($db, $u['id'], "pw{$n}new@example.org");
    if ($how === 'resetPassword') {
        $raw = generatePasswordResetToken("pw$n")['token'] ?? '';
        resetPassword($raw, 'another pass 12');
    } else {
        changeUserPassword($u['id'], 'another pass 12');
    }
    ok("$how() cancels it too", $unused($u['id']) === 0);
}

echo "5 — account without a password\n";
[$s, $r] = $change($bob, 'bob2@example.org');
ok('without a code: refused, asks for an emailed code', $s === 403 && ($r['confirm'] ?? '') === 'email_code', "$s " . json_encode($r));
[$s] = $change($bob, 'bob2@example.org', ['current_password' => 'anything']);
ok('a password does not stand in for the code', $s === 403, (string)$s);
[$s] = $change($bob, 'bob2@example.org', ['identityToken' => 'x.y.z', 'nonce' => 'n']);
ok('nor does a provider token', $s === 403 && $unused($B) === 0, (string)$s);
loginCode($carol['id'], 'bob@example.org', '565656');
[$s] = $change($bob, 'bob2@example.org', ['email_code' => '565656']);
ok("a code belonging to another account is not accepted", $s === 403 && $unused($B) === 0, (string)$s);
loginCode(null, 'bob@example.org', '575757');
[$s] = $change($bob, 'bob2@example.org', ['email_code' => '575757']);
ok('nor a code issued to no account', $s === 403 && $unused($B) === 0, (string)$s);
[$s] = call('auth_update_profile', ['display_name' => 'bob', 'remove_email' => true], $bob['token']);
ok('the only way in cannot be removed', $s === 409 && row($B)['Email'] === 'bob@example.org', (string)$s);
call('auth_email_login_request', ['email' => 'bob@example.org']);
$code = (string)$db->query("SELECT Code FROM tblEmailLoginTokens WHERE UserId = $B AND Used = 0")->fetch_row()[0];
[$s, $r] = $change($bob, 'bob2@example.org', ['email_code' => $code]);
ok('with the code sent to the current address: requested, address kept',
    $s === 200 && row($B)['Email'] === 'bob@example.org' && ($r['pending_email'] ?? null) === 'bob2@example.org', "$s " . json_encode($r));
[$s] = call('auth_email_login_request', ['email' => 'bob@example.org']);
ok('so the old address still signs in while the new one is unconfirmed (a mistype locks nobody out)',
    num("SELECT COUNT(*) FROM tblEmailLoginTokens WHERE UserId = $B AND Used = 0") === 1);

$stuck = makeUser('stuck', 'stuck@example.org', '', 'user', 0);
[$s, $r] = $change($stuck, 'other@example.org');
ok('no password and an unverified address: cannot be changed here',
    $s === 403 && ($r['confirm'] ?? '') === 'unavailable' && row($stuck['id'])['Email'] === 'stuck@example.org' && $unused($stuck['id']) === 0, "$s " . json_encode($r));
$apple = makeUser('apple', '', '', 'user', 0);
$db->query("INSERT INTO tblUserAuthProviders (UserId, Provider, Subject) VALUES ({$apple['id']}, 'apple', 's1')");
[$s, $r] = $change($apple, 'apple@example.org', ['identityToken' => 'x.y.z', 'nonce' => 'n']);
ok('a provider-only account with no address: the same', $s === 403 && ($r['confirm'] ?? '') === 'unavailable' && $unused($apple['id']) === 0, "$s " . json_encode($r));

echo "6 — a code or link counts only for the address it was issued for\n";
$dan  = makeUser('dan', 'dan@example.org', 'dan pass 123', 'user', 0);
$D    = $dan['id'];
$link = (string)generateEmailVerificationToken($D, 'dan@example.org')['token'];
ok('no sign-up link is issued for an address the account does not have', generateEmailVerificationToken($D, 'else@example.org') === null);
$db->query("UPDATE tblUsers SET Email = 'dan2@example.org' WHERE Id = $D");
[$s] = call('auth_verify_email', ['token' => $link]);
ok('sign-up link after the address moved: refused, still unverified', $s === 400 && (int)row($D)['EmailVerified'] === 0, (string)$s);

$eve = makeUser('eve', 'eve@example.org', 'eve pass 123', 'user', 0);
$E   = $eve['id'];
$raw = loginCode($E, 'eve@example.org', '131313');
$db->query("UPDATE tblUsers SET Email = 'eve2@example.org' WHERE Id = $E");
[$s] = call('auth_email_login_verify', ['token' => $raw]);
ok('sign-in link after the address moved: refused, still unverified', $s === 401 && (int)row($E)['EmailVerified'] === 0, (string)$s);
loginCode($E, 'eve@example.org', '141414');
[$s] = call('auth_email_login_verify', ['email' => 'eve@example.org', 'code' => '141414']);
ok('sign-in code after the address moved: refused', $s === 401, (string)$s);
foreach ([[$E, 'eve@example.org', 'the account has moved on'], [null, 'eve2@example.org', 'an account has since taken the address']] as [$uid, $addr, $why]) {
    try {
        completeEmailLogin($addr, $uid);
        ok("completing a sign-in is refused when $why", false);
    } catch (EmailLoginAddressMoved $e) {
        ok("completing a sign-in is refused when $why", (int)row($E)['EmailVerified'] === 0);
    }
}

echo "7 — the address moves while a request is in flight\n";
$holder = secondConnection();
$fay  = makeUser('fay', 'fay@example.org', 'fay pass 123', 'user', 0);
$F    = $fay['id'];
$link = (string)generateEmailVerificationToken($F)['token'];
$holder->begin_transaction();
$holder->query("UPDATE tblUsers SET Email = 'fay2@example.org' WHERE Id = $F");
[$s] = whileHolding($holder, apiRequest('auth_verify_email', ['token' => $link]));
ok('sign-up link: refused, the new address stays unverified', $s === 400 && (int)row($F)['EmailVerified'] === 0, (string)$s);

$gil = makeUser('gil', 'gil@example.org', '', 'user', 1);
$G   = $gil['id'];
loginCode($G, 'gil@example.org', '151515');
$holder->begin_transaction();
$holder->query("UPDATE tblUsers SET Email = 'gil2@example.org', EmailVerified = 0 WHERE Id = $G");
[$s] = whileHolding($holder, apiRequest('auth_email_login_verify', ['email' => 'gil@example.org', 'code' => '151515']));
ok('sign-in code: refused, the new address stays unverified', $s === 401 && (int)row($G)['EmailVerified'] === 0, (string)$s);

$hal = makeUser('hal', 'hal@example.org', 'hal pass 123');
$change($hal, 'wanted@example.org', ['current_password' => 'hal pass 123']);
$link  = linkTo('wanted@example.org');
$other = makeUser('ivy', 'ivy@example.org', 'ivy pass 123');
$holder->begin_transaction();
$holder->query("UPDATE tblUsers SET Email = 'wanted@example.org' WHERE Id = {$other['id']}");
[$s, $r] = whileHolding($holder, apiRequest('auth_verify_email', ['token' => $link, 'confirm' => true], $hal['token']));
ok('confirming while another account takes the address: 409, one owner',
    $s === 409 && row($hal['id'])['Email'] === 'hal@example.org' && num("SELECT COUNT(*) FROM tblUsers WHERE Email = 'wanted@example.org'") === 1, "$s " . json_encode($r));

$holder->begin_transaction();
$holder->query("UPDATE tblUsers SET Email = 'claimed@example.org' WHERE Id = {$other['id']}");
[$s] = whileHolding($holder, apiRequest('admin_user_update', ['user_id' => $hal['id'], 'display_name' => 'hal', 'email' => 'claimed@example.org'], $admin['token']));
ok('the admin path waits for the other claim too: 409, one owner',
    $s === 409 && num("SELECT COUNT(*) FROM tblUsers WHERE Email = 'claimed@example.org'") === 1, (string)$s);

$jo = makeUser('jo', 'jo@example.org', '');
loginCode($jo['id'], 'jo@example.org', '161616');
$holder->begin_transaction();
$holder->query("UPDATE tblEmailLoginTokens SET Used = 1 WHERE Code = '161616'");
[$s] = whileHolding($holder, apiRequest('auth_email_login_verify', ['email' => 'jo@example.org', 'code' => '161616']));
ok('a code claimed by another request cannot be used twice', $s === 401, (string)$s);

echo "8 — two accounts claiming one address at once\n";
$bad = [];
for ($i = 0; $i < 8; $i++) {
    $pair = [makeUser("k$i", "k$i@example.org", 'pair pass 12'), makeUser("l$i", "l$i@example.org", 'pair pass 12')];
    $links = [];
    foreach ($pair as $n => $u) {
        $links[$n] = emailConfirmIssue($db, $u['id'], "both$i@example.org");
    }
    $res = together([
        apiRequest('auth_verify_email', ['token' => $links[0], 'confirm' => true], $pair[0]['token']),
        apiRequest('auth_verify_email', ['token' => $links[1], 'confirm' => true], $pair[1]['token']),
    ]);
    $codes = [$res[0][0], $res[1][0]];
    sort($codes);
    if ($codes !== [200, 409] || num("SELECT COUNT(*) FROM tblUsers WHERE Email = 'both$i@example.org'") !== 1) { $bad[] = $codes; }
    $res = together([
        apiRequest('admin_user_update', ['user_id' => $pair[0]['id'], 'display_name' => 'x', 'email' => "adm$i@example.org"], $admin['token']),
        apiRequest('admin_user_update', ['user_id' => $pair[1]['id'], 'display_name' => 'x', 'email' => "adm$i@example.org"], $admin['token']),
    ]);
    $codes = [$res[0][0], $res[1][0]];
    sort($codes);
    if ($codes !== [200, 409] || num("SELECT COUNT(*) FROM tblUsers WHERE Email = 'adm$i@example.org'") !== 1) { $bad[] = $codes; }
}
ok('one gets it, the other 409, never 500 (8 rounds, both paths)', $bad === [], json_encode($bad));

echo "9 — attempt limits hold under simultaneous requests\n";
$max = makeUser('max', 'max@example.org', 'max pass 123');
$res = together(array_map(static fn(int $i) => apiRequest('auth_update_profile',
    ['display_name' => 'max', 'email' => 'mx@example.org', 'current_password' => "wrong $i"], $max['token']), range(1, 40)));
$judged  = count(array_filter($res, static fn($r) => $r[0] === 403));
$limited = count(array_filter($res, static fn($r) => $r[0] === 429));
ok('40 guesses at a password: at most 10 judged, the rest 429', $judged <= 10 && $judged + $limited === 40, "$judged judged, $limited limited");
$db->query("DELETE FROM tblLoginAttempts");
$res = together(array_map(static fn(int $i) => apiRequest('auth_email_login_verify',
    ['email' => 'max@example.org', 'code' => sprintf('%06d', $i)]), range(1, 40)));
$judged  = count(array_filter($res, static fn($r) => $r[0] === 401));
$limited = count(array_filter($res, static fn($r) => $r[0] === 429));
ok('40 guesses at a code: at most 10 judged, the rest 429', $judged <= 10 && $judged + $limited === 40, "$judged judged, $limited limited");
$db->query("DELETE FROM tblLoginAttempts");
for ($i = 0; $i < 12; $i++) {
    loginCode($max['id'], 'max@example.org', '171717');
    [$s] = call('auth_email_login_verify', ['email' => 'max@example.org', 'code' => '171717']);
}
ok('right codes are not counted as guesses', $s === 200, (string)$s);

echo "10 — verifying the current address again\n";
$ned = makeUser('ned', 'ned@example.org', 'ned pass 123', 'user', 0);
[$s] = call('auth_request_email_verification', [], $ned['token']);
$link = linkTo('ned@example.org');
ok('a link is sent to the current address', $s === 200 && $link !== '', (string)$s);
[$s] = $confirm($link, null);
ok('it needs the sign-in too', $s === 403 && (int)row($ned['id'])['EmailVerified'] === 0, (string)$s);
[$s] = $confirm($link, $ned['token']);
ok('confirming verifies it', $s === 200 && (int)row($ned['id'])['EmailVerified'] === 1, (string)$s);
[$s] = call('auth_request_email_verification', [], $ned['token']);
ok('nothing to send once verified', $s === 409, (string)$s);

echo "11 — removing the address, and mail that cannot be sent\n";
$oz = makeUser('oz', 'oz@example.org', 'oz pass 1234');
loginCode($oz['id'], 'oz@example.org', '181818');
$db->query("UPDATE tblAppSettings SET SettingValue = '1' WHERE SettingKey = 'email_smtp_port'");
[$s, $r] = $change($oz, 'oz2@example.org', ['current_password' => 'oz pass 1234']);
ok('the link cannot be sent: nothing changes and nothing is left pending',
    $s === 200 && ($r['verification_email_sent'] ?? null) === false && array_key_exists('pending_email', $r) && $r['pending_email'] === null
    && row($oz['id'])['Email'] === 'oz@example.org' && $unused($oz['id']) === 0, "$s " . json_encode($r));
[$s] = call('auth_update_profile', ['display_name' => 'oz', 'remove_email' => true], $oz['token']);
ok('removal without the password: refused', $s === 403, (string)$s);
[$s] = call('auth_update_profile', ['display_name' => 'oz', 'remove_email' => true, 'current_password' => 'oz pass 1234'], $oz['token']);
ok('with it: removed, unverified, old code retired',
    $s === 200 && row($oz['id'])['Email'] === '' && (int)row($oz['id'])['EmailVerified'] === 0
    && num("SELECT COUNT(*) FROM tblEmailLoginTokens WHERE UserId = {$oz['id']} AND Used = 0") === 0, (string)$s);
$db->query("UPDATE tblAppSettings SET SettingValue = '" . $GLOBALS['smtpPort'] . "' WHERE SettingKey = 'email_smtp_port'");

echo "12 — the admin paths\n";
$pat = makeUser('pat', 'pat@example.org', 'pat pass 123');
$P   = $pat['id'];
$send = static fn(int $id, array $extra) => call('admin_user_update', ['user_id' => $id, 'display_name' => 'x'] + $extra, $admin['token']);
[$s] = $send($P, []);
ok('no email field leaves the address alone', $s === 200 && row($P)['Email'] === 'pat@example.org' && (int)row($P)['EmailVerified'] === 1, (string)$s);
[$s] = $send($P, ['email' => 'newer@example.org']);
ok("another account's address is refused", $s === 409 && row($P)['Email'] === 'pat@example.org', (string)$s);
loginCode($P, 'pat@example.org', '191919');
$oldLink = emailConfirmIssue($db, $P, 'patx@example.org');
[$s] = $send($P, ['email' => 'pat2@example.org']);
ok('a changed address applies at once, unverified', $s === 200 && row($P)['Email'] === 'pat2@example.org' && (int)row($P)['EmailVerified'] === 0, (string)$s);
ok('the new address gets a link and the old one a notice', linkTo('pat2@example.org') !== '' && count(mailTo('pat@example.org')) === 1);
[$s, $r] = call('auth_verify_email', ['token' => linkTo('pat2@example.org')]);
ok('the account has a password, so that link does nothing without signing in',
    $s === 403 && ($r['signin_required'] ?? null) === true && (int)row($P)['EmailVerified'] === 0, "$s " . json_encode($r));
[$s] = $confirm($oldLink, $pat['token']);
ok('a link asked for before the change is dead', $s === 400 && row($P)['Email'] === 'pat2@example.org', (string)$s);
ok('and the old sign-in code', num("SELECT COUNT(*) FROM tblEmailLoginTokens WHERE UserId = $P AND Used = 0") === 0);
$quin = makeUser('quin', 'quin@example.org', '');
$send($quin['id'], ['email' => 'quin2@example.org']);
[$s] = call('auth_verify_email', ['token' => linkTo('quin2@example.org')]);
ok('an account with no password can verify without signing in', $s === 200 && (int)row($quin['id'])['EmailVerified'] === 1, (string)$s);
[$s] = $send($admin['id'], ['email' => 'boss2@example.org']);
ok('your own address is not changed by the admin API', $s === 403 && row($admin['id'])['Email'] === 'boss@example.org', (string)$s);
[$s] = call('admin_user_create', ['username' => 'erin', 'password' => 'erin pass 12', 'role' => 'user', 'email' => 'pat2@example.org'], $admin['token']);
ok('cannot create a second account with an address in use', $s === 409, (string)$s);

$cookie = "Cookie: ihymns_auth={$admin['token']}";
$c      = probeRequest('/manage/users', [$cookie], null);
$page   = (string)curl_exec($c);
preg_match('/Set-Cookie: ([^=]+=[^;]+)/i', $page, $sess);
preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $page, $csrf);
foreach ([[$admin['id'], 'boss3@example.org'], [$P, 'pat3@example.org']] as [$id, $addr]) {
    $c = probeRequest('/manage/users', [$cookie . '; ' . ($sess[1] ?? '')], http_build_query([
        'csrf_token' => $csrf[1] ?? '', 'action' => 'update_profile', 'user_id' => $id, 'display_name' => 'x', 'email' => $addr,
    ]));
    $posted = (string)curl_exec($c);
    if ($id === $admin['id']) {
        $selfReply = $posted;
    }
}
ok('/manage/users changes another account', row($P)['Email'] === 'pat3@example.org', row($P)['Email']);
ok('but not your own, and it says so',
    row($admin['id'])['Email'] === 'boss@example.org' && str_contains($selfReply, 'account settings'), row($admin['id'])['Email']);

echo "13 — confirming is paused when account writes are switched off\n";
$quinn = makeUser('quinn', 'quinn@example.org', 'quinn pass 12');
[$s] = $change($quinn, 'quinn2@example.org', ['current_password' => 'quinn pass 12']);
$link = linkTo('quinn2@example.org');
probeSetting('account_writes_channels', 'none');
[$s, $r] = $confirm($link, $quinn['token']);
ok('paused: 409 account_writes_off_here, the address stays',
    $s === 409 && ($r['reason'] ?? '') === 'account_writes_off_here' && row($quinn['id'])['Email'] === 'quinn@example.org', "$s " . json_encode($r));
probeSetting('account_writes_channels', 'production,beta,alpha');
[$s] = $confirm($link, $quinn['token']);
ok('switched back on: the same link confirms', $s === 200 && row($quinn['id'])['Email'] === 'quinn2@example.org', (string)$s);

echo "14 — the per-address limit on sign-in codes holds under simultaneous requests\n";
$db->query("DELETE FROM tblLoginAttempts");
$key = 'evc:' . substr(hash('sha256', 'quinn2@example.org'), 0, 40);
for ($i = 0; $i < 8; $i++) {
    $db->query("INSERT INTO tblLoginAttempts (IpAddress, Username, Success) VALUES ('$key', 'email_verify_id', 0)");
}
$res = together(array_map(static fn($i) => apiRequest('auth_email_login_verify',
    ['email' => 'quinn2@example.org', 'code' => sprintf('%06d', $i)]), range(1, 8)));
$judged  = count(array_filter($res, static fn($r) => $r[0] === 401));
$limited = count(array_filter($res, static fn($r) => $r[0] === 429));
ok('2 places left, 8 guesses at once: at most 2 judged, the rest 429', $judged <= 2 && $judged + $limited === 8, "$judged judged, $limited limited");

echo "15 — after the account is deleted no address is left\n";
/* Every column of every table, so a place nobody thought of is found too. */
$leftovers = static function (array $needles) use ($db): array {
    $found = [];
    foreach ($db->query("SHOW TABLES")->fetch_all() as [$table]) {
        foreach ($db->query("SELECT * FROM `$table`")->fetch_all(MYSQLI_ASSOC) as $r) {
            foreach ($r as $col => $value) {
                foreach ($needles as $needle) {
                    if (is_string($value) && stripos($value, $needle) !== false) { $found["$table.$col: $needle"] = true; }
                }
            }
        }
    }
    return array_keys($found);
};
$db->query("DELETE FROM tblLoginAttempts");
$zed = makeUser('zed', 'zed.before@example.org', 'zed pass 123');
[$s] = $change($zed, 'zed.after@example.org', ['current_password' => 'zed pass 123']);
[$s2] = $confirm(linkTo('zed.after@example.org'), $zed['token']);
ok('the address is changed and confirmed', $s === 200 && $s2 === 200 && row($zed['id'])['Email'] === 'zed.after@example.org', "$s $s2");
/* A row of the other nested shape, as a username change writes it. */
$db->query("INSERT INTO tblActivityLog (UserId, Action, Details) VALUES ({$zed['id']}, 'user.rename', '{\"before\":{\"username\":\"zed.old.name\"},\"after\":{\"username\":\"zed.new.name\"}}')");
$traces = ['zed.before@example.org', 'zed.after@example.org', 'zed.old.name', 'zed.new.name'];
ok('the log holds them first', num("SELECT COUNT(*) FROM tblActivityLog WHERE UserId = {$zed['id']} AND Details LIKE '%zed.before@example.org%'") >= 2);
[$s, $r] = deleteAccount($zed, 'zed pass 123');
ok('the account is deleted', $s === 200, "$s " . json_encode($r));
$left = $leftovers($traces);
ok('no old or new address or username is left anywhere in the database', $left === [], json_encode($left));
ok('the log rows themselves are kept',
    num("SELECT COUNT(*) FROM tblActivityLog WHERE UserId = {$zed['id']} AND Action IN ('auth.email_change', 'auth.email_verification')") === 2);

probeFinish('email-change');
