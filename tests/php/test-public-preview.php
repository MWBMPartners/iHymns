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
 * the public-domain test removed; the locking branch removed.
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
    $search = static fn(string $q, array $o = []): array => lh_call($ctx, 'production', 'search', ['query' => '&lyrics=1&q=' . urlencode($q)] + $o);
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
} finally {
    lh_stop($ctx);
}
echo "public preview: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
