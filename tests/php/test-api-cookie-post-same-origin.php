<?php

declare(strict_types=1);

/**
 * iHymns — every POST signed in by cookie gets the same-origin check (rules #29, #48)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a signed-in browser sends its cookie by itself, so api.php also checks
 * the request came from our own address. This asks every action it has, not a
 * typed list, so a new action is covered the day it is added.
 *
 * Real requests to a throw-away server and database; without IHYMNS_TEST_DSN it
 * prints SKIP: NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-api-cookie-post-same-origin.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

/* Every action name in the dispatch switch, read from the file itself. */
$code = '';
foreach (token_get_all((string)file_get_contents(dirname(__DIR__, 2) . '/appWeb/public_html/api.php')) as $t) {
    if (is_array($t) && ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT)) { continue; }
    $code .= is_array($t) ? $t[1] : $t;
}
$switch = substr($code, (int)strpos($code, 'switch ($action) {'));
preg_match_all('/^        case \'([a-z0-9_]+)\'\s*:/m', $switch, $m);
$actions = array_values(array_unique($m[1]));
chk('the actions were found', count($actions) > 200, (string)count($actions));

$ctx = lh_boot('ihymns_t2441_origin');
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail ? 1 : 0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
$db = $ctx['db'];
$token = bin2hex(random_bytes(32));
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'editor', 'x', 'editor', 1)");
$db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $token) . "', 7001, NOW() + INTERVAL 1 DAY)");

/* One POST with the headers given; no body worth acting on. */
$send = static function (string $action, array $headers, bool $cookie = true) use ($ctx, $token): array {
    $ch = curl_init($ctx['servers']['alpha'] . '/api.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20, CURLOPT_POSTFIELDS => '{}',
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest'], $headers)]);
    if ($cookie) { curl_setopt($ch, CURLOPT_COOKIE, 'ihymns_auth=' . $token); }
    $raw = (string)curl_exec($ch);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'data' => (array)json_decode($raw, true), 'raw' => $raw];
};
$refused = static fn(array $r): bool => $r['status'] === 403 && ($r['data']['reason'] ?? '') === 'csrf';
$away = 'Origin: https://elsewhere.test';
$home = 'Origin: ' . $ctx['servers']['alpha'];

$open = [];
foreach ($actions as $action) {
    if (!$refused($send($action, [$away]))) { $open[] = $action; }
}
chk('every action refuses a cookie POST from another address', $open === [], count($open) . ' do not: ' . implode(' ', array_slice($open, 0, 12)));

chk('...and one whose Referer is another address', $refused($send('admin_song_link', ['Referer: https://elsewhere.test/x'])));
chk('...and one the browser labels cross-site', $refused($send('admin_song_link', [$home, 'Sec-Fetch-Site: cross-site'])));
$r = $send('admin_song_link', [$home]);
chk('our own address reaches the action', !$refused($r) && $r['status'] === 400, $r['status'] . ' ' . $r['raw']);
/* The apps send no Origin or Referer, and may still hold a cookie. */
$r = $send('admin_song_unlink', []);
chk('a request naming no address at all is left as it was', !$refused($r) && $r['status'] === 400, $r['status'] . ' ' . $r['raw']);
chk('...except where the action asks for one, as joining and linking do', $refused($send('admin_song_link', [])) && $refused($send('admin_song_link_join', [])));
$r = $send('admin_song_link', [$away, 'Authorization: Bearer ' . $token], true);
chk('a bearer sign-in is not asked for an address', $r['status'] === 400, $r['status'] . ' ' . $r['raw']);
$r = $send('admin_song_link', [$away], false);
chk('with no cookie there is no signed-in browser to protect', $r['status'] === 401 && !$refused($r), $r['status'] . ' ' . $r['raw']);

/* A case that asks for the check itself must load the file the check lives in. */
$bare = [];
$names = [];
$parts = preg_split('/^        case \'([a-z0-9_]+)\'\s*:/m', $switch, -1, PREG_SPLIT_DELIM_CAPTURE);
for ($i = 1; $i < count($parts); $i += 2) {
    $names[] = $parts[$i];
    if (trim($parts[$i + 1], " \r\n{") === '') { continue; }
    if (str_contains($parts[$i + 1], 'validateCsrfRequest(') && !str_contains($parts[$i + 1], "'auth.php'")) { array_push($bare, ...$names); }
    $names = [];
}
chk('every action that asks for the check loads it', $bare === [], implode(' ', $bare));

/* Confirming out of copyright, the one that did not. */
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7003, 'admin', 'x', 'global_admin', 1)");
$admin = bin2hex(random_bytes(32));
$db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $admin) . "', 7003, NOW() + INTERVAL 1 DAY)");
$r = $send('admin_pd_confirm', ['Authorization: Bearer ' . $admin], false);
chk('confirming with a bearer sign-in reaches the action', $r['status'] === 400 && str_contains($r['raw'], 'No songs'), $r['status'] . ' ' . $r['raw']);
$r = lh_call($ctx, 'alpha', 'admin_pd_confirm', ['body' => []]);
chk('nobody signed in is told so', $r['status'] === 401 && ($r['data']['reason'] ?? '') === 'signed_out', $r['status'] . ' ' . $r['raw']);
$ch = curl_init($ctx['servers']['alpha'] . '/api.php?action=admin_pd_confirm');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{}', CURLOPT_TIMEOUT => 20,
    CURLOPT_COOKIE => 'ihymns_auth=' . $admin, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest']]);
curl_exec($ch);
chk('confirming by cookie asks for an address, as joining does', (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 403);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
