<?php

declare(strict_types=1);

/**
 * test-public-preview.php — the page head and share picture never quote words a signed-out visitor may not read
 * ============================================================================
 *
 * ELI5: starts a small web server, asks for a song page the way a social-media robot does, and checks that the
 * first lines of a locked or hidden song are nowhere in it.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-public-preview.php
 *
 * Without IHYMNS_TEST_DSN the database checks print SKIP and do NOT run; the tree check still runs.
 *
 * Mutation-proven (rule #34), each made once, seen red, put back: index.php reading the lines itself;
 * the public-domain test removed; the locking branch removed; the words condition taken out of the SQL; the special-rule check taken
 * out of contentGatingApply(); the display check taken out of the export; `platform` not passed to search.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

$web = dirname(__DIR__, 2) . '/appWeb/public_html';

echo "0. only includes/public_preview.php may read lyric lines for a public head or picture\n";
foreach (['index.php', 'og-image.php'] as $file) {
    $code = '';
    foreach (token_get_all((string)file_get_contents("$web/$file")) as $t) {
        if (is_array($t)) { if ($t[0] !== T_COMMENT && $t[0] !== T_DOC_COMMENT) { $code .= $t[1]; } } else { $code .= $t; }
    }
    ok(!preg_match('/\[\s*[\'"]lines[\'"]\s*\]/', $code), "$file reads no lyric lines itself");
    ok(str_contains($code, 'songPublicPreviewLines('), "$file asks songPublicPreviewLines()");
}

$ctx = lh_boot('ihymns_t_public_preview');
if ($ctx === null) {
    echo "  SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n";
    echo "public preview: $pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
try {
    lh_seed($ctx);
    $db = $ctx['db'];
    require_once $web . '/includes/lyric_lines_sync.php';
    foreach (['CP-1', 'CP-2'] as $id) {
        lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => ["Zebrawords $id first", "Zebrawords $id second"]]]);
    }
    /* CP-1 is confirmed public domain; CP-2 is not. */
    $db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP() WHERE SongId = 'CP-1'");
    $setting = static function (string $key, string $value) use ($db): void {
        $st = $db->prepare('INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES (?, ?) ON DUPLICATE KEY UPDATE SettingValue = VALUES(SettingValue)');
        $st->bind_param('ss', $key, $value); $st->execute(); $st->close();
    };
    $page = static fn(string $id): array => lh_page($ctx, 'production', "/song/$id");
    $quotes = static fn(array $r, string $id): bool => str_contains($r['raw'], "Zebrawords $id");

    echo "1. nothing locked, rule off: the words are quoted as before\n";
    $setting('content_gating_channels', 'none'); $setting('pd_scope_channels', 'none');
    $r = $page('CP-2');
    ok($r['status'] === 200 && $quotes($r, 'CP-2') && str_contains($r['raw'], 'og:description'), 'the description quotes the first lines');

    echo "2. content locking: a copyrighted song is not quoted to a signed-out visitor\n";
    $setting('content_gating_channels', 'production');
    $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 0 WHERE Name = 'public'");
    $r = $page('CP-2');
    ok($r['status'] === 200 && !$quotes($r, 'CP-2') && str_contains($r['raw'], 'View lyrics for'), 'locked by level: title and credits only');
    ok($quotes($page('CP-1'), 'CP-1'), 'a public-domain song is still quoted');
    $db->query("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, TargetType, TargetId) VALUES ('song', 'CP-1', 'require_licence', 'licence_type', 'ccli')");
    ok(!$quotes($page('CP-1'), 'CP-1'), 'locked by a special rule: not quoted');
    $db->query('DELETE FROM tblContentRestrictions');

    echo "3. public-domain viewing rule: a song not confirmed public domain is nowhere in the page\n";
    $setting('content_gating_channels', 'none'); $setting('pd_scope_channels', 'production');
    ok(!$quotes($page('CP-2'), 'CP-2'), 'hidden song: not quoted');
    ok($quotes($page('CP-1'), 'CP-1'), 'confirmed words: quoted');
    /* The helper asks the rule itself too, for a caller that already holds the song. Run in this process. */
    require_once $web . '/includes/public_preview.php';
    $GLOBALS['_mysqliConnection'] = $db;   // after the require: loading db_mysql.php resets the shared handle
    $_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = 'public-domain';
    pdScopeReset();
    $held = static fn(string $id): array => ['id' => $id, 'components' => [['lines' => ["Zebrawords $id first"]]]];
    ok(songPublicPreviewLines($held('CP-2'), 2) === [], 'the helper refuses the unconfirmed song');
    ok(songPublicPreviewLines($held('CP-1'), 2) === ['Zebrawords CP-1 first'], 'and quotes the confirmed one');
    echo "4. Song of the Day quotes no locked words\n";
    $db->query('UPDATE tblAccessTiers SET CanViewCopyrighted = 0 WHERE Name = \'public\'');
    $db->query("UPDATE tblSongs SET LyricsText = CONCAT('Zebrawords ', SongId, ' first\nquaggaword') WHERE SongId IN ('CP-1', 'CP-2')");
    $db->query("UPDATE tblSongs SET LyricsText = 'nothing here' WHERE SongId = 'CP-3'");
    $setting('pd_scope_channels', 'none');
    require_once $web . '/includes/SongData.php';
    require_once $web . '/includes/SongOfTheDay.php';
    $GLOBALS['_mysqliConnection'] = $db;
    $firstLine = static function (string $id) use ($db): string {
        $sotd = new SongOfTheDay($db);
        $m = new ReflectionMethod($sotd, 'buildResult');
        $card = $m->invoke($sotd, $id, 'x');
        ok(is_array($card), "$id has a card (so an empty line below means something)");
        return (string)($card['firstLine'] ?? '');
    };
    /* In this process the channel is production, the same as the web server above. */
    $_SERVER['HTTP_HOST'] = 'ihymns.app';
    unset($_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE']);   /* section 3 asked as a store app, which turns the rule on */
    pdScopeReset();   /* ...and it is remembered */
    $setting('content_gating_channels', ihymns_environment());
    ok($firstLine('CP-2') === '', 'a locked song has no words on its card');
    ok(str_contains($firstLine('CP-1'), 'Zebrawords'), 'a public-domain song still has them');

    echo "5. lyrics search: a locked song is neither quoted nor found by its words\n";
    $setting('content_gating_channels', 'production');
    $search = static fn(string $q, string $more = ''): array => lh_call($ctx, 'production', 'search', ['query' => '&lyrics=1&q=' . urlencode($q) . $more]);
    $ids = static fn(array $r): array => array_column($r['data']['results'] ?? [], 'id');
    foreach (['quaggaword', 'qu'] as $word) {
        $r = $search($word);
        ok($r['status'] === 200 && $ids($r) === ['CP-1'], "\"$word\": only the readable song is found (" . implode(',', $ids($r)) . ')');
    }
    $r = $search('quaggaword');
    ok(!str_contains($r['raw'], 'CP-2'), 'no trace of the locked song');
    $title = (string)$db->query("SELECT Title FROM tblSongs WHERE SongId = 'CP-2'")->fetch_row()[0];
    $r = $search($title);
    ok(in_array('CP-2', $ids($r), true), 'a locked song is still found by its title');
    foreach ($r['data']['results'] as $row) {
        if ($row['id'] === 'CP-2') { ok(empty($row['lyricsSnippet']), 'and carries no lyric line'); }
    }
    $setting('content_gating_channels', 'none');
    ok(count($ids($search('quaggaword'))) === 2, 'with nothing locked both songs are found by their words');

    echo "6. many locked matches: nothing readable is lost, order and \"load more\" are kept, same number of queries\n";
    $setting('content_gating_channels', 'production');
    require_once $web . '/includes/SongData.php';
    $GLOBALS['_mysqliConnection'] = $db;
    $songData = new SongData();
    $byTitle = [['key' => 'title', 'dir' => 'asc']];
    $asked = static function (string $q = 'quaggaword', int $limit = 10, int $offset = 0, array $sort = [], string $platform = 'PWA') use ($songData): array {
        return array_column($songData->searchSongs($q, null, $limit, $offset, true, [], $sort, $platform), 'id');
    };
    $statements = static function () use ($db): int {
        $n = 0;
        foreach ($db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select', 'Com_stmt_execute')") as $row) { $n += (int)$row['Value']; }
        return $n;
    };
    $cost = static function () use ($asked, $statements): int { $a = $statements(); $asked(); return $statements() - $a; };
    $asked();   /* first call fills the once-per-process caches */
    $few = $cost();

    $add = static function (string $id, int $number, string $title, int $pd) use ($db): void {
        $st = $db->prepare("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, LyricsText, LyricsPublicDomain) VALUES (?, ?, ?, 'CP', 'quaggaword again', ?)");
        $st->bind_param('sisi', $id, $number, $title, $pd); $st->execute(); $st->close();
    };
    $db->begin_transaction();
    for ($i = 0; $i < 5200; $i++) { $add(sprintf('CP-L%05d', $i), 100 + $i, sprintf('Filler %05d', $i), 0); }
    $add('CP-PD', 9000, 'Zulu readable', 1);
    $add('CP-TT', 9001, 'Aardvark quaggaword', 0);
    $db->commit();
    $all = $asked('quaggaword', 10, 0, $byTitle);
    ok($all === ['CP-TT', 'CP-1', 'CP-PD'], 'by title: the title hit, then both readable songs (' . implode(',', $all) . ')');
    ok($asked('quaggaword', 1, 0, $byTitle) === ['CP-TT'] && $asked('quaggaword', 1, 2, $byTitle) === ['CP-PD']
        && $asked('quaggaword', 1, 3, $byTitle) === [], 'pages follow the same order and end');
    $r = $search('quaggaword', '&limit=2&sort=title');
    ok(($r['data']['hasMore'] ?? null) === true && $ids($r) === ['CP-TT', 'CP-1'], 'the request says there is more');
    $r = $search('quaggaword', '&limit=3&sort=title');
    ok(($r['data']['hasMore'] ?? null) === false, 'and says when there is not');
    ok($asked('qu', 10, 0, $byTitle) === ['CP-TT', 'CP-1', 'CP-PD'], 'the short (two-letter) search does the same');
    $many = $cost();
    ok($many <= $few + 1 && $many < 40, "queries do not grow with matches ($few then $many)");

    echo "7. special rules: search, the full song, the random song and a songbook export all follow them\n";
    $db->query("DELETE FROM tblSongs WHERE SongId LIKE 'CP-L%'");
    $rule = static function (string $song, string $type, string $targetType, string $target, string $action = 'all') use ($db): void {
        $st = $db->prepare("INSERT INTO tblContentRestrictions (EntityType, EntityId, RestrictionType, TargetType, TargetId, Effect, AppliesToAction) VALUES ('song', ?, ?, ?, ?, 'deny', ?)");
        $st->bind_param('sssss', $song, $type, $targetType, $target, $action); $st->execute(); $st->close();
    };
    $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 1, CanViewLyrics = 1 WHERE Name = 'public'");
    $rule('CP-1', 'block_platform', 'platform', 'Android');
    ok(in_array('CP-1', $asked('quaggaword', 10000, 0), true), 'a rule for another platform changes nothing');
    ok(!in_array('CP-1', $asked('quaggaword', 10000, 0, [], 'Android'), true), 'the platform asked for is honoured');
    ok(in_array('CP-1', $ids($search('quaggaword', '&sort=title')), true)
        && !in_array('CP-1', $ids($search('quaggaword', '&sort=title&platform=Android')), true)
        && in_array('CP-2', $ids($search('quaggaword', '&sort=title&platform=Android')), true), 'and by the request');
    $db->query('DELETE FROM tblContentRestrictions');

    $rule('CP-2', 'require_licence', 'licence_type', 'ccli');
    $detail = static fn(string $action, string $q) => lh_call($ctx, 'production', $action, ['query' => $q]);
    foreach (['song_detail', 'song_data'] as $action) {
        $r = $detail($action, '&id=CP-2');
        ok($r['status'] === 200 && !str_contains($r['raw'], 'Zebrawords') && ($r['data']['song']['restrictionReason'] ?? '') === 'restricted_by_rule', "$action: no words");
    }
    ok(str_contains($detail('song_detail', '&id=CP-1')['raw'], 'Zebrawords'), 'a song with no rule keeps them');
    $r = $detail('songbook_export', '&abbr=CP');
    ok($r['status'] === 200 && !str_contains($r['raw'], 'Zebrawords CP-2'), 'songbook export: not handed over');
    $db->query('DELETE FROM tblContentRestrictions');
    $rule('CP-2', 'require_licence', 'licence_type', 'ccli', 'display');
    ok(!str_contains($detail('songbook_export', '&abbr=CP')['raw'], 'Zebrawords CP-2'), 'a screen-only rule keeps it out of an export too');
    $db->query('DELETE FROM tblContentRestrictions');
    $rule('*', 'require_licence', 'licence_type', 'ccli');
    $r = $detail('random', '&songbook=CP');
    ok($r['status'] === 200 && !str_contains($r['raw'], 'Zebrawords') && !empty($r['data']['song']['contentRestricted']), 'random: no words');
    ok($asked('quaggaword', 10, 0, $byTitle) === ['CP-TT'], 'a whole-catalogue rule leaves only title hits');
    $rule('CP-1', 'require_org', 'organisation', '*');
    ok($asked('quaggaword', 10, 0, $byTitle) === ['CP-TT'], 'and still after a second rule');
    $db->query('DELETE FROM tblContentRestrictions');

    echo "8. a rule that strips the words counts as words held back\n";
    $db->query("INSERT INTO tblGatingCapabilities (CapKey, Label, DefaultValue) VALUES ('CanReadWords', 'Words', 0)");
    $db->query("INSERT INTO tblGatingRules (CapKey, BehaviorKind, ParamsJson, Enabled) VALUES ('CanReadWords', 'strip_payload_keys', '{\"keys\":[\"components\"]}', 1)");
    $setting('feature_gating_rules_enabled', '1');
    $r = $search('quaggaword', '&sort=title');
    ok($ids($r) === ['CP-TT'], 'search finds titles only (' . implode(',', $ids($r)) . ')');
    $setting('feature_gating_rules_enabled', '0');

    echo "9. an API key never widens what a public preview quotes\n";
    require_once $web . '/includes/api_keys.php';
    $key = apiKeyGenerate();
    $st = $db->prepare("INSERT INTO tblApiKeys (Label, KeyHash, KeyPrefix, Scope) VALUES ('t', ?, ?, 'content:gated')");
    $st->bind_param('ss', $key['hash'], $key['prefix']); $st->execute(); $st->close();
    $db->query("UPDATE tblAccessTiers SET CanViewCopyrighted = 0 WHERE Name = 'public'");
    $_SERVER['HTTP_X_API_KEY'] = $key['raw'];
    ok(songWordsScope(null, null) === null, 'the key itself passes locking');
    ok(songPublicPreviewLines(['id' => 'CP-2', 'lyricsPublicDomain' => false, 'components' => [['lines' => ['x']]]], 2) === [], 'but a preview ignores it');
    unset($_SERVER['HTTP_X_API_KEY']);

    echo "10. the themed Song of the Day never picks a song by locked words\n";
    $db->query("UPDATE tblSongs SET LyricsPublicDomain = 0 WHERE SongId IN ('CP-PD', 'CP-TT')");
    $db->query("UPDATE tblSongs SET LyricsText = 'quaggaword themeword' WHERE SongId IN ('CP-1', 'CP-2')");
    require_once $web . '/includes/SongOfTheDay.php';
    $themed = new ReflectionMethod(SongOfTheDay::class, 'themedPick');
    $picks = [];
    foreach (range(0, 5) as $seed) { $picks[] = $themed->invoke(new SongOfTheDay($db), ['name' => 't', 'keywords' => ['themeword']], [], $seed); }
    ok(array_unique($picks) === ['CP-1'], 'only the public-domain song is picked (' . implode(',', array_unique($picks)) . ')');
} finally {
    lh_stop($ctx);
}
echo "public preview: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
