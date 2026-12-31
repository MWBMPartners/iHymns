<?php

declare(strict_types=1);

/**
 * iHymns — the Linked songs page (#2441, plan step 12b)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: opens the real page as different people and checks who gets in, that the menu offers it
 * to exactly those people, that the page passes on the song named in the address safely, that
 * copying is marked as not available without the bulk edit permission, and that the script never
 * puts values on the page as HTML.
 *
 * DETAILED: the page is requested from a throw-away server and database. Without
 * IHYMNS_TEST_DSN the request part prints SKIP: NOT RUN; the file checks still run.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-linked-songs-page.php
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
$page = $read('/manage/linked-songs.php');
$js = $read('/js/modules/linked-songs.js') . $read('/js/modules/linked-songs-state.js');

echo "the files\n";
chk('the page exists', $page !== '');
chk('the screen and its decisions exist', $read('/js/modules/linked-songs.js') !== '' && $read('/js/modules/linked-songs-state.js') !== '');
chk('no value is put on the page as HTML', $js !== '' && !preg_match('/\binnerHTML\b|\bouterHTML\b|insertAdjacentHTML|document\.write/', $js));
chk('the decisions touch no page', !preg_match('/\b(document|window)\s*[.\[]/', preg_replace('~/\*.*?\*/~s', '', $read('/js/modules/linked-songs-state.js')) ?? ''));
chk('the menu row carries the page\'s own permission', (bool)preg_match("~\\['linked-songs',\\s*'/manage/linked-songs',[^\\]]*'edit_songs',\\s*'Songs'~", $read('/manage/includes/admin-links.php')));
chk('there is a help section for it', str_contains($read('/manage/help.php'), '<section id="linked-songs"'));

$ctx = lh_boot('ihymns_t2441_page');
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
    => lh_page($ctx, 'alpha', '/manage/linked-songs.php', ['cookie' => $role === null ? null : $tokens[$role], 'query' => $query]);
/* The value of one data- attribute of the page's container. */
$attr = static function (string $html, string $name): ?string {
    if (!preg_match('~id="linked-songs"[^>]*?\sdata-' . preg_quote($name, '~') . '="([^"]*)"~s', $html, $m)) { return null; }
    return $m[1];
};

echo "\nwho is let in\n";
$r = $get('editor');
chk('an editor opens it', $r['status'] === 200 && str_contains($r['raw'], 'id="linked-songs"'), (string)$r['status']);
$r = $get('user');
chk('an ordinary user is refused', $r['status'] === 403 && !str_contains($r['raw'], 'id="linked-songs"'), (string)$r['status']);
$r = $get(null);
chk('nobody signed in gets the page', $r['status'] !== 200 && !str_contains($r['raw'], 'id="linked-songs"'), (string)$r['status']);

echo "\nthe address\n";
$r = $get('editor', '?song=AA-1&source=BB-1');
chk('song is passed on', $attr($r['raw'], 'song') === 'AA-1');
chk('source is passed on', $attr($r['raw'], 'source') === 'BB-1');
$r = $get('editor');
chk('no song named is empty', $attr($r['raw'], 'song') === '' && $attr($r['raw'], 'source') === '');
$r = $get('editor', '?song=' . rawurlencode('"><script>alert(1)</script>'));
chk('the address cannot put markup on the page', !str_contains($r['raw'], '<script>alert(1)'));
$r = $get('editor', '?song[]=AA-1');
chk('a list in the address is ignored', $r['status'] === 200 && $attr($r['raw'], 'song') === '');

echo "\nconfirming out of copyright\n";
$r = $get('admin');
chk('someone who may confirm is offered it', $attr($r['raw'], 'can-confirm') === '1', (string)$attr($r['raw'], 'can-confirm'));
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('entitlements_overrides', '{\"confirm_public_domain\":[\"global_admin\"]}')
            ON DUPLICATE KEY UPDATE SettingValue = VALUES(SettingValue)");
$r = $get('admin');
chk('without the permission it is not', $attr($r['raw'], 'can-confirm') === '0', (string)$attr($r['raw'], 'can-confirm'));

echo "\ncopying\n";
$r = $get('editor');
chk('with the bulk edit permission', $attr($r['raw'], 'can-copy') === '1' && !str_contains($r['raw'], 'needs the bulk edit permission'));
chk('the database link is not offered to someone who cannot use it', $attr($r['raw'], 'can-setup') === '0');
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('entitlements_overrides', '{\"bulk_edit_songs\":[\"admin\",\"global_admin\"]}')
            ON DUPLICATE KEY UPDATE SettingValue = VALUES(SettingValue)");
$r = $get('editor');
chk('without it, compare only', $attr($r['raw'], 'can-copy') === '0'
    && str_contains($r['raw'], 'You can compare these songs. Copying details needs the bulk edit permission.'));

echo "\n  {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
