<?php
/**
 * iHymns - a song whose words are locked offers no "Show translation" button (#2439)
 *
 * ELI5: when the words are behind the lock there is nothing to translate, so the button must not be there.
 * Real song page over real HTTP on a throw-away database. Needs IHYMNS_TEST_DSN; prints SKIP without it.
 *
 * USAGE: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-song-locked-no-translation.php
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

$ctx = lh_boot('ihymns_t_locked_tr');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
try {
    lh_seed($ctx);
    $db = $ctx['db'];
    require_once $ctx['repo'] . '/appWeb/public_html/includes/lyric_lines_sync.php';
    lyricLinesWriteComponents($db, 'CP-1', [['type' => 'verse', 'number' => 1, 'lines' => ['locked words']]]);
    [$lid, $lyid] = $db->query("SELECT ll.Id, ll.LyricsId FROM tblLyricLines ll JOIN tblLyrics l ON l.Id = ll.LyricsId WHERE l.SongId = 'CP-1'")->fetch_row();
    $db->query("INSERT INTO tblLyricLineTranslations (LineId, LyricsId, TargetLanguage, Text) VALUES ($lid, $lyid, 'fr', 'paroles')");
    $page = fn() => lh_page($ctx, 'production', '/api', ['query' => '?page=song&id=CP-1'])['raw'];

    $open = $page();
    ok(str_contains($open, 'locked words') && str_contains($open, 'btn-toggle-line-translations'), 'unlocked: the words and the button are there');

    foreach ([['content_gating_enabled', '1'], ['content_gating_channels', 'production']] as [$k, $v]) {
        $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('$k', '$v') ON DUPLICATE KEY UPDATE SettingValue = '$v'");
    }
    $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 0, CanViewLyrics = 0 WHERE Name = 'public'");
    $locked = $page();
    ok(str_contains($locked, 'page-song') && !str_contains($locked, 'locked words'), 'locked: the song page shows, without the words');
    ok(!str_contains($locked, 'btn-toggle-line-translations'), 'locked: no "Show translation" button');
    ok(!str_contains($locked, 'data-has-line-translations'), 'locked: the page does not claim to have translations');
    ok(!str_contains($locked, 'paroles'), 'locked: no translated words in the page');
} finally {
    lh_stop($ctx);
}
echo "song locked, no translation button: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
