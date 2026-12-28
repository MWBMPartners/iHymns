<?php
/**
 * iHymns - the song page's copyright notices, proved by RENDERING the real page (#2418)
 * ============================================================================
 * ELI5: starts a real copy of the site on a test database, gives one song some words and a sheet-music file, and
 * asks for the song page. It checks the plain notices ("These words are under copyright...", "This sheet music is
 * under copyright...") show when they should, and that a page NEVER says a half of the song is public domain and
 * under copyright at the same time (a song ticked public domain but not yet confirmed shows no copyright notice
 * for that half: the tick already says what the page says about it).
 *
 * Mutation-proven (rule #34): removing the `!$lyricsPublicDomain` / `!$musicPublicDomain` conditions in song.php turns
 * checks 3 and 4 red; removing the notice block turns checks 1 and 2 red.
 *
 * Needs IHYMNS_TEST_DSN; prints SKIP (NOT RUN) loudly without it.
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

$ctx = lh_boot('ihymns_t2418_song_page');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$seed = lh_seed($ctx);
$db = $ctx['db'];
try {
    $db->query("INSERT INTO tblSongComponents (SongId, Type, Number, SortOrder) VALUES ('CP-1','verse',1,1)");
    $cid = $db->insert_id;
    $db->query("INSERT INTO tblLyrics (SongId, IsPrimary) VALUES ('CP-1',1)");
    $lid = $db->insert_id;
    $db->query("INSERT INTO tblLyricLines (LyricsId, ComponentId, PartType, PartTypeSlug, PartNumber, SortOrder, LineText) VALUES ($lid,$cid,'verse','verse',1,1,'AMAZING-LINE-ONE')");
    $db->query("INSERT INTO tblSongMedia (SongId, Kind, StorageBackend, FileName, MimeType, SizeBytes, Sha256, Visibility) VALUES ('CP-1','sheet-music','database','a.pdf','application/pdf',1,'" . str_repeat('a', 64) . "','public')");
    $page = static function () use ($ctx): string {
        $u = $ctx['servers']['alpha'] . '/api.php?page=song&id=CP-1';
        return (string)@file_get_contents($u, false, stream_context_create(['http' => ['header' => "X-Requested-With: XMLHttpRequest\r\nX-Test-Remote-Addr: 10.0.0.1\r\n"]]));
    };
    $words = static fn(string $h): bool => str_contains($h, 'id="capture-notice-words"') && str_contains($h, 'These words are under copyright');
    $music = static fn(string $h): bool => str_contains($h, 'id="capture-notice-music"') && str_contains($h, 'This sheet music is under copyright');

    echo "1-2. nothing ticked: both notices show beside the words and the sheet music\n";
    $h = $page();
    ok(str_contains($h, 'AMAZING-LINE-ONE'), 'the page really rendered the words (not an error page)');
    ok($words($h), 'the words notice shows');
    ok($music($h), 'the sheet-music notice shows');

    echo "2b. the offline bundle (bulk_songs) pages carry the notice too\n";
    $bulk = (string)@file_get_contents($ctx['servers']['alpha'] . '/api.php?action=bulk_songs&songbook=CP', false, stream_context_create(['http' => ['header' => "X-Requested-With: XMLHttpRequest\r\nX-Test-Remote-Addr: 10.0.0.1\r\n"]]));
    ok(str_contains($bulk, 'capture-notice-words'), 'a bulk_songs bundle contains the words notice (the bundle is made from the real song page; it carries no media, so no sheet-music notice)');

    echo "3. words ticked public domain but NOT confirmed: no copyright notice for the words\n";
    $db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = NULL WHERE SongId = 'CP-1'");
    $h = $page();
    ok(!$words($h) && !str_contains($h, 'These words are under copyright'), 'no words notice, so the page never says public domain and under copyright together');
    ok($music($h), '...and the music (not ticked) still has its notice');

    echo "4. music ticked public domain but NOT confirmed: no copyright notice for the sheet music\n";
    $db->query("UPDATE tblSongs SET MusicPublicDomain = 1, MusicPdConfirmedAt = NULL WHERE SongId = 'CP-1'");
    $h = $page();
    ok(!$music($h) && !$words($h), 'both halves ticked: neither copyright notice shows');

    echo "5. ticked AND confirmed: no notice either\n";
    $db->query("UPDATE tblSongs SET LyricsPdConfirmedAt = UTC_TIMESTAMP(), MusicPdConfirmedAt = UTC_TIMESTAMP() WHERE SongId = 'CP-1'");
    $h = $page();
    ok(!$music($h) && !$words($h), 'confirmed public domain: no notices');

    echo "6. a song not ticked at all, music only ticked, still shows the words notice\n";
    $db->query("UPDATE tblSongs SET LyricsPublicDomain = 0, LyricsPdConfirmedAt = NULL WHERE SongId = 'CP-1'");
    $h = $page();
    ok($words($h) && !$music($h), 'words (not ticked) notice shows, music (ticked) notice does not');
} finally {
    lh_stop($ctx);
}
echo "capture song page: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
