<?php

declare(strict_types=1);

/**
 * The server's export reads carry every credit (#2296): song_export (public song, set list),
 * songbook_export (public songbook) and the editor's songbook pages, against a real database.
 * The list is EXPORT_CREDIT_FIELDS in propresenter-export.js.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-pp7-credit-fields.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP and exits 0: NOT RUN.
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

$js = (string)file_get_contents(dirname(__DIR__, 2) . '/appWeb/public_html/manage/editor/propresenter-export.js');
preg_match('/var EXPORT_CREDIT_FIELDS = \[(.*?)\];/s', $js, $m);
preg_match_all("/'(\w+)'/", $m[1] ?? '', $f);
$fields = $f[1];
ok(count($fields) >= 15, 'EXPORT_CREDIT_FIELDS was read (' . count($fields) . ')');

putenv('LH_EXPORT_RULE=0');
$ctx = lh_boot('ihymns_t2296_credits');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
try {
    $tokens = lh_seed($ctx);
    $db = $ctx['db'];
    $db->query("INSERT INTO `tblPublishers` (`Id`, `Name`, `Slug`) VALUES (901, 'Zed Press', 'zed-press'), (902, 'Quill House', 'quill-house')");
    $db->query("INSERT INTO `tblSongCopyrightHolders` (`SongId`, `PublisherId`, `SortOrder`) VALUES ('CP-1', 902, 0), ('CP-1', 901, 1)");
    $db->query("INSERT INTO `tblTunes` (`Id`, `Name`, `Slug`, `MeterCode`) VALUES (701, 'ZED TUNE', 'zed-tune', '87.87')");
    $db->query("UPDATE `tblSongs` SET `TuneId` = 701, `TuneName` = 'ZED TUNE' WHERE `SongId` = 'CP-1'");
    $db->query("INSERT INTO `tblSongKeys` (`SongId`, `OriginalKey`) VALUES ('CP-1', 'G')");
    $db->query("INSERT INTO `tblSongTranslators` (`SongId`, `Name`) VALUES ('CP-1', 'Tam Five')");

    $db->query("INSERT INTO `tblSongs` (`SongId`, `SongbookAbbr`, `Number`, `Title`) VALUES ('CP-350', 'CP', 350, 'Far Song')");
    /* #2486: every detail a ProPresenter Album tag can read. */
    $db->query("UPDATE `tblSongbooks` SET `DisplayAbbr` = 'C_P', `Publisher` = 'Zed Press', `PublicationYear` = '1986-2003' WHERE `Abbreviation` = 'CP'");
    $db->query("UPDATE `tblSongs` SET `Subtitle` = 'A second name', `FirstPublishedYear` = 1901, `CopyrightYears` = '1999',"
        . " `CopyrightHolder` = 'Quill House', `Ccli` = '12345' WHERE `SongId` = 'CP-1'");

    $check = static function (array $song, string $route) use ($fields): void {
        $missing = array_values(array_filter($fields, static fn(string $k): bool => !array_key_exists($k, $song)));
        ok($missing === [], "{$route} carries every credit field" . ($missing ? ': missing ' . implode(', ', $missing) : ''));
        ok(($song['copyrightHolders'] ?? null) === ['Quill House', 'Zed Press'], "{$route}: every holder, in order");
        ok(($song['songKey'] ?? null) === 'G', "{$route}: the written key");
        ok(($song['tuneMeter'] ?? null) === '87.87', "{$route}: the tune's metre");
        ok(($song['translators'] ?? null) === ['Tam Five'], "{$route}: translators");
    };
    $byId = static function (array $r): array {
        foreach ($r['data']['songs'] ?? [] as $s) { if (($s['id'] ?? '') === 'CP-1') { return $s; } }
        return [];
    };
    $check($byId(lh_call($ctx, 'production', 'song_export', ['body' => ['ids' => ['CP-1']]])), 'song_export');
    $check($byId(lh_call($ctx, 'production', 'songbook_export', ['query' => '&abbr=CP'])), 'songbook_export');

    /* The songbook's highest number goes with the song, so every route pads the file name alike. */
    foreach ([
        'song_data'       => lh_call($ctx, 'production', 'song_data', ['query' => '&id=CP-1'])['data']['song'] ?? [],
        'song_export'     => $byId(lh_call($ctx, 'production', 'song_export', ['body' => ['ids' => ['CP-1']]])),
        'songbook_export' => $byId(lh_call($ctx, 'production', 'songbook_export', ['query' => '&abbr=CP'])),
    ] as $route => $song) {
        ok(($song['songbookMaxNumber'] ?? null) === 350, "{$route}: the songbook's highest number");
    }

    /* The editor's own load, which editor v2 builds its file from. */
    $ch = curl_init($ctx['servers']['production'] . '/manage/editor/api2.php?action=load_song&id=CP-1');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tokens['token']]]);
    $load = json_decode((string)curl_exec($ch), true);
    ok(($load['songbookMaxNumber'] ?? null) === 350, "editor load_song: the songbook's highest number");
    ok(($load['musicDetails'] ?? null) === ['songKey' => 'G', 'tuneMeter' => '87.87', 'tuneName' => 'ZED TUNE'], 'editor load_song: key and metre');


    /* #2486: every Album tag gets a value on the public export reads and in the editor. */
    $routes = [
        'song_export'     => $byId(lh_call($ctx, 'production', 'song_export', ['body' => ['ids' => ['CP-1']]])),
        'songbook_export' => $byId(lh_call($ctx, 'production', 'songbook_export', ['query' => '&abbr=CP'])),
    ];
    $file = tempnam(sys_get_temp_dir(), 'pp7album');
    file_put_contents($file, json_encode(['routes' => $routes, 'load' => $load]));
    $missing = json_decode((string)shell_exec('node ' . escapeshellarg(dirname(__DIR__) . '/lib/pp7-album-tags.js') . ' ' . escapeshellarg($file)), true);
    unlink($file);
    ok(is_array($missing), 'the Album tag check ran (needs Node)');
    foreach (['editor', 'song_export', 'songbook_export'] as $route) {
        ok(($missing[$route] ?? null) === [], "{$route}: every Album tag has a value"
            . (empty($missing[$route]) ? '' : ': empty ' . implode(', ', $missing[$route])));
    }
    ok(($load['songbookName'] ?? '') !== '', 'editor load_song: the songbook name');
    $data = lh_call($ctx, 'production', 'song_data', ['query' => '&id=CP-1'])['data']['song'] ?? [];
    ok([$data['songbookDisplayAbbr'] ?? null, $data['songbookPublisher'] ?? null, $data['songbookYear'] ?? null]
        === ['C_P', 'Zed Press', '1986-2003'], 'song_data: the songbook details');

} finally {
    lh_stop($ctx);
}

/* Words-only viewers lose the key with the tune. */
require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/pd_scope.php';
$shaped = pdScopeShapeSong(['id' => 'X', 'songKey' => 'G', 'tuneMeter' => '87.87', 'copyrightHolders' => ['Zed']], true, false);
ok(($shaped['songKey'] ?? null) === null && ($shaped['tuneMeter'] ?? null) === null && ($shaped['copyrightHolders'] ?? null) === ['Zed'], 'words only: no key or metre, holders stay');

/* The editor's songbook pages read through SongData::getSongs() (checked above) and add the key. */
$bundle = (string)file_get_contents(dirname(__DIR__, 2) . '/appWeb/public_html/includes/songbook_export_bundle.php');
ok(str_contains($bundle, 'yield exportAttachSongKeys('), "the editor's songbook pages add the key");

echo "pp7 credit fields: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
