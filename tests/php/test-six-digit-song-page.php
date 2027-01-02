<?php

declare(strict_types=1);

/**
 * iHymns — a song with a six-digit ID opens from its link (#2598, #2601)
 *
 * Copyright (c) 2026-2027 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: take the link /song/MISC-000005, turn it into a request the way the
 * website's own router does, ask a real server, and check the right song comes
 * back (not MISC-0005, and not "not found").
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-six-digit-song-page.php
 *
 * Without IHYMNS_TEST_DSN (or without node) this prints SKIP and exits 0: NOT RUN.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

/* The router's own function, read out of router.js, says which ID the page asks for. */
$router = (string)file_get_contents(dirname(__DIR__, 2) . '/appWeb/public_html/js/modules/router.js');
if (preg_match('/^ {4}normalizeSongId\(id\) \{\n(.*?)\n {4}\}\n/ms', $router, $m) !== 1) {
    ok(false, 'normalizeSongId() found in router.js');
    exit(1);
}
$script = 'const f = new Function("id", ' . json_encode($m[1]) . '); console.log(f(process.argv[1]));';
$asked = static function (string $linkId) use ($script): string {
    $out = [];
    exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg($linkId) . ' 2>/dev/null', $out, $code);
    return $code === 0 ? trim((string)($out[0] ?? '')) : '';
};
if ($asked('MP-1') === '') { echo "SKIP (NOT RUN): node is not available.\n"; exit(0); }

$ctx = lh_boot('ihymns_t_six_digit');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
try {
    lh_seed($ctx);
    $db = $ctx['db'];
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr) VALUES
        ('MISC-000005', NULL, 'Six Digit Song', 'Misc'), ('MISC-0005', 5, 'Number Five Song', 'Misc')");
    $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('pd_scope_channels', 'none')
        ON DUPLICATE KEY UPDATE SettingValue = 'none'");

    foreach (['MISC-000005' => 'Six Digit Song', 'misc-000005' => 'Six Digit Song', 'MISC-0005' => 'Number Five Song'] as $link => $title) {
        $html = lh_page($ctx, 'production', '/api.php?page=song&id=' . rawurlencode($asked($link)))['raw'];
        ok(str_contains($html, $title), "/song/$link opens \"$title\"");
        ok(str_contains($html, 'data-song-id="' . strtoupper($link) . '"'), "/song/$link is that song's own page");
    }
} finally {
    lh_stop($ctx);
}
echo "six-digit song page: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
