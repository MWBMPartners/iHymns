<?php
/**
 * iHymns - screenshot protection, proved over REAL requests (#2418)
 * ============================================================================
 * ELI5: starts a real copy of the site on a test database and talks to it the way an app would. It checks that:
 *   - a song reply carries `captureProtection`;
 *   - `app_status` says nothing about captures to anyone without an exception (byte-identical to before), tells a
 *     global admin an end time, tells a person with a direct exception an end time, and says "paused" only while an
 *     admin has paused protection on that site;
 *   - an ordinary admin is refused by every exception API action, a global admin is not, and an end date is required.
 *
 * Needs IHYMNS_TEST_DSN (like the other database tests); prints SKIP (NOT RUN) loudly without it.
 * Mutation-proven (rule #34): drop the entitlement check from the set action, or the `captureProtection` assignment from
 * the builder, or the exception lookup from app_status, and these go red.
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

$ctx = lh_boot('ihymns_t2418_capture_requests');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$seed = lh_seed($ctx);
$db = $ctx['db'];
$adminTok  = $seed['token'];     /* user 1: an ordinary admin */
$memberTok = $seed['token2'];    /* user 2: a plain person */
try {
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive) VALUES (30, 'gadmin', 'Global', 'g@example.test', 'h', 'global_admin', 1)");
    $t = apiTokenMint($db, 30, null, 'password');
    $gaTok = (string)(is_array($t) ? ($t['token'] ?? $t['Token'] ?? reset($t)) : $t);
    $tomorrow = gmdate('Y-m-d', time() + 86400);

    echo "1. the song reply and the song page\n";
    $r = lh_call($ctx, 'alpha', 'song_detail', ['query' => '&id=CP-1']);
    ok($r['status'] === 200 && ($r['data']['song']['captureProtection'] ?? null) === ['words' => true, 'music' => true], 'song_detail carries captureProtection (an unconfirmed song is protected, both parts): ' . substr($r['raw'], 0, 120));
    $db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP() WHERE SongId = 'CP-2'");
    $r = lh_call($ctx, 'alpha', 'song_detail', ['query' => '&id=CP-2']);
    ok(($r['data']['song']['captureProtection'] ?? null) === ['words' => false, 'music' => true], 'confirmed words, unconfirmed music: words free, music protected');
    $r = lh_call($ctx, 'alpha', 'offline_songs', ['query' => '&songbook=CP&ids=CP-1,CP-2&as=json', 'bearer' => $memberTok]);
    $flags = [];
    foreach (($r['data']['results'] ?? []) as $row) { $flags[$row['id'] ?? ''] = $row['song']['captureProtection'] ?? null; }
    ok(($flags['CP-1'] ?? null) === ['words' => true, 'music' => true] && ($flags['CP-2'] ?? null) === ['words' => false, 'music' => true], 'the offline batch carries the flag for every song');

    echo "2. app_status\n";
    $r = lh_call($ctx, 'alpha', 'app_status');
    ok($r['status'] === 200 && !array_key_exists('captureAllowedUntil', $r['data']) && !array_key_exists('captureProtectionPaused', $r['data']), 'anonymous: no capture fields at all');
    $r = lh_call($ctx, 'alpha', 'app_status', ['bearer' => $memberTok]);
    ok(!array_key_exists('captureAllowedUntil', $r['data']), 'a plain signed-in person: not allowed, field absent');
    $r = lh_call($ctx, 'alpha', 'app_status', ['bearer' => $adminTok]);
    ok(!array_key_exists('captureAllowedUntil', $r['data']), 'an ordinary admin: not allowed, field absent');
    $r = lh_call($ctx, 'alpha', 'app_status', ['bearer' => $gaTok]);
    $until = (string)($r['data']['captureAllowedUntil'] ?? '');
    $secs = $until !== '' ? strtotime($until) - time() : -1;
    ok($secs > 3 * 86400 - 120 && $secs <= 3 * 86400 + 5, "a global admin is told three days ahead ($until)");
    ok(!array_key_exists('captureGroup', $r['data']) && !array_key_exists('captureReason', $r['data']), 'no group name or reason is ever sent');

    echo "3. the exception API\n";
    $body = ['user_id' => 2, 'site' => 'alpha', 'ends_at' => $tomorrow, 'reason' => 'test'];
    $r = lh_call($ctx, 'alpha', 'admin_capture_exception_set', ['bearer' => $adminTok, 'body' => $body]);
    ok($r['status'] === 403, 'an ordinary admin cannot give an exception (' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_capture_exception_set', ['bearer' => $memberTok, 'body' => $body]);
    ok($r['status'] === 403, 'a plain person cannot (' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_capture_exceptions', ['bearer' => $adminTok]);
    ok($r['status'] === 403, 'an ordinary admin cannot even list them (' . $r['status'] . ')');
    ok((int)$db->query('SELECT COUNT(*) FROM tblCaptureExceptions')->fetch_row()[0] === 0, 'nothing was saved by the refusals');
    $r = lh_call($ctx, 'alpha', 'admin_capture_exception_set', ['bearer' => $gaTok, 'body' => ['user_id' => 2, 'site' => 'alpha']]);
    ok($r['status'] === 400, 'a global admin must give an end date (' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_capture_exception_set', ['bearer' => $gaTok, 'body' => $body]);
    ok($r['status'] === 200 && (int)$db->query('SELECT COUNT(*) FROM tblCaptureExceptions WHERE UserId = 2')->fetch_row()[0] === 1, 'a global admin can give one (' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_capture_exceptions', ['bearer' => $gaTok]);
    ok($r['status'] === 200 && count($r['data']['exceptions'] ?? []) === 1 && ($r['data']['exceptions'][0]['username'] ?? '') === 'other', 'the list shows it');
    $r = lh_call($ctx, 'alpha', 'app_status', ['bearer' => $memberTok]);
    $until2 = (string)($r['data']['captureAllowedUntil'] ?? '');
    ok($until2 !== '' && strpos($until2, $tomorrow) === 0, "the person is now told the end of tomorrow ($until2)");
    $r = lh_call($ctx, 'alpha', 'admin_capture_exception_remove', ['bearer' => $adminTok, 'body' => ['user_id' => 2]]);
    ok($r['status'] === 403, 'an ordinary admin cannot end one either (' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_capture_exception_remove', ['bearer' => $gaTok, 'body' => ['user_id' => 2, 'site' => 'alpha']]);
    ok($r['status'] === 200, 'a global admin can end it (' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'app_status', ['bearer' => $memberTok]);
    ok(!array_key_exists('captureAllowedUntil', $r['data']), 'it stops being sent at once');

    echo "4. the pause\n";
    $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('capture_protection_paused_channels', 'alpha')");
    $r = lh_call($ctx, 'alpha', 'app_status');
    ok(($r['data']['captureProtectionPaused'] ?? null) === true, 'paused on alpha: app_status says so');
    $db->query("UPDATE tblAppSettings SET SettingValue = 'none' WHERE SettingKey = 'capture_protection_paused_channels'");
    $r = lh_call($ctx, 'alpha', 'app_status');
    ok(!array_key_exists('captureProtectionPaused', $r['data']), 'not paused: field absent');

    /* The song-page notice itself is guarded by test-capture-song-flag.php (source level): the seeded songs have no lyric lines, and the notice only shows beside lyrics. */
} finally {
    lh_stop($ctx);
}
echo "capture protection requests: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
