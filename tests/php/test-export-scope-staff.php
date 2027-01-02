<?php

declare(strict_types=1);

/**
 * test-export-scope-staff.php - only admins may export every song through the staff routes (#2439, D-149)
 *
 * ELI5: starts a small web server on this computer and asks the editor APIs and the admin export for files, as an
 * admin and as an editor, once with the export rule switched on and once as the release stands now.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-export-scope-staff.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP and exits 0: NOT RUN.
 *
 * Mutation-proven: the check removed from the shared bundle, from api2's iHymns and EasyWorship files, from the
 * old editor's EasyWorship file and from admin_export; export_songs without its check. Each went red.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

foreach (['1', '0'] as $released) {
    putenv('LH_EXPORT_RULE=' . $released);
    $ctx = lh_boot('ihymns_t2439_staff_' . $released);
    if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
    try {
        $seed = lh_seed($ctx);
        $db = $ctx['db'];
        $admin = $seed['token'];                 /* user 1: admin */
        $editor = $seed['token2'];               /* user 2: made an editor below, on a level that may not view copyrighted songs */
        $db->query("UPDATE tblUsers SET Role = 'editor' WHERE Id = 2");
        $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 0 WHERE Name = 'free'");
        $db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP(), HasAudio = 1, LyricsText = 'free words' WHERE SongId = 'CP-1'");
        $db->query("UPDATE tblSongs SET LyricsText = 'private words' WHERE SongId IN ('CP-2', 'CP-3')");
        require_once $ctx['repo'] . '/appWeb/public_html/includes/lyric_lines_sync.php';
        foreach ([1, 2, 3] as $n) {
            lyricLinesWriteComponents($db, "CP-{$n}", [['type' => 'verse', 'number' => 1, 'lines' => [$n === 1 ? 'free words' : 'private words']]]);
        }

        $api2 = static fn(string $who, string $q): array => lh_page($ctx, 'production', '/manage/editor/api2.php', ['cookie' => $who, 'query' => $q]);
        $full = static fn(string $who, string $f): array => lh_call($ctx, 'production', 'admin_export', ['bearer' => $who, 'query' => '&format=' . $f]);
        /* The file's text, whatever it is wrapped in (the zip is opened; the database file is read as bytes). */
        $words = static function (string $raw): string {
            if (!str_starts_with($raw, 'PK')) { return $raw; }
            $tmp = tempnam(sys_get_temp_dir(), 'x2439');
            file_put_contents($tmp, $raw);
            $zip = new ZipArchive(); $zip->open($tmp);
            $out = '';
            for ($i = 0; $i < $zip->numFiles; $i++) { $out .= $zip->getFromIndex($i); }
            $zip->close(); unlink($tmp);
            return $out;
        };

        $routes = [
            'songbook (editor)'     => static fn(string $w): array => $api2($w, '?action=songbook_export&abbr=CP'),
            'iHymns file'           => static fn(string $w): array => $api2($w, '?action=ihymns_export&abbr=CP'),
            'EasyWorship'           => static fn(string $w): array => $api2($w, '?action=easyworship_export&abbr=CP'),
            'full export json'      => static fn(string $w): array => $full($w, 'json'),
            'full export csv'       => static fn(string $w): array => $full($w, 'csv'),
            'full export xml'       => static fn(string $w): array => $full($w, 'xml'),
        ];
        /* These formats hold titles only of what they list; "Song 2" is the title of a song an editor may not take. */
        echo $released === '1' ? "with the export rule on\n" : "as released today (the rule not yet in force)\n";
        foreach ($routes as $name => $route) {
            $a = $route($admin);
            $e = $route($editor);
            $at = $words($a['raw']); $et = $words($e['raw']);
            $has = static fn(string $t): bool => str_contains($t, 'Song 2') || str_contains($t, 'private words');
            ok($a['status'] === 200 && $has($at), "$name: an admin gets every song (" . $a['status'] . ')');
            if ($released === '1') {
                ok($e['status'] === 200 && !$has($et) && (str_contains($et, 'Song 1') || str_contains($et, 'free words')),
                    "$name: an editor gets only what they may export (" . $e['status'] . ' ' . substr($et, 0, 120) . ')');
            } else {
                ok($e['status'] === 200 && $has($et) && !str_contains($e['raw'], '"not_licensed"'), "$name: unchanged for an editor (" . $e['status'] . ')');
            }
        }

        /* The two old slide writers are gone (#2571): the answer says so, with a reason a program can test. */
        foreach (['opensong', 'videopsalm', 'OpenSong'] as $old) {
            $r = $full($admin, $old);
            $d = json_decode($r['raw'], true);
            ok($r['status'] === 410 && ($d['reason'] ?? null) === 'format_retired' && str_contains((string)($d['error'] ?? ''), 'Collections') && !str_starts_with($r['raw'], 'PK'),
                "full export $old: 410 format_retired (" . $r['status'] . ' ' . substr($r['raw'], 0, 120) . ')');
        }
        ok($full('nobody', 'opensong')['status'] === 403, 'a retired format still asks who you are first');
        ok($full($admin, 'nonsense')['status'] === 400, 'an unknown format is still 400');

        /* export_songs: what the editors ask before they build a file from their own copy (#2439 step 8). */
        $ask = static function (string $who, array $body) use ($ctx): array {
            $ch = curl_init($ctx['servers']['production'] . '/manage/editor/api2.php?action=export_songs');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIE => 'ihymns_auth=' . $who,
                CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest', 'Origin: ' . $ctx['servers']['production']]]);
            $raw = (string)curl_exec($ch);
            $data = json_decode($raw, true);
            return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'data' => is_array($data) ? $data : [], 'raw' => $raw];
        };
        $r = $ask($admin, ['ids' => ['CP-2', 'CP-1', 'NOPE-1']])['data'];
        ok(($r['checked'] ?? null) === false && array_column($r['songs'] ?? [], 'id') === ['CP-2', 'CP-1'] && array_column($r['leftOut']['songs'] ?? [], 'id') === ['NOPE-1'], 'export_songs, admin: not checked, every song found: ' . json_encode($r['leftOut'] ?? null));
        $r = $ask($editor, ['ids' => ['CP-2', 'CP-1']])['data'];
        if ($released === '1') {
            ok(($r['checked'] ?? null) === true && array_column($r['songs'] ?? [], 'id') === ['CP-1'] && array_column($r['leftOut']['songs'] ?? [], 'reason', 'id') === ['CP-2' => 'not_licensed'], 'export_songs, editor: only what they may export: ' . json_encode($r['leftOut'] ?? null));
            ok(($r['wordsOnly'] ?? null) === ['CP-1'] && in_array('tuneName', $r['musicKeys'] ?? [], true) && ($r['songs'][0]['hasAudio'] ?? null) === false, 'a words-only song is named, and has no music: ' . json_encode($r['wordsOnly'] ?? null));
            $r = $ask($editor, ['abbr' => 'CP'])['data'];
            ok(($r['kept'] ?? null) === 1 && ($r['leftOut']['count'] ?? null) === 2 && ($r['songs'] ?? null) === [], 'export_songs by songbook: counts only');
        } else {
            ok(($r['checked'] ?? null) === false && array_column($r['songs'] ?? [], 'id') === ['CP-2', 'CP-1'] && ($r['wordsOnly'] ?? null) === [], 'export_songs, editor, rule off: everything, as it is');
        }
        ok($ask($editor, ['ids' => array_fill(0, 51, 'CP-1')])['status'] === 400 && $ask($editor, ['ids' => 'CP-1'])['status'] === 400 && $ask($editor, ['ids' => []])['status'] === 200, 'export_songs: 50 ids at most, ids or a book, none is allowed');

        if ($released === '1') {
            /* The editors build some files from their own copy, which holds more than the song record. The answer names
               every part that must come out of that copy (#2439). */
            [$lid, $lyid] = $db->query("SELECT ll.Id, ll.LyricsId FROM tblLyricLines ll JOIN tblLyrics l ON l.Id = ll.LyricsId WHERE l.SongId = 'CP-1'")->fetch_row();
            $db->query("INSERT INTO tblLyricLineTranslations (LineId, LyricsId, TargetLanguage, Text) VALUES ($lid, $lyid, 'fr', 'paroles')");
            $r = $ask($editor, ['ids' => ['CP-1']]);
            $named = $r['data']['restricted']['CP-1'] ?? [];
            ok(in_array('translations', $named, true), 'export_songs names the line translations for a public-domain-only reader: ' . json_encode($named));
            ok(in_array('annotations', $named, true), 'and the parts this song has none of, since the editor\'s copy may hold its own: ' . json_encode($named));
            ok(!str_contains($r['raw'], 'paroles') && !array_key_exists('translations', $r['data']['songs'][0] ?? []), 'and sends none of them');
            /* "Every detail" download (D-174): the same rule, with every extra block kept for those who may have it. */
            $db->query("INSERT INTO tblSongTags (Name, Slug) VALUES ('Detail tag', 'detail-tag')");
            $db->query("INSERT INTO tblSongTagMap (SongId, TagId) VALUES ('CP-1', " . (int)$db->insert_id . ")");
            $r = $ask($admin, ['ids' => ['CP-1', 'NOPE-1'], 'details' => true])['data'];
            $one = $r['songs'][0] ?? [];
            ok(($one['lineTranslations'][0]['text'] ?? null) === 'paroles' && array_key_exists('lineAnnotations', $one) && array_key_exists('vocalParts', $one) && array_column($r['leftOut']['songs'] ?? [], 'id') === ['NOPE-1'],
                'every detail, admin: line translations and the other blocks are in the file, a missing song is named: ' . json_encode(array_keys($one)));
            ok(array_is_list($one['translations'] ?? null) && !str_contains(json_encode($one['translations']), 'paroles') && !empty($one['tags']) && !empty($one['components']) && array_key_exists('writers', $one),
                'every detail: the whole-song translation list, tags, sections and credits are kept too');
            $r = $ask($editor, ['ids' => ['CP-2', 'CP-1'], 'details' => true]);
            ok(array_column($r['data']['songs'] ?? [], 'id') === ['CP-1'] && array_column($r['data']['leftOut']['songs'] ?? [], 'reason', 'id') === ['CP-2' => 'not_licensed'],
                'every detail, editor: only the songs they may export');
            ok(!str_contains($r['raw'], 'paroles') && !array_key_exists('lineTranslations', $r['data']['songs'][0] ?? ['lineTranslations' => 1]) && ($r['data']['songs'][0]['hasAudio'] ?? null) === false,
                'every detail, editor: no line translations, no music for a words-only song');
            /* A level that may view copyrighted songs keeps its translations: nothing named, the song as before. */
            $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 1 WHERE Name = 'free'");
            $r = $ask($editor, ['ids' => ['CP-2']]);
            ok(($r['data']['restricted']['CP-2'] ?? []) === [] && !array_key_exists('translations', $r['data']['songs'][0] ?? ['translations' => 1]), 'export_songs names nothing when nothing was taken off: ' . json_encode($r['data']['restricted'] ?? null));
            /* A feature rule takes the chords off the screen: the answer says so. */
            lyricLinesWriteComponents($db, 'CP-2', [['type' => 'verse', 'number' => 1, 'lines' => ['private words'], 'chords' => ['Gm7']]]);
            foreach ([['content_gating_enabled', '1'], ['content_gating_channels', 'production'], ['feature_gating_rules_enabled', '1']] as [$k, $v]) {
                $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('$k', '$v') ON DUPLICATE KEY UPDATE SettingValue = '$v'");
            }
            $db->query("INSERT INTO tblGatingCapabilities (CapKey, Label, DefaultValue) VALUES ('CanSeeChords', 'x', 0)");
            $db->query("INSERT INTO tblGatingRules (CapKey, BehaviorKind, ParamsJson, Enabled) VALUES ('CanSeeChords', 'strip_payload_keys', '{\"keys\":[\"components.chords\"]}', 1)");
            $r = $ask($editor, ['ids' => ['CP-2']]);
            $named = $r['data']['restricted']['CP-2'] ?? [];
            ok(in_array('components.chords', $named, true) && !str_contains($r['raw'], 'Gm7'), 'export_songs names the chords a feature rule removed: ' . json_encode($named));
            $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 0 WHERE Name = 'free'");
            $db->query("UPDATE tblAppSettings SET SettingValue = '0' WHERE SettingKey IN ('content_gating_enabled', 'feature_gating_rules_enabled')");

            $d = json_decode($routes['songbook (editor)']($editor)['raw'], true);
            ok(array_column($d['leftOut']['songs'] ?? [], 'reason', 'id') === ['CP-2' => 'not_licensed', 'CP-3' => 'not_licensed'], 'the songbook reply names what was left out: ' . json_encode($d['leftOut'] ?? null));
            $d = json_decode($routes['iHymns file']($editor)['raw'], true);
            ok(($d['accessLeftOut']['count'] ?? null) === 2, 'the iHymns reply says how many this account could not take');
            $d = $full($editor, 'json')['data'];
            ok(($d['leftOut']['count'] ?? null) === 2 && ($d['songs'][0]['hasAudio'] ?? null) === false, 'full export: left out is counted, and a words-only song says it has no audio: ' . json_encode($d));
            $r = $api2($editor, '?action=ihymns_export&id=CP-2');
            ok($r['status'] === 403 && str_contains($r['raw'], 'songs_not_allowed'), 'one song they may not take: refused with a reason');
            $r = $api2($editor, '?action=easyworship_export&id=CP-2');
            ok($r['status'] === 403 && str_contains($r['raw'], 'songs_not_allowed'), 'the same for EasyWorship');
        }

        /* #2570 — a whole Collection as EasyWorship. The list is the server's own. */
        lyricLinesWriteComponents($db, 'CP-1', [['type' => 'verse', 'number' => 1, 'lines' => ['free words', 'second line', 'third line']]]);
        $db->query("INSERT INTO tblCatalogues (Id, Slug, Title) VALUES (5, 'christmas', 'Christmas'), (6, 'empty', 'Empty')");
        $db->query("INSERT INTO tblCatalogueSongs (CatalogueId, SongId, SortOrder) VALUES (5, 'CP-2', 1), (5, 'CP-1', 2), (5, 'CP-3', 3)");
        /* The EasyWorship file with its reply headers, which say how many songs went in. */
        $col = static function (string $who, string $q) use ($ctx): array {
            $headers = [];
            $ch = curl_init($ctx['servers']['production'] . '/manage/editor/api2.php?action=easyworship_export' . $q);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIE => 'ihymns_auth=' . $who,
                CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$headers): int {
                    [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
                    $headers[strtolower(trim($k))] = trim($v);
                    return strlen($line);
                }]);
            $raw = (string)curl_exec($ch);
            return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'raw' => $raw, 'headers' => $headers];
        };
        $count = static fn(array $r): array => [$r['headers']['x-song-count'] ?? null, $r['headers']['x-left-out-count'] ?? null];
        $r = $col($admin, '&catalogue_id=5');
        ok($r['status'] === 200 && $count($r) === ['3', '0'] && str_contains($r['raw'], 'private words') && str_contains($r['raw'], 'free words'),
            'Collection: an admin gets all the songs: ' . $r['status'] . ' ' . json_encode($count($r)));
        ok(str_contains($r['headers']['content-disposition'] ?? '', 'Christmas Songs.db'), 'Collection: the file is named after it');
        $r = $col($editor, '&catalogue_id=5');
        ok($r['status'] === 403 && str_contains($r['raw'], 'manage_songbooks') && !str_contains($r['raw'], 'words'), 'Collection: a plain editor is refused: ' . substr($r['raw'], 0, 120));
        $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('entitlements_overrides', '{\"manage_songbooks\":[\"editor\",\"admin\",\"global_admin\"]}')");
        $r = $col($editor, '&catalogue_id=5');
        if ($released === '1') {
            ok($r['status'] === 200 && $count($r) === ['1', '2'] && str_contains($r['raw'], 'free words') && !str_contains($r['raw'], 'private words'),
                'Collection: an editor given manage_songbooks gets only what they may export: ' . $r['status'] . ' ' . json_encode($count($r)));
        } else {
            ok($r['status'] === 200 && $count($r) === ['3', '0'], 'Collection: unchanged for that editor while the rule is off: ' . json_encode($count($r)));
        }
        $whole = $col($admin, '&catalogue_id=5')['raw'];
        $two = $col($admin, '&catalogue_id=5&maxLinesPerSlide=2')['raw'];
        ok(str_contains($two, 'free words\\par second line\\par\\par third line') && !str_contains($whole, 'second line\\par\\par third line'),
            'Collection: 2 lines per slide changes the file');
        ok($col($admin, '&catalogue_id=999')['status'] === 404 && $col($admin, '&catalogue_id=6')['status'] === 404, 'Collection: unknown or empty is 404');
        foreach (['&catalogue_id=0', '&catalogue_id=5x', '&catalogue_id=', '&catalogue_id[]=5'] as $bad) {
            ok($col($admin, $bad)['status'] === 400, "Collection: a bad id is refused: $bad");
        }
        $db->query("DELETE FROM tblAppSettings WHERE SettingKey = 'entitlements_overrides'");
        /* A song that cannot be had never reaches the file, even for an admin, and is counted. */
        require_once $ctx['repo'] . '/appWeb/public_html/includes/songbook_export_bundle.php';
        $GLOBALS['_mysqliConnection'] = $db;   /* loading the library above may have cleared the test's connection */
        $gone = [];
        $got = [];
        foreach (editorCollectionSongPages(['CP-1', 'NOPE-1', 'CP-2'], $gone) as $page) { array_push($got, ...array_column($page, 'id')); }
        ok($got === ['CP-1', 'CP-2'] && array_column($gone, 'id') === ['NOPE-1'], 'Collection: a missing song is dropped and counted: ' . json_encode([$got, $gone]));

        /* #2569 — the real action reads the number and the leftover choice, and refuses others. */
        if ($released === '1') {
            lyricLinesWriteComponents($db, 'CP-1', [['type' => 'verse', 'number' => 1, 'lines' => ['l1', 'l2', 'l3', 'l4', 'l5']]]);
            $ew = static fn(string $q): array => $api2($admin, '?action=easyworship_export&id=CP-1' . $q);
            $rtf = static fn(array $r): string => str_replace('\\par ', '/', preg_match('/l1.*?l5/s', $r['raw'], $m) === 1 ? $m[0] : '');
            ok($rtf($ew('&maxLinesPerSlide=4')) === 'l1/l2/l3/l4\\par/l5', 'EasyWorship action: 4 lines, strict: ' . $rtf($ew('&maxLinesPerSlide=4')));
            ok($rtf($ew('&maxLinesPerSlide=4&slideLeftover=even')) === 'l1/l2/l3\\par/l4/l5', 'EasyWorship action: even');
            ok($rtf($ew('&maxLinesPerSlide=4&slideLeftover=join')) === 'l1/l2/l3/l4/l5', 'EasyWorship action: join');
            foreach (['&maxLinesPerSlide=21', '&maxLinesPerSlide=-1', '&maxLinesPerSlide=2x', '&maxLinesPerSlide=2&slideLeftover=odd'] as $bad) {
                ok($ew($bad)['status'] === 422, "EasyWorship action refuses $bad");
            }
        }
    } finally {
        lh_stop($ctx);
    }
}
echo "staff export scope: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
