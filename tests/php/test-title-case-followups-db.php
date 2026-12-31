<?php

declare(strict_types=1);

/**
 * iHymns — faults found by an independent check of the Title Case work (#2544)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: saves, copies, tidies and undoes titles in a throwaway database, in the
 * awkward situations the first tests did not try: somebody else saving at the
 * same moment, two titles that would become the same, a song that has moved,
 * works in other languages.
 *
 * Needs IHYMNS_TEST_DSN. Without it, says NOT RUN.
 *   php tests/php/test-title-case-followups-db.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, mixed $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : ' - ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_UNICODE))) . "\n";
}

$ctx = lh_boot('ihymns_t2544_more_' . getmypid());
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

function api2(array $ctx, string $token, string $action, array $body): array
{
    $ch = curl_init($ctx['servers']['alpha'] . '/manage/editor/api2.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', 'Authorization: Bearer ' . $token, 'Content-Type: application/json']]);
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

$post = static fn(string $action, array $body): array => lh_call($ctx, 'alpha', $action, ['bearer' => $token, 'body' => $body]);
$list = static function (string $songbook = '') use ($ctx, $token): array {
    $r = lh_call($ctx, 'alpha', 'admin_title_cleanup', ['bearer' => $token, 'query' => $songbook === '' ? '' : '&songbook=' . $songbook]);
    return $r['data']['titles'] ?? [];
};
$pick = static fn(array $rows): array => array_map(static fn(array $t): array => ['kind' => $t['kind'], 'id' => $t['id'], 'check' => $t['check']], array_values($rows));
$clear = static fn(array $rows): array => array_filter($rows, static fn(array $t): bool => $t['doubt'] === null);

echo "A save made while a batch is running is not overwritten\n";
$db->query("UPDATE tblSongs SET Title = 'first one', Language = 'en' WHERE SongId = 'CP-1'");
$db->query("UPDATE tblSongs SET Title = 'second one', Language = 'en' WHERE SongId = 'CP-2'");
$db->begin_transaction();
$db->query("SELECT 1 FROM tblSongs WHERE SongId = 'CP-1' FOR UPDATE")->fetch_row();   /* holds the batch up */
$ch = curl_init($ctx['servers']['alpha'] . '/api.php?action=admin_title_cleanup_apply');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
    CURLOPT_POSTFIELDS => json_encode(['songbook' => 'CP', 'confirm' => 'CP', 'items' => [
        ['kind' => 'song', 'id' => 'CP-1', 'check' => md5('first one')], ['kind' => 'song', 'id' => 'CP-2', 'check' => md5('second one')]]]),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest', 'Authorization: Bearer ' . $token]]);
$mh = curl_multi_init();
curl_multi_add_handle($mh, $ch);
$started = microtime(true);
do { curl_multi_exec($mh, $running); usleep(20000); } while ($running && microtime(true) - $started < 2);
$other = new \mysqli($d['h'], $d['u'], $d['w'], $ctx['dbName'], (int)$d['p']);
$other->query("UPDATE tblSongs SET Title = 'Edited By A Person' WHERE SongId = 'CP-2'");
$db->commit();
do { curl_multi_exec($mh, $running); usleep(20000); } while ($running);
$answer = json_decode((string)curl_multi_getcontent($ch), true);
chk('the edit made meanwhile is kept', titleOf($db, 'CP-2') === 'Edited By A Person', [titleOf($db, 'CP-2'), $answer]);
chk('the other title is changed and the edited one reported as left', titleOf($db, 'CP-1') === 'First One' && ($answer['changed'] ?? 0) === 1 && ($answer['skipped'] ?? 0) === 1, $answer);

echo "Two other titles that would become the same\n";
$db->query("INSERT INTO tblSongAlternativeTitles (SongId, Title) VALUES ('CP-1', 'sweet  sound'), ('CP-1', 'Sweet Sound')");
$db->query("UPDATE tblSongs SET Title = 'a clear one' WHERE SongId = 'CP-3'");
$r = $post('admin_title_cleanup_apply', ['songbook' => 'CP', 'confirm' => 'CP', 'items' => $pick($clear($list('CP')))]);
chk('the batch is not lost', $r['status'] === 200 && titleOf($db, 'CP-3') === 'A Clear One', [$r['status'], $r['raw']]);
chk('the one that clashes is named', ($r['data']['clashes'][0]['title'] ?? null) === 'sweet  sound', $r['raw']);
chk('and left as it was', one($db, "SELECT COUNT(*) FROM tblSongAlternativeTitles WHERE BINARY Title = 'sweet  sound'") === '1');
$db->query("DELETE FROM tblSongAlternativeTitles WHERE SongId = 'CP-1'");

echo "Undo after a song has moved, and the button afterwards\n";
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name) VALUES ('MV', 'Moved')");
$db->query("UPDATE tblSongs SET Title = 'will move' WHERE SongId = 'CP-2'");
$db->query("UPDATE tblSongs SET Title = 'will be edited' WHERE SongId = 'CP-3'");
$r = $post('admin_title_cleanup_apply', ['songbook' => 'CP', 'confirm' => 'CP', 'items' => $pick($clear($list('CP')))]);
$batch = (string)($r['data']['batch'] ?? '');
$m = api2($ctx, $token, 'metadata_field_update', ['songId' => 'CP-2', 'field' => 'songbook', 'value' => 'MV']);
chk('(the song moved)', $m['status'] === 200 && titleOf($db, 'CP-2') === null, $m['raw']);
$db->query("UPDATE tblSongs SET Title = 'Edited Since' WHERE SongId = 'CP-3'");
$r = $post('admin_title_cleanup_undo', ['batch' => $batch]);
chk('a moved song is "not found", not "edited"', ($r['data']['notFound'] ?? null) === 1 && ($r['data']['leftAlone'] ?? null) === 1, $r['raw']);
$page = lh_page($ctx, 'alpha', '/manage/data-cleanup.php', ['cookie' => $token]);
chk('a batch with nothing left to put back has no Undo button', !str_contains($page['raw'], 'value="' . $batch . '"'), $page['status']);
chk('the page says that titles with no language set are included, every word capitalised (D-233)', str_contains($page['raw'], 'A title with no language set has a capital on every word'));

echo "A duplicate keeps the ticks\n";
$r = api2($ctx, $token, 'create_song', ['songbook' => 'CP', 'title' => 'i AM kept', 'titleAsTyped' => true]);
$k = (string)($r['data']['songId'] ?? '');
api2($ctx, $token, 'song_alt_title_add', ['songId' => $k, 'title' => 'alt kept low', 'titleAsTyped' => true]);
$r = api2($ctx, $token, 'duplicate_song', ['sourceId' => $k]);
$dup = (string)($r['data']['songId'] ?? '');
chk('the copy keeps the tick on its other title', $dup !== '' && one($db, "SELECT TitleAsTyped FROM tblSongAlternativeTitles WHERE SongId = '{$dup}'") === '1', $r['raw']);

echo "A work takes its language from its songs\n";
$song = $db->prepare("INSERT INTO tblSongs (SongId, SongbookAbbr, Number, Title, Language) VALUES (?, 'CP', ?, ?, ?)");
foreach ([['CP-91', 91, 'Ein feste Burg', 'de'], ['CP-92', 92, 'Santo', 'es'], ['CP-93', 93, 'Holy', 'en'], ['CP-94', 94, 'Santo Santo', 'spa']] as $s) {
    $song->bind_param('siss', $s[0], $s[1], $s[2], $s[3]);
    $song->execute();
}
$work = static function (string $title, array $songs) use ($db): int {
    static $n = 0;
    $n++;
    $db->query("INSERT INTO tblWorks (Title, Slug) VALUES ('" . $db->real_escape_string($title) . "', 'w{$n}')");
    $id = (int)$db->insert_id;
    foreach ($songs as $sid) { $db->query("INSERT INTO tblWorkSongs (WorkId, SongId) VALUES ({$id}, '{$sid}')"); }
    return $id;
};
$german = $work('ein feste burg ist unser gott', ['CP-91', 'CP-93']);
$spanish = $work('santo de israel', ['CP-92', 'CP-94']);
$english = $work('holy de holy', ['CP-93']);
$mixed = $work('mixed de one', ['CP-92', 'CP-93']);
$none = $work('nobody de knows', []);
$works = array_column(array_filter($list(), static fn(array $t): bool => $t['kind'] === 'work'), null, 'id');
chk('a work with a German song is not listed', !isset($works[(string)$german]), $works[(string)$german] ?? null);
chk('a work of Spanish songs uses the Spanish rule', ($works[(string)$spanish]['new'] ?? null) === 'Santo de Israel' && $works[(string)$spanish]['doubt'] !== null, $works[(string)$spanish] ?? null);
chk('a work of English songs is a clear change', isset($works[(string)$english]) && $works[(string)$english]['doubt'] === null, $works[(string)$english] ?? null);
chk('a mixed work is doubtful', ($works[(string)$mixed]['doubt'] ?? null) !== null, $works[(string)$mixed] ?? null);
chk('a work with no songs has no language set, so it is a clear change (D-233)', isset($works[(string)$none]) && $works[(string)$none]['doubt'] === null && $works[(string)$none]['new'] === 'Nobody De Knows', $works[(string)$none] ?? null);
$db->query("UPDATE tblWorks SET TuneName = '' WHERE Id IN ({$german}, {$spanish})");
$r = $post('admin_work_update', ['id' => $german, 'title' => 'nun danket alle Gott', 'slug' => 'w1']);
chk('renaming a work of German songs keeps the words as typed', one($db, "SELECT Title FROM tblWorks WHERE Id = {$german}") === 'nun danket alle Gott', $r['raw']);
$r = $post('admin_work_update', ['id' => $spanish, 'title' => 'rey de reyes', 'slug' => 'w2']);
chk('renaming a work of Spanish songs uses the Spanish rule', one($db, "SELECT Title FROM tblWorks WHERE Id = {$spanish}") === 'Rey de Reyes', $r['raw']);
$r = api2($ctx, $token, 'song_work_set', ['songId' => 'CP-91', 'title' => 'wir pflügen und wir streuen']);
chk('a work made from a German song keeps the words', one($db, "SELECT COUNT(*) FROM tblWorks WHERE BINARY Title = 'wir pflügen und wir streuen'") === '1', [$r['status'], $r['raw']]);

echo "A new song in another language\n";
$draft = static fn(string $title, string $language): array => api2($ctx, $token, 'create_song_from_draft',
    ['songbook' => 'CP', 'title' => $title, 'snapshot' => ['song' => ['Language' => $language]]]);
$r = $draft('Großer Gott, wir loben dich', 'deu');
chk('a German draft is kept as typed', titleOf($db, (string)($r['data']['songId'] ?? '')) === 'Großer Gott, wir loben dich', $r['raw']);
$r = $draft('a title', 'not a language');
chk('a language that cannot be read is refused', $r['status'] === 422 && ($r['data']['reason'] ?? '') === 'language_invalid', [$r['status'], $r['raw']]);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
