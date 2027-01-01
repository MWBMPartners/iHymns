<?php

declare(strict_types=1);

/**
 * tests/php/test-admin-refused-save-keeps-typing.php — a refused save keeps what was typed (#2579)
 *
 * Copyright (c) 2027 MWBM Partners Ltd.
 *
 * ELI5: when the server says no, the page it sends back carries what you typed,
 * so the script can put it back. Nothing secret goes back, and nothing typed can
 * break out of the page.
 *
 * Detail: posts refused saves to the real Organisations, Collections and Licence
 * Types pages against a throw-away database. The putting-back itself is tested in
 * tests/test-admin-forms-keep-typing.js. Without IHYMNS_TEST_DSN nothing is checked.
 *
 * USAGE: php tests/php/test-admin-refused-save-keeps-typing.php
 */

require __DIR__ . '/lib/live_http_harness.php';

$passed = 0; $failed = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  \xE2\x9C\x85 {$label}\n"; }
    else { $failed++; echo "  \xE2\x9D\x8C {$label}" . ($detail === '' ? '' : " - {$detail}") . "\n"; }
}

$ctx = lh_boot('ihymns_t2579_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - the refused-save checks did NOT run. Set IHYMNS_TEST_DSN.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
$db    = $ctx['db'];
$token = lh_seed($ctx)['token'];
$db->query("UPDATE `tblUsers` SET `Role` = 'global_admin' WHERE `Id` = 1");
$db->query("INSERT INTO `tblOrganisations` (`Id`, `Name`, `Slug`) VALUES (2, 'Taken', 'taken')");

/** The block the page prints, or null. */
$block = static function (string $html): ?array {
    if (!preg_match('~<script type="application/json" id="ihymns-form-refill">(.*?)</script>~s', $html, $m)) { return null; }
    $data = json_decode($m[1], true);
    return is_array($data) ? $data + ['raw' => $m[1]] : null;
};
$value = static function (?array $data, string $name): array {
    return array_values(array_map(static fn(array $f): string => $f[1],
        array_filter($data['fields'] ?? [], static fn(array $f): bool => $f[0] === $name)));
};
$post = static fn(string $path, array $fields, string $query = '') => lh_page($ctx, 'alpha', $path,
    ['cookie' => $token, 'post' => $fields + ['csrf_token' => 'x'], 'query' => $query]);

$typed = 'A "quoted" </script><b>name</b>';
$res = $post('/manage/organisations.php', ['action' => 'update', 'id' => 1, 'name' => $typed, 'slug' => 'taken',
    'description' => 'Typed words', 'additional_licences' => ['ccli'], 'api_token' => 'SECRET-1', 'password' => 'SECRET-2'], '?edit=1');
$d = $block($res['raw']);
ok('organisations: the refusal carries the typed values', $d !== null && $value($d, 'name') === [$typed]
    && $value($d, 'description') === ['Typed words'] && $value($d, 'additional_licences[]') === ['ccli'], 'status ' . $res['status']);
ok('with the message', ($d['error'] ?? '') === 'That slug is already in use.', (string)($d['error'] ?? ''));
ok('typed text cannot end the script element', $d !== null && !str_contains($d['raw'], '<') && !str_contains($res['raw'], '</script><b>name'));
ok('no password, token or CSRF token is sent back', $d !== null && !str_contains($d['raw'], 'SECRET') && !str_contains($d['raw'], 'csrf'));
ok('the module that puts it back is loaded', str_contains($res['raw'], '/js/modules/form-refill.js?v='));

$res = $post('/manage/organisations.php', ['action' => 'update', 'id' => 1, 'name' => 'Test Church', 'slug' => 'test-church'], '?edit=1');
ok('a save that works sends nothing back', $block($res['raw']) === null);

$res = $post('/manage/catalogues.php', ['action' => 'update', 'id' => 999, 'title' => '', 'description' => 'Kept collection words']);
$d = $block($res['raw']);
ok('collections: a refusal carries the typed values', $d !== null && $value($d, 'description') === ['Kept collection words'], 'status ' . $res['status']);

$res = $post('/manage/access.php', ['action' => 'create', 'key' => 'ccli', 'label' => 'Typed licence', 'covers' => ['lyrics_display']],
    '?tab=who&view=licences');
$d = $block($res['raw']);
ok('licence types (inside Access): a refusal carries the typed values', $d !== null && $value($d, 'label') === ['Typed licence']
    && $value($d, 'covers[]') === ['lyrics_display'], 'status ' . $res['status']);

$res = lh_page($ctx, 'alpha', '/manage/organisations.php', ['cookie' => $token]);
ok('an ordinary visit has no block', $res['status'] === 200 && $block($res['raw']) === null);

echo "\n" . ($failed === 0 ? 'PASS' : 'FAIL') . ": {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
