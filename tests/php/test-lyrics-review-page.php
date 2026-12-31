<?php

declare(strict_types=1);

/**
 * iHymns — the "Proposed corrections" page (#1766, step 5b)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: opens the real page as different people and checks who gets in, that the menu offers it
 * to exactly those people, that the entry named in the address is passed on safely, and that the
 * script never puts values on the page as HTML.
 *
 * DETAILED: the page is requested from a throw-away server and database. Without
 * IHYMNS_TEST_DSN the request part prints SKIP: NOT RUN; the file checks still run.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-lyrics-review-page.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$read = static fn(string $rel): string => is_file($web . $rel) ? (string)file_get_contents($web . $rel) : '';
$js = $read('/js/modules/lyrics-review.js') . $read('/js/modules/lyrics-review-state.js');

echo "the files\n";
chk('the page and its script exist', $read('/manage/lyrics-review.php') !== '' && $read('/js/modules/lyrics-review.js') !== '');
chk('no value is put on the page as HTML', $js !== '' && !preg_match('/\binnerHTML\b|\bouterHTML\b|insertAdjacentHTML|document\.write/', $js));
chk('the menu row carries the page\'s own permission', (bool)preg_match("~\\['lyrics-review',\\s*'/manage/lyrics-review',[^\\]]*'review_lyrics_queue',\\s*'Song Library'~", $read('/manage/includes/admin-links.php')));
chk('there is a help section for it', str_contains($read('/manage/help.php'), '<section id="lyrics-review"'));

$ctx = lh_boot('ihymns_t1766_lrpage');
if ($ctx === null) {
    echo "  SKIP  no database - the page requests were NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo "\n  {$pass} passed, {$fail} failed\n";
    exit($fail === 0 ? 0 : 1);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
$db = $ctx['db'];

$tokens = [];
foreach ([7001 => 'editor', 7002 => 'user', 7003 => 'admin'] as $uid => $role) {
    $tokens[$role] = bin2hex(random_bytes(32));
    $db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES ({$uid}, '{$role}', 'x', '{$role}', 1)");
    $db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $tokens[$role]) . "', {$uid}, NOW() + INTERVAL 1 DAY)");
}
$get = static fn(?string $role, string $query = ''): array
    => lh_page($ctx, 'alpha', '/manage/lyrics-review.php', ['cookie' => $role === null ? null : $tokens[$role], 'query' => $query]);
$entry = static fn(string $html): ?string => preg_match('~id="lyrics-review" data-entry="([^"]*)"~', $html, $m) === 1 ? $m[1] : null;

echo "\nwho is let in\n";
$r = $get('admin');
chk('an admin opens it', $r['status'] === 200 && $entry($r['raw']) === '0' && str_contains($r['raw'], '/js/modules/lyrics-review.js?v='), (string)$r['status']);
chk('the menu offers it', str_contains($r['raw'], 'href="/manage/lyrics-review"'));
foreach (['editor', 'user'] as $role) {
    $r = $get($role);
    chk("the {$role} account is refused", $r['status'] === 403 && $entry($r['raw']) === null, (string)$r['status']);
}
$r = $get(null);
chk('nobody signed in gets the page', $r['status'] !== 200 && $entry($r['raw']) === null, (string)$r['status']);

echo "\nthe address\n";
chk('the entry is passed on', $entry($get('admin', '?entry=7')['raw']) === '7');
$r = $get('admin', '?entry=' . rawurlencode('7"><script>alert(1)</script>'));
chk('the address cannot put markup on the page', $entry($r['raw']) === '0' && !str_contains($r['raw'], '<script>alert(1)'));

echo "\n  {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
