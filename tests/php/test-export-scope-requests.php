<?php

declare(strict_types=1);

/**
 * test-export-scope-requests.php - song_export and songbook_export over real requests (#2439)
 *
 * ELI5: starts a small web server on this computer and asks api.php for songs the way the site will.
 * One run with the export rule switched on (as it will be once released), one as the release stands now.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-export-scope-requests.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP and exits 0: NOT RUN.
 *
 * Mutation-proven: song_export without the core; songbook_export without the core; a GET allowed; the 50 limit
 * removed; the reply left cacheable; a moved song not followed. Each went red.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

foreach (['1', '0'] as $released) {
    putenv('LH_EXPORT_RULE=' . $released);
    $ctx = lh_boot('ihymns_t2439_requests_' . $released);
    if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
    try {
        $seed = lh_seed($ctx);
        $db = $ctx['db'];
        $admin = $seed['token'];    /* user 1: admin */
        $member = $seed['token2'];  /* user 2: ordinary account, free level */
        $db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP() WHERE SongId = 'CP-1'");
        $db->query("UPDATE tblSongs SET TuneName = 'TUNE', HasAudio = 1 WHERE SongId = 'CP-1'");
        $ids = static fn(array $r): array => array_column($r['data']['songs'] ?? [], 'id');
        $left = static fn(array $r): array => array_column($r['data']['leftOut']['songs'] ?? [], 'reason', 'id');
        $export = static fn(array $body, array $o = []): array => lh_call($ctx, 'production', 'song_export', $o + ['body' => $body]);

        if ($released === '1') {
            echo "with the export rule on\n";
            $r = $export(['ids' => ['CP-2', 'CP-1', 'NOPE-9', 'CP-1']]);
            ok($r['status'] === 200 && $ids($r) === ['CP-1', 'CP-1'], 'signed out: only the public-domain song, repeats kept: ' . substr($r['raw'], 0, 200));
            ok($left($r) === ['CP-2' => 'not_licensed', 'NOPE-9' => 'not_available'], 'the others are named with a reason: ' . json_encode($left($r)));
            ok(($r['data']['songs'][0]['tuneName'] ?? null) === '' && ($r['data']['songs'][0]['hasAudio'] ?? null) === false, 'words confirmed only: no tune, no files');
            ok(($r['data']['songs'][0]['captureProtection'] ?? null) !== null, 'the screenshot flag travels with the song');
            $cc = strtolower((string)($r['headers']['cache-control'] ?? ''));
            ok(str_contains($cc, 'private') && str_contains($cc, 'no-store'), "private and not stored ($cc)");
            $r = $export(['ids' => ['CP-2', 'CP-1']], ['bearer' => $member]);
            ok($ids($r) === ['CP-2', 'CP-1'] && $left($r) === [], 'an account whose level may view: everything, in the order asked');
            ok($ids($export(['ids' => ['CP-2']], ['bearer' => $admin])) === ['CP-2'], 'an admin: everything');
            $db->query("INSERT INTO tblSongRedirects (OldSongId, NewSongId) VALUES ('CP-9', 'CP-2')");
            $r = $export(['ids' => ['CP-9']], ['bearer' => $member]);
            ok($ids($r) === ['CP-2'] && ($r['data']['songs'][0]['redirectedFrom'] ?? null) === 'CP-9', 'a moved song is followed: ' . substr($r['raw'], 0, 200));
            $r = $export(['ids' => ['CP-9']]);
            ok($left($r) === ['CP-9' => 'not_licensed'], 'a moved song left out is reported under the id asked for: ' . json_encode($left($r)));
            $r = lh_call($ctx, 'production', 'songbook_export', ['query' => '&abbr=CP']);
            ok($r['status'] === 200 && $ids($r) === ['CP-1'] && ($r['data']['leftOut']['count'] ?? null) === 2, 'songbook_export, signed out: one song, two left out: ' . substr($r['raw'], 0, 200));
            $r = lh_call($ctx, 'production', 'songbook_export', ['query' => '&abbr=CP', 'bearer' => $member]);
            ok(count($ids($r)) === 3, 'songbook_export, signed in: all three');

            ok($export(['ids' => []])['status'] === 400 && $export(['ids' => 'CP-1'])['status'] === 400 && $export(['ids' => [5]])['status'] === 400, 'bad ids are refused');
            ok($export(['ids' => array_fill(0, 51, 'CP-1')])['status'] === 400 && $export(['ids' => array_fill(0, 50, 'CP-1')])['status'] === 200, '50 ids at most');
            ok(lh_call($ctx, 'production', 'song_export', ['query' => '&ids=CP-1'])['status'] === 405, 'GET is refused');
        } else {
            echo "as released today (the rule not yet in force)\n";
            $r = lh_call($ctx, 'production', 'songbook_export', ['query' => '&abbr=CP']);
            ok(count($ids($r)) === 3 && ($r['data']['leftOut']['count'] ?? null) === 0, 'songbook_export still holds every song for a signed-out visitor');
            ok($ids($export(['ids' => ['CP-2']])) === ['CP-2'], 'song_export likewise');
        }
    } finally {
        lh_stop($ctx);
    }
}
echo "export scope requests: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
