<?php

declare(strict_types=1);

/**
 * iHymns — the song editor refuses an empty title (#1601, D-173)
 *
 * ELI5: the old editor would not save a song with no title. The new one saved it, leaving a
 * nameless song in every list. Now the server says no (422) and the message shows by the box.
 *
 * Real api2.php and database when IHYMNS_TEST_DSN is set (otherwise that part is NOT RUN);
 * the screen part reads metadata-tab.js and always runs.
 *
 *   php tests/php/test-editor-empty-title.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$pass = 0; $fail = 0;
function ok(string $label, bool $cond): void { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label}\n"; } }

$js = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($web . '/manage/editor/v2/metadata-tab.js'));
ok('a refused title is shown beside the box, chosen by the 422 status', (bool)preg_match("/field === 'title' && e\.status === 422\)\s*showTitleRefusal\(e\.message\)/", $js));
ok('the message is tied to the box for screen readers', str_contains($js, "setAttribute('aria-describedby', 'meta-title-error')") && str_contains($js, "classList.add('is-invalid')"));
ok('typing again clears it', (bool)preg_match("/field === 'title'\)\s*showTitleRefusal\(''\)/", $js));

$ctx = lh_boot('ihymns_t1601_title');
if ($ctx === null) {
    echo "  SKIP  no database - the request tests are NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
} else {
    $db = $ctx['db'];
    register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
    $token = bin2hex(random_bytes(32));
    $db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'ed', 'x', 'global_admin', 1)");
    $db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $token) . "', 7001, NOW() + INTERVAL 1 DAY)");
    $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test book', 1, 0)");
    $db->query("INSERT INTO tblSongs (SongId, Title, SongbookAbbr, Language) VALUES ('TST-1', 'A title', 'TST', 'en')");
    $send = static function (string $value) use ($ctx, $token): int {
        $ch = curl_init($ctx['servers']['alpha'] . '/manage/editor/api2.php?action=metadata_field_update');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_POSTFIELDS => json_encode(['songId' => 'TST-1', 'field' => 'title', 'value' => $value]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
        curl_exec($ch);
        return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    };
    $title = static fn(): string => (string)$db->query("SELECT Title FROM tblSongs WHERE SongId = 'TST-1'")->fetch_row()[0];
    ok('an empty title is refused with 422', $send('') === 422);
    ok('...and so is one of only spaces', $send('   ') === 422);
    ok('...and the title is unchanged', $title() === 'A title');
    ok('a real title still saves', $send('Another Title') === 200 && $title() === 'Another Title');
}
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
