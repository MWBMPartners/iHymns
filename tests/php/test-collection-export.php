<?php

declare(strict_types=1);

/**
 * test-collection-export.php - the list of a Collection's songs, for its export (#2570, D-242)
 *
 * ELI5: starts a small web server on this computer and asks api.php for a Collection's songs: the right
 * songs in the page's order for a curator, a refusal for everybody else, and never a word of the songs.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-collection-export.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP and exits 0: NOT RUN.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

$ctx = lh_boot('ihymns_t2570_collection');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
try {
    $seed = lh_seed($ctx);
    $db = $ctx['db'];
    $admin = $seed['token'];            /* user 1: admin */
    $editor = $seed['token2'];          /* user 2: an editor, who may not manage songbooks */
    $db->query("UPDATE tblUsers SET Role = 'editor' WHERE Id = 2");
    $db->query("INSERT INTO tblSongbooks (Abbreviation, Name, IsDisabled) VALUES ('OFF', 'Switched off', 1)");
    $db->query("INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title, LyricsText) VALUES
        ('OFF-1', 'OFF', 1, 'Alpha from the off book', 'secret words'), ('CP-9', 'CP', 9, 'Deleted one', 'gone')");
    $db->query("UPDATE tblSongs SET IsDeleted = 1, DeletedAt = UTC_TIMESTAMP() WHERE SongId = 'CP-9'");
    $db->query("INSERT INTO tblCatalogues (Id, Slug, Title) VALUES (5, 'christmas', 'Christmas'), (6, 'empty', 'Empty')");
    /* SortOrder first, then title: CP-3 (0) before CP-1 and OFF-1 (1, by title: Alpha before Song 1), then CP-2. */
    $db->query("INSERT INTO tblCatalogueSongs (CatalogueId, SongId, SortOrder) VALUES
        (5, 'CP-2', 2), (5, 'CP-1', 1), (5, 'OFF-1', 1), (5, 'CP-3', 0), (5, 'CP-9', 0)");

    $get = static fn(string $who, string $q): array => lh_call($ctx, 'production', 'admin_catalogue_songs',
        ['query' => $q] + ($who === '' ? [] : ['bearer' => $who]));

    $r = $get($admin, '&id=5');
    ok($r['status'] === 200 && array_column($r['data']['songs'] ?? [], 'id') === ['CP-3', 'OFF-1', 'CP-1', 'CP-2'],
        'the page order, the switched-off songbook\'s song kept, the deleted song left out: ' . substr($r['raw'], 0, 300));
    ok(($r['data']['collection'] ?? null) === ['id' => 5, 'title' => 'Christmas', 'slug' => 'christmas'], 'the Collection is named');
    ok(!str_contains($r['raw'], 'secret words'), 'no words are sent');
    $r = $get($admin, '&id=6');
    ok($r['status'] === 200 && ($r['data']['songs'] ?? null) === [], 'an empty Collection has an empty list');
    ok($get('', '&id=5')['status'] === 403, 'signed out: refused');
    $r = $get($editor, '&id=5');
    ok($r['status'] === 403 && !str_contains($r['raw'], 'Song 1'), 'a plain editor: refused');
    ok($get($admin, '&id=999')['status'] === 404, 'an unknown Collection: 404');
    foreach (['', '&id=0', '&id=5x', '&id=-1', '&id[]=5'] as $bad) {
        ok($get($admin, $bad)['status'] === 400, "a bad id is refused: '$bad'");
    }

    /* The Collections page says who sees a Collection in words, never the stored code. */
    $db->query("UPDATE tblCatalogues SET Visibility = 'curated' WHERE Id = 5");
    $db->query("UPDATE tblCatalogues SET Visibility = 'admin_only' WHERE Id = 6");
    $page = lh_page($ctx, 'production', '/manage/catalogues.php', ['cookie' => $admin]);
    $html = $page['raw'];
    $text = trim((string)preg_replace('/\s+/', ' ', strip_tags((string)preg_replace('#<script\b.*?</script>#s', '', $html))));
    ok($page['status'] === 200 && str_contains($text, 'Christmas') && str_contains($text, 'Curated only') && str_contains($text, 'Admin only'),
        'the page shows the visibility in words (' . $page['status'] . ')');
    ok(!preg_match('/\b(curated|admin_only)\b/', $text), 'and never the stored code');
    ok(str_contains($html, '<option value="admin_only" selected>Admin only</option>'), 'the edit box stores the code and shows the words');

    /* #2570 step 4 — each row's Export button, and the one pop-up. Back to an ordinary page. */
    $button = static function (string $html, int $id): string {
        return preg_match('/<button[^>]*class="[^"]*cat-export-button[^>]*data-collection-id="' . $id . '"[^>]*>/s', $html, $m) ? $m[0] : '';
    };
    ok(str_contains($button($html, 5), 'data-collection-title="Christmas"') && str_contains($button($html, 5), 'data-collection-songs="4"')
        && !preg_match('/\sdisabled\b/', $button($html, 5)), 'a Collection with songs has an Export button saying which and how many');
    ok(str_contains($button($html, 5), 'aria-label="Export collection &quot;Christmas&quot; for presentation software"'), 'the button is named');
    ok(preg_match('/\sdisabled\b/', $button($html, 6)) === 1, 'an empty Collection cannot be exported');
    ok(substr_count($html, 'id="cat-export"') === 1 && str_contains($html, '/js/modules/collection-export.js?v='), 'one pop-up, and its script');
    preg_match('#<select[^>]*id="cat-export-format"[^>]*>(.*?)</select>#s', $html, $list);
    preg_match_all('#<option value="([^"]*)">([^<]*)</option>#', $list[1] ?? '', $options);
    ok(array_combine($options[1], array_map('html_entity_decode', $options[2])) === [
        'openSong' => 'OpenSong', 'openLyrics' => 'OpenLyrics / OpenLP', 'proPresenter6' => 'ProPresenter 6',
        'proPresenter7' => 'ProPresenter 7+, songs only (Experimental)',
        'proPresenter7Playlist' => 'ProPresenter 7+, as a playlist (Experimental)',
        'videoPsalm' => 'VideoPsalm', 'freeShow' => 'FreeShow', 'proclaim' => 'Proclaim (Experimental)',
        'chordPro' => 'ChordPro', 'easyWorship' => 'EasyWorship (Experimental)',
    ], 'the formats offered, in order: ' . json_encode($options[2]));

    /* Someone let into the page but not accepted by the editor API gets no button that would only fail. */
    $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('entitlements_overrides',
        '{\"manage_songbooks\":[\"user\",\"admin\",\"global_admin\"]}')");
    $db->query("UPDATE tblUsers SET Role = 'user' WHERE Id = 2");
    $other = lh_page($ctx, 'production', '/manage/catalogues.php', ['cookie' => $editor]);
    ok($other['status'] === 200 && str_contains($other['raw'], 'Christmas'), 'the other person can open the page (' . $other['status'] . ')');
    ok(!str_contains($other['raw'], 'cat-export-button') && !str_contains($other['raw'], 'id="cat-export"'), 'and is offered no export');
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = 'entitlements_overrides'");

    /* Titles of songs must not be kept by a shared cache. */
    $ch = curl_init($ctx['servers']['production'] . '/api.php?action=admin_catalogue_songs&id=5');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $admin, 'X-Requested-With: XMLHttpRequest']]);
    ok(stripos((string)curl_exec($ch), 'Cache-Control: private, no-store') !== false, 'sent private, no-store');
} finally {
    lh_stop($ctx);
}
echo "collection export: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
