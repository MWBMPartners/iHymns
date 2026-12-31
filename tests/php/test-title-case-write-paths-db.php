<?php

declare(strict_types=1);

/**
 * iHymns — Title Case on each way of saving a title, with a real database (#2544)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: saves titles the ways a person or a program does, then reads the database
 * to see what was really stored. Plan: docs/plans/title-case-song-titles.md sec. 8.
 *
 * Needs IHYMNS_TEST_DSN. Without it, says NOT RUN.
 *   php tests/php/test-title-case-write-paths-db.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, mixed $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : ' - ' . (is_string($detail) ? $detail : json_encode($detail))) . "\n";
}

$ctx = lh_boot('ihymns_t2544_title_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });

$d = $ctx['dsn'];
define('DB_HOST', $d['h']); define('DB_PORT', $d['p']); define('DB_USER', $d['u']);
define('DB_PASS', $d['w']); define('DB_NAME', $ctx['dbName']);
$inc = $ctx['repo'] . '/appWeb/public_html/includes/';
$token = lh_seed($ctx)['token'];
$db = $ctx['db'];
/* schema.sql carries no seed rows; works need their id counter. */
$db->query("INSERT IGNORE INTO tblIlyricsIdSequence (EntityType, Prefix) VALUES ('song', 'ILS'), ('work', 'ILW')");

/** One editor API call. */
function api2(array $ctx, string $token, string $action, ?array $body = null, string $query = ''): array
{
    $ch = curl_init($ctx['servers']['alpha'] . '/manage/editor/api2.php?action=' . $action . $query);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $headers = ['X-Requested-With: XMLHttpRequest', 'Authorization: Bearer ' . $token];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = (string)curl_exec($ch);
    $data = json_decode($raw, true);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'data' => is_array($data) ? $data : [], 'raw' => $raw];
}
function one(\mysqli $db, string $sql): ?string
{
    $row = $db->query($sql)->fetch_row();
    return $row === null ? null : (string)$row[0];
}
function titleOf(\mysqli $db, string $id): ?string { return one($db, "SELECT Title FROM tblSongs WHERE SongId = '{$id}'"); }
function tickOf(\mysqli $db, string $id): ?string { return one($db, "SELECT TitleAsTyped FROM tblSongs WHERE SongId = '{$id}'"); }

echo "New song\n";
$r = api2($ctx, $token, 'create_song', ['songbook' => 'CP', 'title' => 'AMAZING GRACE (HOW SWEET THE SOUND)']);
$a = (string)($r['data']['songId'] ?? '');
chk('create_song converts', $a !== '' && titleOf($db, $a) === 'Amazing Grace (How Sweet the Sound)', [$r['status'], $r['raw']]);
$r = api2($ctx, $token, 'create_song', ['songbook' => 'CP', 'title' => 'i AM the bread OF life', 'titleAsTyped' => true]);
$t = (string)($r['data']['songId'] ?? '');
chk('create_song keeps a ticked title and stores the tick', titleOf($db, $t) === 'i AM the bread OF life' && tickOf($db, $t) === '1', $r['raw']);

echo "First Save of a draft\n";
$r = api2($ctx, $token, 'create_song_from_draft', ['songbook' => 'CP', 'title' => 'the lord of the dance', 'snapshot' => ['metadata' => ['Title' => 'the lord of the dance', 'Language' => 'en']]]);
$dr = (string)($r['data']['songId'] ?? '');
chk('the draft title is converted, and the snapshot does not undo it', $dr !== '' && titleOf($db, $dr) === 'The Lord of the Dance', [$r['status'], $r['raw']]);
$r = api2($ctx, $token, 'create_song_from_draft', ['songbook' => 'CP', 'title' => 'DIOS DE AMOR', 'snapshot' => ['song' => ['Language' => 'es']]]);
$es = (string)($r['data']['songId'] ?? '');
chk('a Spanish draft uses the Spanish list', titleOf($db, $es) === 'Dios de Amor', [titleOf($db, $es), $r['raw']]);

$r = api2($ctx, $token, 'create_song_from_draft', ['songbook' => 'CP', 'title' => 'my DRAFT of it', 'titleAsTyped' => true, 'snapshot' => ['song' => []]]);
$kd = (string)($r['data']['songId'] ?? '');
chk('a ticked draft is kept as typed', titleOf($db, $kd) === 'my DRAFT of it' && tickOf($db, $kd) === '1', $r['raw']);

echo "The Title field\n";
$r = api2($ctx, $token, 'metadata_field_update', ['songId' => $a, 'field' => 'title', 'value' => 'holy, holy, holy']);
chk('a title edit converts', titleOf($db, $a) === 'Holy, Holy, Holy', [$r['status'], $r['raw']]);
chk('the answer says what was typed', ($r['data']['typed'] ?? null) === 'holy, holy, holy', $r['raw']);
$r = api2($ctx, $token, 'metadata_field_update', ['songId' => $t, 'field' => 'title', 'value' => 'abide WITH me']);
chk('a ticked song keeps a later edit as typed', titleOf($db, $t) === 'abide WITH me', [$r['status'], $r['raw']]);

$r = api2($ctx, $token, 'metadata_field_update', ['songId' => $es, 'field' => 'language', 'value' => 'en']);
chk('a new language offers the other title and changes nothing', ($r['data']['titleSuggestion'] ?? null) === 'Dios De Amor' && titleOf($db, $es) === 'Dios de Amor', $r['raw']);
$r = api2($ctx, $token, 'metadata_field_update', ['songId' => $dr, 'field' => 'language', 'value' => 'cy']);
chk('the offer is in the answer', ($r['data']['titleSuggestion'] ?? null) !== null && titleOf($db, $dr) === 'The Lord of the Dance', $r['raw']);

echo "Whole-song save\n";
$db->query("UPDATE tblSongs SET Title = 'an old lower title' WHERE SongId = 'CP-1'");
$save = ['id' => 'CP-1', 'title' => 'an old lower title', 'songbook' => 'CP', 'number' => 1, 'language' => 'en', 'components' => []];
$r = api2($ctx, $token, 'save_song', $save);
chk('an unchanged stored title is not touched', $r['status'] === 200 && titleOf($db, 'CP-1') === 'an old lower title', [$r['status'], $r['raw'], titleOf($db, 'CP-1')]);
$r = api2($ctx, $token, 'save_song', ['title' => 'a new lower title'] + $save);
chk('a changed title is converted', titleOf($db, 'CP-1') === 'A New Lower Title', [$r['status'], $r['raw']]);
chk('the answer carries the saved title', ($r['data']['title'] ?? null) === 'A New Lower Title', $r['raw']);

echo "Revision restore\n";
$db->query("UPDATE tblSongs SET Title = 'kept just so' WHERE SongId = 'CP-2'");
api2($ctx, $token, 'metadata_field_update', ['songId' => 'CP-2', 'field' => 'copyright', 'value' => 'x']);
$rev = (int)one($db, "SELECT Id FROM tblSongRevisions WHERE SongId = 'CP-2' ORDER BY Id DESC LIMIT 1");
api2($ctx, $token, 'metadata_field_update', ['songId' => 'CP-2', 'field' => 'title', 'value' => 'something else']);
$r = api2($ctx, $token, 'revision_restore', ['revisionId' => $rev, 'songId' => 'CP-2']);
chk('restore puts back exactly what was stored', titleOf($db, 'CP-2') === 'kept just so', [$rev, $r['status'], $r['raw'], titleOf($db, 'CP-2')]);

echo "Alternative titles\n";
$r = api2($ctx, $token, 'song_alt_title_add', ['songId' => $a, 'title' => 'the other name of it']);
chk('an alternative title converts', one($db, "SELECT Title FROM tblSongAlternativeTitles WHERE SongId = '{$a}'") === 'The Other Name of It', $r['raw']);

echo "Works\n";
$r = lh_call($ctx, 'alpha', 'admin_work_create', ['bearer' => $token, 'body' => ['title' => 'the song of songs', 'slug' => 'song-of-songs']]);
chk('a work added by the API converts', one($db, "SELECT Title FROM tblWorks WHERE Slug = 'song-of-songs'") === 'The Song of Songs', [$r['status'], $r['raw']]);
$wid = (int)one($db, "SELECT Id FROM tblWorks WHERE Slug = 'song-of-songs'");
/* TuneName '' : the API update of a work whose tune name is NULL fails today, before any title is saved (not part of #2544). */
$db->query("UPDATE tblWorks SET TuneName = '' WHERE Id = {$wid}");
$r = lh_call($ctx, 'alpha', 'admin_work_update', ['bearer' => $token, 'body' => ['id' => $wid, 'title' => 'ALL my heart', 'slug' => 'song-of-songs', 'titleAsTyped' => true]]);
chk('a ticked work keeps its capitals', one($db, "SELECT Title FROM tblWorks WHERE Id = {$wid}") === 'ALL my heart', [$r['status'], $r['raw']]);
require_once $inc . 'db_mysql.php';
require_once $inc . 'work_admin.php';
$w = workFindOrCreateByTitle(getDbMysqli(), 'joy to the world', 'en');
chk('a work found-or-created converts', one($db, "SELECT Title FROM tblWorks WHERE Id = " . (int)($w['id'] ?? 0)) === 'Joy to the World', $w);

echo "Lyrics ingest\n";
require_once $inc . 'lyrics_ingest.php';
$id = lyricsIngest_createSong(getDbMysqli(), ['title' => 'WHAT A FRIEND WE HAVE IN JESUS', 'language' => 'en']);
chk('ingest converts when it creates', titleOf($db, $id) === 'What a Friend We Have in Jesus', titleOf($db, $id));

echo "Imports\n";
require_once $inc . 'song_importers.php';
function ihymnsDoc(array $titles): string
{
    $songs = [];
    foreach ($titles as $n => [$title, $extra]) {
        $songs[] = $extra + ['id' => 'IMP-' . str_pad((string)($n + 1), 4, '0', STR_PAD_LEFT), 'number' => $n + 1, 'title' => $title,
            'songbook' => 'IMP', 'songbookName' => 'Imported', 'language' => 'en', 'writers' => [], 'composers' => [],
            'copyright' => '', 'ccli' => '', 'verified' => false, 'lyricsPublicDomain' => false, 'musicPublicDomain' => false,
            'hasAudio' => false, 'hasSheetMusic' => false,
            'components' => [['type' => 'verse', 'number' => 1, 'lines' => ['words of song ' . $n]]]];
    }
    return (string)json_encode(['meta' => ['generatedAt' => '2026-01-01T00:00:00Z', 'generatorVersion' => '1', 'totalSongs' => count($songs), 'totalSongbooks' => 1],
        'songbooks' => [['id' => 'IMP', 'name' => 'Imported', 'songCount' => count($songs)]], 'songs' => $songs]);
}
$doc = ihymnsDoc([['ROCK OF AGES', []], ['my OWN capitals', ['titleAsTyped' => true]], ['Already Right', []]]);
_bulkImport_dedupeMode('off');
_bulkImport_dryRun(true);
$preview = _bulkImport_withSkipReport(_bulkImport_processIHymnsJson($doc, 'x.json'));
chk('the preview counts the titles it would change', ($preview['titles_recased'] ?? null) === 1, $preview);
chk('the preview lists typed and saved', str_contains(json_encode($preview, JSON_UNESCAPED_UNICODE), 'ROCK OF AGES → Rock of Ages'), $preview);
chk('the preview writes nothing', titleOf($db, 'IMP-0001') === null);
_bulkImport_dryRun(false);
_bulkImport_dedupeMode('off');
$sum = _bulkImport_withSkipReport(_bulkImport_processIHymnsJson($doc, 'x.json'));
chk('iHymns import converts', titleOf($db, 'IMP-0001') === 'Rock of Ages', [titleOf($db, 'IMP-0001'), $sum]);
chk('iHymns import keeps a ticked title and its tick', titleOf($db, 'IMP-0002') === 'my OWN capitals' && tickOf($db, 'IMP-0002') === '1', titleOf($db, 'IMP-0002'));
chk('the report counts one changed title', ($sum['titles_recased'] ?? null) === 1, $sum);
_bulkImport_dedupeMode('off');
$again = _bulkImport_withSkipReport(_bulkImport_processIHymnsJson($doc, 'x.json'));
chk('importing again skips them as existing and reports no change', ($again['songs_created'] ?? null) === 0 && ($again['titles_recased'] ?? null) === 0, $again);
_bulkImport_dedupeMode('off');
$sum = _bulkImport_processChordPro("{title: BLESSED ASSURANCE}\n{number: 7}\nBlessed assurance, Jesus is mine\n", 'OTHER (Other Book)/007 (OTHER) - BLESSED ASSURANCE.cho');
chk('a ChordPro import converts too', one($db, "SELECT COUNT(*) FROM tblSongs WHERE BINARY Title = 'Blessed Assurance'") === '1', $sum);

echo "Export carries the tick\n";
api2($ctx, $token, 'song_alt_title_add', ['songId' => 'IMP-0003', 'title' => 'ONE of MINE', 'titleAsTyped' => true]);
$r = api2($ctx, $token, 'ihymns_export', null, '&abbr=IMP');
$byTitle = array_column($r['data']['document']['songs'] ?? [], null, 'title');
chk('the ticked song is marked', ($byTitle['my OWN capitals']['titleAsTyped'] ?? null) === true, substr($r['raw'], 0, 600));
chk('a ticked alternative title is marked', ($byTitle['Already Right']['alternativeTitles'][0]['titleAsTyped'] ?? null) === true, $byTitle['Already Right'] ?? null);
$db->query("DELETE FROM tblSongs WHERE SongId = 'IMP-0003'");
$db->query("DELETE FROM tblSongAlternativeTitles WHERE SongId = 'IMP-0003'");
_bulkImport_dedupeMode('off');
_bulkImport_processIHymnsJson((string)json_encode($r['data']['document']), 'IMP.ihymns.json');
chk('importing the export again keeps both ticked titles', titleOf($db, 'IMP-0002') === 'my OWN capitals'
    && one($db, "SELECT Title FROM tblSongAlternativeTitles WHERE SongId = 'IMP-0003' AND TitleAsTyped = 1") === 'ONE of MINE');
chk('the others are not', isset($byTitle['Rock of Ages']) && !array_key_exists('titleAsTyped', $byTitle['Rock of Ages']));

echo "A site that has not run the database card\n";
foreach (['tblSongs', 'tblSongAlternativeTitles', 'tblWorks'] as $table) {
    $db->query("ALTER TABLE {$table} DROP COLUMN TitleAsTyped");
}
$r = api2($ctx, $token, 'create_song', ['songbook' => 'CP', 'title' => 'still converted here']);
$n = (string)($r['data']['songId'] ?? '');
chk('a new song is still converted', titleOf($db, $n) === 'Still Converted Here', [$r['status'], $r['raw']]);
$r = api2($ctx, $token, 'create_song', ['songbook' => 'CP', 'title' => 'x y', 'titleAsTyped' => true]);
chk('asking to keep capitals answers 409', $r['status'] === 409, [$r['status'], $r['raw']]);
$r = api2($ctx, $token, 'metadata_field_update', ['songId' => $n, 'field' => 'title', 'value' => 'again and again']);
chk('a title edit still works', titleOf($db, $n) === 'Again and Again', [$r['status'], $r['raw']]);
$r = api2($ctx, $token, 'create_song_from_draft', ['songbook' => 'CP', 'title' => 'a draft without the card']);
chk('a draft still saves', titleOf($db, (string)($r['data']['songId'] ?? '')) === 'A Draft Without the Card', [$r['status'], $r['raw']]);
$r = api2($ctx, $token, 'ihymns_export', null, '&abbr=IMP');
chk('export still works', $r['status'] === 200 && isset($r['data']['document']['songs']), [$r['status'], substr($r['raw'], 0, 300)]);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
