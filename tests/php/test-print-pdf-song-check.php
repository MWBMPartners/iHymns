<?php

declare(strict_types=1);

/**
 * test-print-pdf-song-check.php - the PDF maker checks the songs it is asked to print (#2439)
 *
 * ELI5: starts a small web server on this computer and asks manage/print-pdf.php for PDFs the way the site does,
 * once with the export rule switched on and once as the release stands now.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-print-pdf-song-check.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP and exits 0: NOT RUN. Where the PDF engine is missing, "allowed"
 * answers 503 instead of 200, and the usage-record check is NOT RUN.
 *
 * Mutation-proven: the whole check removed; a refusal sent on anyway; the preview permission removed; the usage
 * record keyed on the id the page sent. Each went red.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

/** One POST to the PDF maker. */
function pdfCall(array $ctx, ?string $bearer, array $songIds, string $mode = 'song', array $extra = []): array
{
    $docs = array_map(static fn($id): array => ['bodyHtml' => '<p>words</p>', 'meta' => $id === null ? [] : ['songId' => $id, 'title' => 'T']], $songIds);
    /* A browser names its own site in Origin; the CSRF check wants that. */
    $headers = ['X-Requested-With: XMLHttpRequest', 'Content-Type: application/json', 'Origin: ' . $ctx['servers']['production'], 'X-Test-Remote-Addr: 10.0.0.1'];
    if ($bearer !== null) { $headers[] = 'Authorization: Bearer ' . $bearer; }
    $ch = curl_init($ctx['servers']['production'] . '/manage/print-pdf.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_POSTFIELDS => json_encode(['mode' => $mode, 'documents' => $docs] + $extra), CURLOPT_HTTPHEADER => $headers]);
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $data = json_decode($raw, true);
    return ['status' => $status, 'data' => is_array($data) ? $data : [], 'raw' => $raw];
}

foreach (['1', '0'] as $released) {
    putenv('LH_EXPORT_RULE=' . $released);
    $ctx = lh_boot('ihymns_t2439_pdfcheck_' . $released);
    if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
    try {
        $seed = lh_seed($ctx);
        $db = $ctx['db'];
        $admin = $seed['token'];    /* user 1: admin */
        $member = $seed['token2'];  /* user 2: ordinary account, free level */
        $db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP() WHERE SongId = 'CP-1'");
        $db->query("UPDATE tblSongs SET PublicId = 'abc123def456', Ccli = '7654321' WHERE SongId = 'CP-2'");
        $allowed = static fn(array $r): bool => $r['status'] === 200 ? str_contains($r['raw'], '%PDF-') /* a developer's PHP may print vendored-library notices first */ : ($r['status'] === 503);
        $refused = static fn(array $r): array => array_column($r['data']['leftOut']['songs'] ?? [], 'reason', 'id');

        if ($released === '1') {
            echo "with the export rule on\n";
            $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 0 WHERE Name = 'free'");
            $r = pdfCall($ctx, $member, ['CP-1', 'CP-2'], 'batch');
            ok($r['status'] === 403 && ($r['data']['reason'] ?? '') === 'songs_not_allowed' && $refused($r) === ['CP-2' => 'not_licensed'],
                'a level that may not view copyrighted songs: the whole PDF refused, the song named: ' . substr($r['raw'], 0, 200));
            ok($allowed(pdfCall($ctx, $member, ['CP-1'])), 'the same person: a public-domain song is made');
            ok($allowed(pdfCall($ctx, $admin, ['CP-1', 'CP-2'], 'batch')), 'an admin: made');
            continue;
        }

        echo "as released today (the rule not yet in force)\n";
        ok(pdfCall($ctx, null, ['CP-1'])['status'] === 401, 'signed out: refused');
        ok($allowed(pdfCall($ctx, $member, ['CP-2'])), 'a named song is made');
        ok($allowed(pdfCall($ctx, $member, ['CP-1', 'CP-2', 'CP-1'], 'batch')), 'a set list is made, repeats and all');
        foreach (['no song id' => [null], 'an unknown song' => ['NOPE-9'], 'an id that is not text' => [['x']]] as $what => $ids) {
            $r = pdfCall($ctx, $member, $ids);
            ok($r['status'] === 403 && ($r['data']['reason'] ?? '') === 'songs_not_allowed' && ($r['data']['leftOut']['count'] ?? null) === 1,
                "$what: refused: " . substr($r['raw'], 0, 200));
        }
        $r = pdfCall($ctx, $member, ['CP-1', 'NOPE-9'], 'batch');
        ok($r['status'] === 403 && $refused($r) === ['NOPE-9' => 'not_available'], 'one bad song refuses the whole set list, and only it is named');

        $r = pdfCall($ctx, $member, ['SAMPLE'], 'preview');
        ok($r['status'] === 403 && ($r['data']['reason'] ?? '') === 'preview_not_allowed', 'preview by an ordinary account: refused: ' . substr($r['raw'], 0, 200));
        ok($allowed(pdfCall($ctx, $admin, ['SAMPLE'], 'preview')), 'preview by a template editor: made');

        /* The page sends a song's public id. The usage record must still find the song. */
        $db->query("UPDATE tblUsers SET CcliNumber = '1122334', EmailVerified = 1 WHERE Id = 2");
        $r = pdfCall($ctx, $member, ['abc123def456'], 'song', ['copies' => 3]);
        ok($allowed($r), 'a public id is accepted: ' . substr($r['raw'], 0, 200));
        if ($r['status'] === 200) {
            $row = $db->query('SELECT SongId FROM tblSongUsageEvents WHERE UserId = 2')->fetch_assoc();
            ok(($row['SongId'] ?? null) === 'CP-2', 'the copies are recorded against the song itself: ' . json_encode($row));
        } else {
            echo "  NOT RUN  usage record (no PDF engine here)\n";
        }
    } finally {
        lh_stop($ctx);
    }
}
echo "print-pdf song check: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
