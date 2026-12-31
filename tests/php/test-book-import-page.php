<?php

declare(strict_types=1);

/**
 * iHymns — the "Import a book" page (#1766, step 4)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: opens the real page as different people and checks who gets in, that the menu offers it
 * to exactly those people, that the page passes on the book named in the address safely, that
 * making a songbook is offered only to people who may, and that the script never puts values on
 * the page as HTML.
 *
 * DETAILED: the page is requested from a throw-away server and database. Without
 * IHYMNS_TEST_DSN the request part prints SKIP: NOT RUN; the file checks still run.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-book-import-page.php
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
$page = $read('/manage/book-import.php');
$js = $read('/js/modules/book-import.js') . $read('/js/modules/book-import-state.js');

echo "the files\n";
chk('the page exists', $page !== '');
chk('the screen and its decisions exist', $read('/js/modules/book-import.js') !== '' && $read('/js/modules/book-import-state.js') !== '');
chk('no value is put on the page as HTML', $js !== '' && !preg_match('/\binnerHTML\b|\bouterHTML\b|insertAdjacentHTML|document\.write/', $js));
/* Comments and sentences are removed first: "in another window." is words, not the page. */
chk('the decisions touch no page', !preg_match('/\b(document|window)\s*[.\[]/',
    preg_replace(['~/\*.*?\*/~s', "~'(?:\\\\.|[^'\\\\\n])*'~"], '', $read('/js/modules/book-import-state.js')) ?? ''));
chk('the menu row carries the page\'s own permission', (bool)preg_match("~\\['book-import',\\s*'/manage/book-import',[^\\]]*'import_scanned_books',\\s*'Song Library'~", $read('/manage/includes/admin-links.php')));
chk('there is a help section for it', str_contains($read('/manage/help.php'), '<section id="book-import"'));

$ctx = lh_boot('ihymns_t1766_page');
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
    => lh_page($ctx, 'alpha', '/manage/book-import.php', ['cookie' => $role === null ? null : $tokens[$role], 'query' => $query]);
/* The value of one data- attribute of the page's container. */
$attr = static function (string $html, string $name): ?string {
    if (!preg_match('~id="book-import"[^>]*?\sdata-' . preg_quote($name, '~') . '="([^"]*)"~s', $html, $m)) { return null; }
    return $m[1];
};

echo "\nwho is let in\n";
$r = $get('admin');
chk('an admin opens it', $r['status'] === 200 && str_contains($r['raw'], 'id="book-import"'), (string)$r['status']);
chk('the inbox is set up, so the screen is loaded', str_contains($r['raw'], '/js/modules/book-import.js?v=') && str_contains($r['raw'], 'id="bi-inbox"'));
chk('the menu offers it', str_contains($r['raw'], 'href="/manage/book-import"'));
foreach (['editor', 'user'] as $role) {
    $r = $get($role);
    chk("the {$role} account is refused", $r['status'] === 403 && !str_contains($r['raw'], 'id="book-import"'), (string)$r['status']);
}
$r = $get(null);
chk('nobody signed in gets the page', $r['status'] !== 200 && !str_contains($r['raw'], 'id="book-import"'), (string)$r['status']);

echo "\nthe address\n";
$r = $get('admin', '?source=7');
chk('the book is passed on', $attr($r['raw'], 'source') === '7' && str_contains($r['raw'], 'id="bi-book"') && !str_contains($r['raw'], 'id="bi-find"'));
$r = $get('admin');
chk('no book named shows the finder', $attr($r['raw'], 'source') === '0' && str_contains($r['raw'], 'id="bi-find"'));
$r = $get('admin', '?source=' . rawurlencode('7"><script>alert(1)</script>'));
chk('the address cannot put markup on the page', $attr($r['raw'], 'source') === '0' && !str_contains($r['raw'], '<script>alert(1)'));
$r = $get('admin', '?source[]=7');
chk('a list in the address is ignored', $r['status'] === 200 && $attr($r['raw'], 'source') === '0');

echo "\nmaking a songbook\n";
$r = $get('admin', '?source=7');
chk('someone who may make one is offered it', $attr($r['raw'], 'can-make-book') === '1' && str_contains($r['raw'], 'id="bi-new-make"'));
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('entitlements_overrides', '{\"manage_songbooks\":[\"global_admin\"]}')
            ON DUPLICATE KEY UPDATE SettingValue = VALUES(SettingValue)");
$r = $get('admin', '?source=7');
chk('someone who may not is not offered it', $attr($r['raw'], 'can-make-book') === '0' && !str_contains($r['raw'], 'id="bi-new-make"'));

echo "\n  {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
