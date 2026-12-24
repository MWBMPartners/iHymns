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
/* Either side of "as the account was made", and a provider for another address. */
$code4  = makeUser('code4', 'code4@example.org', '');
$code6  = makeUser('code6', 'code6@example.org', '');
$appl4  = makeUser('appl4', 'appl4@example.org', '');
$appl6  = makeUser('appl6', 'appl6@example.org', '');
$owner  = makeUser('owner', 'owner@example.org', 'pass 123456');
$often  = makeUser('often', 'often@example.org', '');
$both   = makeUser('both', 'both@example.org', 'pass 123456');
$else   = makeUser('else', 'else@example.org', 'pass 123456');

/* Everyone was made ten days ago, except `early`, made before the log begins. */
$made = (string)$db->query('SELECT NOW() - INTERVAL 10 DAY')->fetch_row()[0];
$db->query("UPDATE tblUsers SET CreatedAt = '$made'");
$db->query("UPDATE tblUsers SET CreatedAt = '2020-01-01 00:00:00' WHERE Id = {$early['id']}");
$db->query("INSERT INTO tblActivityLog (Action, CreatedAt) VALUES ('probe.start', '$made' - INTERVAL 1 DAY)");

$used = static function (int $id, string $email) use ($db): void {
    $db->query("INSERT INTO tblEmailVerificationTokens (TokenHash, UserId, Email, ExpiresAt, Used)
                VALUES ('" . hash('sha256', "$id $email") . "', $id, '$email', NOW(), 1)");
};
/* `$after` is how many seconds after the account was made it happened. */
$signIn = static function (int $id, string $email, int $after = 1, string $result = 'success') use ($db): void {
    $json = json_encode(['mode' => 'code', 'email' => $email]);
    $db->query("INSERT INTO tblActivityLog (UserId, Action, Result, Details, CreatedAt)
                SELECT Id, 'auth.login_email_verify', '$result', '$json', CreatedAt + INTERVAL $after SECOND
                  FROM tblUsers WHERE Id = $id");
};
$provider = static function (int $id, string $email, bool $verified, int $after = 1) use ($db): void {
    $json = json_encode(['email_verified' => $verified]);
    $db->query("INSERT INTO tblUserAuthProviders (UserId, Provider, Subject, Email, IdentityJson, CreatedAt)
                SELECT Id, 'apple', 'sub$id', '$email', '$json', CreatedAt + INTERVAL $after SECOND
                  FROM tblUsers WHERE Id = $id");
};
$used($link['id'], 'bylink@example.org');
$signIn($code['id'], 'bycode@example.org');
$provider($apple['id'], 'byapple@example.org', true);
$signIn($code4['id'], 'code4@example.org', 240);
$signIn($code6['id'], 'code6@example.org', 360);
$provider($appl4['id'], 'appl4@example.org', true, 240);
$provider($appl6['id'], 'appl6@example.org', true, 360);
$signIn($owner['id'], 'owner@example.org', 3 * 86400);
$signIn($often['id'], 'often@example.org', 1);
$signIn($often['id'], 'often@example.org', 5 * 86400);
$used($both['id'], 'both@example.org');
$signIn($both['id'], 'both@example.org', 3 * 86400);
$provider($else['id'], 'different@example.org', true);
/* None of these prove the CURRENT address. */
$used($moved['id'], 'before@example.org');
$signIn($moved['id'], 'before@example.org');
$signIn($moved['id'], 'moved@example.org', 1, 'failure');
$provider($weak['id'], 'weak@example.org', false);
loginCode($plain['id'], 'plain@example.org', '111111');
$db->query("UPDATE tblEmailLoginTokens SET Used = 1");   /* replaced by a newer code: proof of nothing */
loginCode($plain['id'], 'plain@example.org', '222222');
$pending = emailConfirmIssue($db, $plain['id'], 'plain@example.org');
$signup  = (string)generateEmailVerificationToken($moved['id'])['token'];

/* A sign-up by code done for real, so the times are the ones the site writes. */
call('auth_email_login_request', ['email' => 'newbie@example.org']);
$real = (string)$db->query("SELECT Code FROM tblEmailLoginTokens WHERE Email = 'newbie@example.org' AND Used = 0")->fetch_row()[0];
[$s] = call('auth_email_login_verify', ['email' => 'newbie@example.org', 'code' => $real]);
$newbie = ['id' => num("SELECT Id FROM tblUsers WHERE Email = 'newbie@example.org'")];
ok('(a real sign-up by code made a verified account)', $s === 200 && $newbie['id'] > 0, (string)$s);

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
$flags = static function (array $u) use ($db, $boss): ?array {
    foreach (emailReverifyPreview($db, $boss['id'])['candidates'] as $c) {
        if ($c['id'] === $u['id']) { return $c['flags']; }
    }
    return null;
};
ok('proof by link, by sign-in or by provider is not listed', $ticked($link) === null && $ticked($code) === null && $ticked($apple) === null);
ok('nor is an account made by code or provider sign-up, a few minutes allowed',
    $ticked($newbie) === null && $ticked($code4) === null && $ticked($appl4) === null && $ticked($often) === null);
ok('a used link settles it whatever came later', $ticked($both) === null);
ok('a first code sign-in or provider link well after the account was made is listed unticked, saying why',
    $ticked($code6) === false && $ticked($appl6) === false && $ticked($owner) === false
    && in_array('later_proof', (array)$flags($owner), true) && in_array('later_proof', (array)$flags($appl6), true)
    && str_contains($page, htmlspecialchars(EMAIL_REVERIFY_FLAGS['later_proof'], ENT_QUOTES, 'UTF-8')),
    json_encode([$ticked($code6), $ticked($appl6), $ticked($owner)]));
ok('a provider for a DIFFERENT address proves nothing', $ticked($else) === true && $flags($else) === []);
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

[$s] = $get('/manage/email-reverify', $cookie, ['action' => 'apply', 'confirm' => 'yes', 'ids' => [$owner['id']], 'csrf_token' => $token]);
ok('the admin can still choose one listed for a look', $verified($owner) === 0, (string)$s);

echo "5 — more accounts than one page holds\n";
$hash = password_hash('pass 123456', PASSWORD_BCRYPT, ['cost' => 4]);
$bulk = [];
for ($i = 0; $i < 1100; $i++) {
    $bulk[] = "('bulk$i', 'bulk$i@example.org', 1, '$hash', 'b', 'user', '$made')";
}
$db->query('INSERT INTO tblUsers (Username, Email, EmailVerified, PasswordHash, DisplayName, Role, CreatedAt) VALUES ' . implode(',', $bulk));
$want = array_column(emailReverifyPreview($db, $boss['id'])['candidates'], 'id');
sort($want);

/** Follow "Next page" from the start, optionally doing something on each page. */
$walk = static function (?callable $onPage = null) use ($get, $cookie): array {
    $seen = [];
    $path = '/manage/email-reverify';
    for ($n = 0; $n < 10 && $path !== null; $n++) {
        [, $page] = $get($path, $cookie);
        preg_match_all('/name="ids\[\]"\s+value="(\d+)"/', $page, $m);
        $ids  = array_map('intval', $m[1]);
        $seen = array_merge($seen, $ids);
        $next = preg_match('#href="(/manage/email-reverify\?after=\d+)">Next page#', $page, $l) ? $l[1] : null;
        if ($onPage !== null) { $onPage($path, $ids, $n); }
        $path = $next;
    }
    return $seen;
};
$seen = $walk();
ok('paging reaches every listed account once, ' . count($want) . ' of them', count($want) > 1000 && $seen === $want, count($seen) . ' seen');
[, $page] = $get('/manage/email-reverify', $cookie);
ok('the page says which part it shows', str_contains($page, 'Showing 1 to 500 of ' . count($want) . '.') && !str_contains($page, 'Run again'));
$changedIds = [];
$seen = $walk(static function (string $path, array $ids, int $n) use ($get, $cookie, $token, &$changedIds, &$reply): void {
    if ($n !== 0) { return; }
    $changedIds = array_slice($ids, -3);
    [, $reply] = $get($path, $cookie, ['action' => 'apply', 'confirm' => 'yes', 'ids' => $changedIds, 'csrf_token' => $token]);
});
ok('changing some on a page skips nothing on the pages after it',
    str_contains($reply, '3 account(s) marked unverified') && $seen === $want, count($seen) . ' seen');

echo "6 — a run larger than one stored batch can be undone in full\n";
$rest = array_values(array_diff($want, $changedIds, [$boss['id']]));
$done = emailReverifyApply($db, $rest, $boss['id']);
ok('a run over more than one batch', $done['changed'] > 2 * EMAIL_REVERIFY_CHUNK && $done['changed'] === count($rest), json_encode($done));
ok('is listed with its full size', (emailReverifyRuns($db)[$done['run']] ?? 0) === $done['changed']);
$back = emailReverifyUndo($db, $done['run']);
ok('and undo restores every one',
    $back === $done['changed'] && num('SELECT COUNT(*) FROM tblUsers WHERE EmailVerified = 0 AND Id IN (' . implode(',', $rest) . ')') === 0,
    "$back of {$done['changed']}");

echo "6b — deleting an account removes it from the stored runs\n";
$held = static function () use ($db): array {
    $ids = [];
    foreach ($db->query("SELECT SettingValue FROM tblAppSettings WHERE SettingKey LIKE 'email\\_reverify\\_run\\_%'")->fetch_all() as [$v]) {
        foreach ((array)json_decode((string)$v, true) as $e) { $ids[(int)$e['id']] = (string)$e['h']; }
    }
    return $ids;
};
$before = $held();
$gone   = $plain['id'];
ok('the account is on record first', isset($before[$gone]) && count($before) > 1);
[$s, $r] = deleteAccount($plain, 'pass 123456');
$after = $held();
unset($before[$gone]);
ok('deleted: its hash is gone and every other entry is kept', $s === 200 && $after === $before, "$s " . json_encode($r));

echo "7 — pruned logs\n";
probeSetting('activity_log_retention_days', '30');
ok('the page is told the log is pruned', emailReverifyPreview($db, $boss['id'])['pruning'] === true);

probeFinish('email re-verification');
