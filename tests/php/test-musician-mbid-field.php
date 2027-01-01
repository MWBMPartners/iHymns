<?php

declare(strict_types=1);

/**
 * test-musician-mbid-field.php — MusicBrainz artist ID field (#2285)
 * ============================================================================
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * tblMusicians.MusicBrainzArtistMBID existed (#1090 P6) but nothing on
 * /manage/musicians wrote it. This guards the field end to end:
 *   PART A  musicianMbidFromInput() — behavioural: bare id, whole artist-page
 *           address (any language prefix, trailing text), upper case, blank
 *           (= clear), and junk (= rejected).
 *   PART B  source scan of manage/musicians.php — the form field exists, BOTH
 *           the create and the update branch validate it, check for a clash
 *           and save it, and the list payload carries it into the drawer
 *           (rule #33: a field only counts if something serves it).
 *
 * Usage:  php tests/php/test-musician-mbid-field.php
 */

require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/musician_helpers.php';

$failures = [];
$id = '757ea68b-15a5-4a52-9dfe-9bf1a476b0da';

$cases = [
    [$id,                                                        $id],
    ['  ' . strtoupper($id) . '  ',                              $id],
    ["https://musicbrainz.org/artist/{$id}",                     $id],
    ["http://musicbrainz.org/artist/{$id}/relationships",        $id],
    ["https://musicbrainz.org/de/artist/{$id}",                  $id],
    ['',                                                         ''],
    ['   ',                                                      ''],
    ['not-an-id',                                                null],
    ['757ea68b-15a5-4a52-9dfe',                                  null],
    ["https://musicbrainz.org/release/{$id}",                    null],   /* a release, not an artist */
    ["https://example.com/artist/{$id}",                         null],
];
foreach ($cases as [$in, $want]) {
    $got = musicianMbidFromInput($in);
    if ($got !== $want) {
        $failures[] = 'musicianMbidFromInput(' . var_export($in, true) . ') = ' . var_export($got, true) . ', wanted ' . var_export($want, true);
    }
}

$src = (string)file_get_contents(dirname(__DIR__, 2) . '/appWeb/public_html/manage/musicians.php');
$must = [
    'name="musicbrainz_mbid"'                                   => 1,   /* the form field */
    "musicianMbidFromInput((string)(\$_POST['musicbrainz_mbid']" => 1,   /* create; update is checked in the shared core below */
    'musicianMbidClashName($db, $mbid,'                          => 1,   /* create */
    'musicianSaveMbid($db,'                                      => 1,   /* create */
    "['musicbrainz_mbid'] = \$r['MusicBrainzArtistMBID']"        => 1,   /* list read → payload */
    "'musicbrainz_mbid' => \$p['musicbrainz_mbid']"              => 1,   /* payload → drawer */
    "person.musicbrainz_mbid"                                    => 1,   /* drawer pre-fill */
];
foreach ($must as $needle => $times) {
    $n = substr_count($src, $needle);
    if ($n !== $times) { $failures[] = "manage/musicians.php: expected {$times} of «{$needle}», found {$n}"; }
}

/* The update goes through includes/musician_update.php: it must validate, check and save too. */
$core = (string)file_get_contents(dirname(__DIR__, 2) . '/appWeb/public_html/includes/musician_update.php');
foreach (['musicianMbidFromInput(', 'musicianMbidClashName($db, $mbid, $id)', "\$changes['MusicBrainzArtistMBID']"] as $needle) {
    if (!str_contains($core, $needle)) { $failures[] = "includes/musician_update.php: missing «{$needle}»"; }
}
if (!str_contains($src, 'musicianUpdateFromInput($db, $id, $_POST)')) { $failures[] = 'manage/musicians.php: the update does not use the shared core'; }

if ($failures) {
    fwrite(STDERR, "FAIL: MusicBrainz artist ID field (#2285):\n\n");
    foreach ($failures as $f) { fwrite(STDERR, "  - {$f}\n"); }
    exit(1);
}
echo 'PASS: MusicBrainz artist ID field — ' . count($cases) . " parsing cases and the wiring checks passed (source scan; no database used).\n";
exit(0);
