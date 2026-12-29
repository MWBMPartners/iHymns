<?php

declare(strict_types=1);

/**
 * test-song-page-locked-controls.php — a locked song offers no button that would do nothing
 * ============================================================================
 *
 * ELI5: when a song's words are locked, the page has no words or chords, so Chords, Columns, Present and
 * Practice must not be there. Real requests to the song page fragment.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-song-page-locked-controls.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP and exits 0: NOT RUN.
 *
 * Mutation-proven: the chord loop reading locked words; the Present and Practice guards removed. Each went red.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

$ctx = lh_boot('ihymns_t_locked_controls');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
try {
    lh_seed($ctx);
    $db = $ctx['db'];
    require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/lyric_lines_sync.php';
    lyricLinesWriteComponents($db, 'CP-2', [['type' => 'verse', 'number' => 1, 'lines' => ['Words of the song'], 'chords' => ['G D Em']]]);
    $setting = static function (string $key, string $value) use ($db): void {
        $st = $db->prepare('INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES (?, ?) ON DUPLICATE KEY UPDATE SettingValue = VALUES(SettingValue)');
        $st->bind_param('ss', $key, $value); $st->execute(); $st->close();
    };
    $buttons = ['btn-toggle-chords', 'btn-chord-columns', 'btn-present', 'btn-practice-mode'];
    $page = static fn(): string => lh_page($ctx, 'production', '/api.php?page=song&id=CP-2')['raw'];
    $setting('pd_scope_channels', 'none');

    $setting('content_gating_channels', 'none');
    $html = $page();
    foreach ($buttons as $b) { ok(str_contains($html, "id=\"$b\""), "unlocked song has $b"); }

    $setting('content_gating_channels', 'production');
    $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 0 WHERE Name = 'public'");
    $html = $page();
    ok(!str_contains($html, 'Words of the song'), 'the song is locked (the check below is not empty)');
    foreach ($buttons as $b) { ok(!str_contains($html, "id=\"$b\""), "locked song has no $b"); }
    ok(str_contains($html, 'btn-add-to-setlist'), 'other buttons stay');
} finally {
    lh_stop($ctx);
}
echo "locked song controls: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
