<?php

declare(strict_types=1);

/**
 * iHymns - one Work from a song's ISWC and CCLI number, with a real database (#2604)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: enters the numbers the ways a person or a program does (the editor, an
 * import, a copy between linked songs), then reads the database to see which
 * Works really exist. Plan: docs/plans/work-from-identifiers.md.
 *
 * Needs IHYMNS_TEST_DSN. Without it, says NOT RUN.
 *   php tests/php/test-work-from-identifiers-db.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, mixed $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : ' - ' . (is_string($detail) ? $detail : json_encode($detail))) . "\n";
}

$ctx = lh_boot('ihymns_t2604_work_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });

$d = $ctx['dsn'];
define('DB_HOST', $d['h']); define('DB_PORT', $d['p']); define('DB_USER', $d['u']);
define('DB_PASS', $d['w']); define('DB_NAME', $ctx['dbName']);
$token = lh_seed($ctx)['token'];
$db = $ctx['db'];
$db->query("INSERT IGNORE INTO tblIlyricsIdSequence (EntityType, Prefix) VALUES ('song', 'ILS'), ('work', 'ILW')");

/** One editor API request, prepared. */
function api2Handle(array $ctx, string $token, string $action, ?array $body, string $channel = 'alpha', array $multipart = []): \CurlHandle
{
    $ch = curl_init($ctx['servers'][$channel] . '/manage/editor/api2.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $headers = ['X-Requested-With: XMLHttpRequest', 'Authorization: Bearer ' . $token];
    if ($multipart) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart);
    } elseif ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    return $ch;
}
function answerOf(\CurlHandle $ch, string $raw): array
{
    $data = json_decode($raw, true);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'data' => is_array($data) ? $data : [], 'raw' => $raw];
}
function api2(array $ctx, string $token, string $action, ?array $body = null, array $multipart = []): array
{
    $ch = api2Handle($ctx, $token, $action, $body, 'alpha', $multipart);
    return answerOf($ch, (string)curl_exec($ch));
}

/** Send a request while this process holds a transaction open, then commit it. */
function whileHolding(\mysqli $db, \CurlHandle $ch, string ...$sql): array
{
    $db->begin_transaction();
    foreach ($sql as $one) { $db->query($one); }
    $multi = curl_multi_init();
    curl_multi_add_handle($multi, $ch);
    $until = microtime(true) + 2.0;
    do { curl_multi_exec($multi, $running); curl_multi_select($multi, 0.1); } while ($running && microtime(true) < $until);
    $db->commit();
    $until = microtime(true) + 30.0;
    do { curl_multi_exec($multi, $running); curl_multi_select($multi, 0.1); } while ($running && microtime(true) < $until);
    $answer = answerOf($ch, (string)curl_multi_getcontent($ch));
    curl_multi_remove_handle($multi, $ch);
    return $answer;
}

function rows(\mysqli $db, string $sql): array { return $db->query($sql)->fetch_all(MYSQLI_ASSOC); }

/** Empty the Works and songs between cases, keeping the one song book. */
function fresh(\mysqli $db): void
{
    foreach (['tblWorkSongs', 'tblWorks', 'tblSongLinks', 'tblSongs'] as $t) { $db->query("DELETE FROM `{$t}`"); }
}
function song(\mysqli $db, string $id, int $n): string
{
    $db->query("INSERT INTO `tblSongs` (`SongId`, `SongbookAbbr`, `Number`, `Title`, `Language`) VALUES ('{$id}', 'CP', {$n}, 'Hymn {$n}', 'en')");
    return $id;
}
function work(\mysqli $db, string $title, ?string $iswc, ?string $ccli, ?int $parent = null): int
{
    $stmt = $db->prepare('INSERT INTO `tblWorks` (`Title`, `Slug`, `Iswc`, `Ccli`, `ParentWorkId`) VALUES (?, ?, ?, ?, ?)');
    $slug = strtolower(str_replace(' ', '-', $title));
    $stmt->bind_param('ssssi', $title, $slug, $iswc, $ccli, $parent);
    $stmt->execute();
    return (int)$db->insert_id;
}
/** Every Work as "ISWC|CCLI|parentId|songs". */
function works(\mysqli $db): array
{
    $out = [];
    foreach (rows($db, 'SELECT `w`.`Id`, `w`.`Iswc`, `w`.`Ccli`, `w`.`ParentWorkId`,
            (SELECT GROUP_CONCAT(`SongId` ORDER BY `SongId`) FROM `tblWorkSongs` `s` WHERE `s`.`WorkId` = `w`.`Id`) AS `Songs`
          FROM `tblWorks` `w` ORDER BY `w`.`Id`') as $r) {
        $out[(int)$r['Id']] = ($r['Iswc'] ?? '') . '|' . ($r['Ccli'] ?? '') . '|' . ($r['ParentWorkId'] ?? '') . '|' . ($r['Songs'] ?? '');
    }
    return $out;
}
function set(array $ctx, string $token, string $songId, string $field, string $value): array
{
    return api2($ctx, $token, 'metadata_field_update', ['songId' => $songId, 'field' => $field, 'value' => $value]);
}

const ISWC_A = 'T-000.000.001-0';
const ISWC_B = 'T-000.000.002-1';
const CCLI_A = '1111111';
const CCLI_B = '2222222';
$both = ISWC_A . '|' . CCLI_A . '||';

echo "a new song with both numbers (first Save of a draft)\n";
fresh($db);
$r = api2($ctx, $token, 'create_song_from_draft', ['songbook' => 'CP', 'title' => 'Brand New', 'snapshot' => ['song' => ['Ccli' => CCLI_A, 'Iswc' => ISWC_A]]]);
$new = (string)($r['data']['songId'] ?? '');
chk('one Work with both, made by that one request', array_values(works($db)) === [$both . $new], [$r['raw'], works($db)]);
$again = api2($ctx, $token, 'song_work_autolink', ['songId' => $new]);
chk('the browser asking again changes nothing', array_values(works($db)) === [$both . $new] && ($again['data']['filled'] ?? null) === false && ($again['data']['created'] ?? null) === false, $again['raw']);

echo "an existing song, both in one Save\n";
fresh($db); song($db, 'CP-1', 1);
$r = api2($ctx, $token, 'save_song', ['id' => 'CP-1', 'title' => 'Hymn 1', 'songbook' => 'CP', 'number' => 1, 'language' => 'en', 'ccli' => CCLI_A, 'iswc' => ISWC_A, 'components' => []]);
chk('one Work with both', array_values(works($db)) === [$both . 'CP-1'], [$r['raw'], works($db)]);

echo "ISWC in one Save, CCLI in the next, and the other way round\n";
fresh($db); song($db, 'CP-1', 1);
set($ctx, $token, 'CP-1', 'iswc', ISWC_A);
$r = set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
chk('ISWC first: one Work with both', array_values(works($db)) === [$both . 'CP-1'], [$r['raw'], works($db)]);
chk('the change is written to the activity log', (int)$db->query("SELECT COUNT(*) FROM `tblActivityLog` WHERE `Action` = 'work.identifier_update'")->fetch_row()[0] > 0);
fresh($db); song($db, 'CP-1', 1);
set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
$r = set($ctx, $token, 'CP-1', 'iswc', ISWC_A);
chk('CCLI first: one Work with both', array_values(works($db)) === [$both . 'CP-1'], [$r['raw'], works($db)]);

echo "a Work already holds one of the numbers\n";
fresh($db); song($db, 'CP-1', 1);
$w = work($db, 'Has Iswc', ISWC_A, null);
set($ctx, $token, 'CP-1', 'iswc', ISWC_A);
set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
chk('only the ISWC: the CCLI number is filled in', works($db) === [$w => $both . 'CP-1'], works($db));
fresh($db); song($db, 'CP-1', 1);
$w = work($db, 'Has Ccli', null, CCLI_A);
set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
set($ctx, $token, 'CP-1', 'iswc', ISWC_A);
chk('only the CCLI number: the ISWC is filled in', works($db) === [$w => $both . 'CP-1'], works($db));
fresh($db); song($db, 'CP-1', 1);
$i = work($db, 'Iswc Work', ISWC_A, null);
$c = work($db, 'Ccli Work', null, CCLI_A);
set($ctx, $token, 'CP-1', 'iswc', ISWC_A);
$r = set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
chk('each on its own Work: nothing joined, the song stays where it was', works($db) === [$i => ISWC_A . '|||CP-1', $c => '|' . CCLI_A . '||'], works($db));
chk('...with a plain warning', str_contains((string)($r['data']['workAutolink']['conflict'] ?? ''), 'two different works'), $r['raw']);
fresh($db); song($db, 'CP-1', 1);
$w = work($db, 'Has Both', ISWC_A, CCLI_A);
set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
set($ctx, $token, 'CP-1', 'iswc', ISWC_A);
chk('one Work has both: it is used', works($db) === [$w => $both . 'CP-1'], works($db));
fresh($db); song($db, 'CP-1', 1); song($db, 'CP-2', 2);
set($ctx, $token, 'CP-1', 'iswc', ISWC_A); set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
api2($ctx, $token, 'save_song', ['id' => 'CP-2', 'title' => 'Hymn 2', 'songbook' => 'CP', 'number' => 2, 'language' => 'en', 'ccli' => CCLI_B, 'iswc' => ISWC_A, 'components' => []]);
$now = array_values(works($db));
$first = (int)array_key_first(works($db));
chk('the same ISWC with another CCLI number: a child', $now === [$both . 'CP-1', '|' . CCLI_B . "|{$first}|CP-2"], works($db));
fresh($db); song($db, 'CP-1', 1);
$w = work($db, 'Other Iswc', ISWC_B, CCLI_A);
$db->query("UPDATE `tblSongs` SET `Iswc` = '" . ISWC_A . "' WHERE `SongId` = 'CP-1'");
$r = set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
chk('the same CCLI number but a different ISWC: no Work changed or made', works($db) === [$w => ISWC_B . '|' . CCLI_A . '||CP-1'], works($db));
chk('...with a plain warning', str_contains((string)($r['data']['workAutolink']['conflict'] ?? ''), 'Nothing was changed'), $r['raw']);

echo "a mistyped number, then corrected\n";
fresh($db); song($db, 'CP-1', 1);
set($ctx, $token, 'CP-1', 'iswc', ISWC_A);
set($ctx, $token, 'CP-1', 'ccli', CCLI_B);
$r = set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
chk('CCLI: one Work, the right number', array_values(works($db)) === [$both . 'CP-1'], [$r['raw'], works($db)]);
fresh($db); song($db, 'CP-1', 1);
set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
set($ctx, $token, 'CP-1', 'iswc', ISWC_B);
$r = set($ctx, $token, 'CP-1', 'iswc', ISWC_A);
chk('ISWC: one Work, the right number', array_values(works($db)) === [$both . 'CP-1'], [$r['raw'], works($db)]);
fresh($db); song($db, 'CP-1', 1); song($db, 'CP-2', 2);
set($ctx, $token, 'CP-1', 'ccli', CCLI_B);
set($ctx, $token, 'CP-2', 'ccli', CCLI_B);
set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
chk('a shared Work is left alone: number and songs', array_values(works($db)) === ['|' . CCLI_B . '||CP-1,CP-2'], works($db));

echo "a Work's number corrected by hand is not put back by a later save\n";
$wholeSave = static fn(string $iswc, string $ccli): array => api2($ctx, $token, 'save_song', ['id' => 'CP-1', 'title' => 'Hymn 1, comma', 'songbook' => 'CP', 'number' => 1, 'language' => 'en', 'ccli' => $ccli, 'iswc' => $iswc, 'components' => []]);
fresh($db); song($db, 'CP-1', 1);
set($ctx, $token, 'CP-1', 'iswc', ISWC_B);
$db->query("UPDATE `tblWorks` SET `Iswc` = '" . ISWC_A . "'");
$r = set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
chk('one field added: nothing changed, one Work', array_values(works($db)) === [ISWC_A . '|||CP-1'], [$r['raw'], works($db)]);
chk('...and it says so', str_contains((string)($r['data']['workAutolink']['conflict'] ?? ''), 'Nothing was changed'), $r['raw']);
$r = $wholeSave(ISWC_B, CCLI_A);
chk('the whole-song save: nothing changed', array_values(works($db)) === [ISWC_A . '|||CP-1'], [$r['raw'], works($db)]);
$r = api2($ctx, $token, 'song_work_autolink', ['songId' => 'CP-1']);
chk('the browser asking: nothing changed', array_values(works($db)) === [ISWC_A . '|||CP-1'], [$r['raw'], works($db)]);

echo "a number mistyped as another Work's number, then put right\n";
$saveSong = static fn(string $iswc, string $ccli): array => api2($ctx, $token, 'save_song', ['id' => 'CP-1', 'title' => 'Hymn 1', 'songbook' => 'CP', 'number' => 1, 'language' => 'en', 'ccli' => $ccli, 'iswc' => $iswc, 'components' => []]);
$slips = [
    'CCLI slip onto a Work with both numbers' => [[ISWC_B, CCLI_B], 'ccli'],
    'CCLI slip onto a Work with a CCLI only'  => [[null, CCLI_B], 'ccli'],
    'ISWC slip'                               => [[ISWC_B, null], 'iswc'],
];
foreach ($slips as $what => [[$theirIswc, $theirCcli], $field]) {
    foreach (['one field', 'whole-song save'] as $how) {
        fresh($db); song($db, 'CP-1', 1);
        $saveSong(ISWC_A, CCLI_A);
        work($db, 'Theirs', $theirIswc, $theirCcli);
        $start = works($db);
        $wrong = $field === 'ccli' ? [ISWC_A, CCLI_B] : [ISWC_B, CCLI_A];
        if ($how === 'one field') {
            $r = set($ctx, $token, 'CP-1', $field, $field === 'ccli' ? CCLI_B : ISWC_B);
            $warning = (string)($r['data']['workAutolink']['conflict'] ?? '');
        } else {
            $r = $saveSong(...$wrong);
            $warning = (string)($r['data']['workWarning'] ?? '');
        }
        chk("{$what}, {$how}: nothing changes on the slip", works($db) === $start, [$r['raw'], works($db)]);
        chk('...the warning names both Works', str_contains($warning, "'Hymn 1'") && str_contains($warning, "'Theirs'"), $r['raw']);
        $asked = api2($ctx, $token, 'song_work_autolink', ['songId' => 'CP-1']);
        chk('...and the editor, asking, is told too', works($db) === $start && str_contains((string)($asked['data']['conflict'] ?? ''), "'Theirs'"), $asked['raw']);
        $r = $how === 'one field' ? set($ctx, $token, 'CP-1', $field, $field === 'ccli' ? CCLI_A : ISWC_A) : $saveSong(ISWC_A, CCLI_A);
        chk('...put right, all is as it started', works($db) === $start, [$r['raw'], works($db)]);
    }
}
chk('linking has deleted nothing', (int)$db->query("SELECT COUNT(*) FROM `tblActivityLog` WHERE `Action` = 'work.delete'")->fetch_row()[0] === 0);

echo "a retired Work address is not given to a new Work; the old backfill note does not block joining\n";
require_once $ctx['repo'] . '/appWeb/public_html/includes/work_pairs.php';
fresh($db); song($db, 'CP-1', 1);
$p = work($db, 'Old Hymn', ISWC_A, null);
$c = (int)work($db, 'Old Hymn Child', null, CCLI_A, $p);
$db->query("UPDATE `tblWorks` SET `Title` = 'Old Hymn' WHERE `Id` = {$c}");
$db->query("UPDATE `tblWorks` SET `Notes` = 'Auto-created from ISWC " . ISWC_A . " on 2026-05-01 by backfill task #942.' WHERE `Id` = {$p}");
$pairs = workPairsList($db);
chk('the automatic note does not block', count($pairs['exact']) === 1, $pairs);
$db->query("UPDATE `tblWorks` SET `Notes` = CONCAT(`Notes`, ' Also see the 1902 book.') WHERE `Id` = {$p}");
chk('...but anything added to it does', workPairsList($db)['exact'] === []);
$db->query("UPDATE `tblWorks` SET `Notes` = NULL WHERE `Id` = {$p}");
$joined = workPairJoin($db, $p, $c, null);
chk('joined', ($joined['ok'] ?? false) === true, $joined);
$r = lh_call($ctx, 'alpha', 'admin_work_create', ['bearer' => $token, 'body' => ['title' => 'Another', 'slug' => 'old-hymn']]);
chk('asking for the retired address is refused', $r['status'] === 409 && (int)$db->query("SELECT COUNT(*) FROM `tblWorks` WHERE `Slug` = 'old-hymn'")->fetch_row()[0] === 0, $r['raw']);
$r = lh_call($ctx, 'alpha', 'admin_work_update', ['bearer' => $token, 'body' => ['id' => $c, 'title' => 'Old Hymn', 'slug' => 'old-hymn']]);
chk('...and so is renaming a Work onto it', $r['status'] === 409, $r['raw']);

echo "filed by hand in a Work with no numbers; a translation\n";
fresh($db); song($db, 'CP-1', 1);
$w = work($db, 'By Hand', null, null);
$db->query("INSERT INTO `tblWorkSongs` (`WorkId`, `SongId`) VALUES ({$w}, 'CP-1')");
set($ctx, $token, 'CP-1', 'iswc', ISWC_A);
set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
chk('the numbers go on that Work', works($db) === [$w => $both . 'CP-1'], works($db));
song($db, 'CP-2', 2);
set($ctx, $token, 'CP-2', 'iswc', ISWC_B); set($ctx, $token, 'CP-2', 'ccli', CCLI_B);
chk('a translation with its own numbers gets its own single Work', array_values(works($db)) === [$both . 'CP-1', ISWC_B . '|' . CCLI_B . '||CP-2'], works($db));

echo "an import\n";
fresh($db);
$xml = '<?xml version="1.0" encoding="UTF-8"?><song xmlns="http://openlyrics.info/namespace/2009/song" version="0.9">'
     . '<properties><titles><title>Imported Hymn</title></titles><ccliNo>' . CCLI_A . '</ccliNo>'
     . '<songbooks><songbook name="Test Book" entry="9"/></songbooks></properties>'
     . '<lyrics><verse name="v1"><lines>A line of a made-up hymn</lines></verse></lyrics></song>';
$file = tempnam(sys_get_temp_dir(), 'w2604');
file_put_contents($file, $xml);
$r = api2($ctx, $token, 'import_file', null, ['format' => 'auto', 'file' => new \CURLFile($file, 'application/xml', 'hymn.xml')]);
unlink($file);
$imported = (string)($db->query("SELECT `SongId` FROM `tblSongs` WHERE `Title` = 'Imported Hymn'")->fetch_row()[0] ?? '');
chk('the import files the song in a Work', $imported !== '' && array_values(works($db)) === ['|' . CCLI_A . '||' . $imported], [$r['raw'], works($db)]);
set($ctx, $token, $imported, 'iswc', ISWC_A);
chk('...and the ISWC added later joins it', array_values(works($db)) === [$both . $imported], works($db));

echo "copying details between linked songs\n";
fresh($db); song($db, 'CP-1', 1); song($db, 'CP-2', 2);
set($ctx, $token, 'CP-1', 'iswc', ISWC_A); set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
$db->query("INSERT INTO `tblSongLinks` (`GroupId`, `SongId`, `Note`) VALUES (1, 'CP-1', ''), (1, 'CP-2', '')");
$want = ['sourceId' => 'CP-1', 'choices' => ['CP-2' => ['iswc' => 'fill', 'ccli' => 'fill']]];
$p = lh_call($ctx, 'alpha', 'admin_linked_details_preview', ['bearer' => $token, 'body' => $want]);
$r = lh_call($ctx, 'alpha', 'admin_linked_details_apply', ['bearer' => $token, 'body' => $want + ['fingerprints' => $p['data']['fingerprints'] ?? [], 'previewKey' => $p['data']['previewKey'] ?? '']]);
chk('the copy files the second song in the same Work', array_values(works($db)) === [$both . 'CP-1,CP-2'], [$p['raw'], $r['raw'], works($db)]);

echo "two people at once\n";
fresh($db); song($db, 'CP-1', 1);
$db->query("UPDATE `tblSongs` SET `Iswc` = '" . ISWC_A . "', `Ccli` = '" . CCLI_A . "' WHERE `SongId` = 'CP-1'");
$r = whileHolding($db, api2Handle($ctx, $token, 'song_work_autolink', ['songId' => 'CP-1']),
    "INSERT INTO `tblWorks` (`Title`, `Slug`, `Iswc`, `Ccli`) VALUES ('Theirs', 'theirs', '" . ISWC_A . "', '" . CCLI_A . "')");
chk('the same new numbers: still one Work', $r['status'] === 200 && array_values(works($db)) === [$both . 'CP-1'], [$r['raw'], works($db)]);
fresh($db); song($db, 'CP-1', 1);
$w = work($db, 'Waiting', ISWC_A, null);
$db->query("UPDATE `tblSongs` SET `Iswc` = '" . ISWC_A . "', `Ccli` = '" . CCLI_B . "' WHERE `SongId` = 'CP-1'");
$r = whileHolding($db, api2Handle($ctx, $token, 'song_work_autolink', ['songId' => 'CP-1']),
    "UPDATE `tblWorks` SET `Ccli` = '" . CCLI_A . "' WHERE `Id` = {$w}");
chk('the number filled by someone else first: it is kept, ours becomes a child',
    $r['status'] === 200 && array_values(works($db)) === [ISWC_A . '|' . CCLI_A . '||', '|' . CCLI_B . "|{$w}|CP-1"], [$r['raw'], works($db)]);

echo "D-263: only a number a song put on a Work follows a correction\n";
/** One Save of CP-1, by one field or the whole song; returns the warning shown. */
$save = static function (string $how, string $field, string $iswc, string $ccli) use ($ctx, $token, $saveSong): string {
    if ($how === 'one field') {
        $r = set($ctx, $token, 'CP-1', $field, $field === 'ccli' ? $ccli : $iswc);
        return (string)($r['data']['workAutolink']['conflict'] ?? '');
    }
    return (string)($saveSong($iswc, $ccli)['data']['workWarning'] ?? '');
};
$hows = ['one field', 'whole-song save'];
$handMade = [
    'a hand-made Work with both numbers' => [[ISWC_B, CCLI_B], 'ccli'],
    'a hand-made Work with a CCLI only'  => [[null, CCLI_B], 'ccli'],
    'a hand-made Work with an ISWC only' => [[ISWC_B, null], 'iswc'],
    'an ISWC slip onto a Work with both' => [[ISWC_B, CCLI_B], 'iswc'],
];
foreach ($handMade as $what => [[$theirIswc, $theirCcli], $field]) {
    foreach ($hows as $how) {
        fresh($db); song($db, 'CP-1', 1);
        $w = work($db, 'Theirs', $theirIswc, $theirCcli);
        $typed = [$w => ($theirIswc ?? '') . '|' . ($theirCcli ?? '') . '||CP-1'];
        $save($how, $field, $field === 'iswc' ? ISWC_B : '', $field === 'ccli' ? CCLI_B : '');
        chk("{$what}, {$how}: the slip links the song and changes no number", works($db) === $typed, works($db));
        $warning = $save($how, $field, $field === 'iswc' ? ISWC_A : '', $field === 'ccli' ? CCLI_A : '');
        chk('...put right: the typed numbers stay', works($db) === $typed, works($db));
        chk('...and it says so', str_contains($warning, 'Nothing was changed'), $warning);
    }
}
fresh($db); song($db, 'CP-1', 1);
$w = work($db, 'Theirs', null, CCLI_B);
$saveSong(ISWC_A, CCLI_B);
chk('a whole-song save fills the empty ISWC', works($db) === [$w => ISWC_A . '|' . CCLI_B . '||CP-1'], works($db));
$saveSong(ISWC_A, CCLI_A);
chk('...correcting the CCLI slip keeps the hand-typed CCLI', works($db) === [$w => ISWC_A . '|' . CCLI_B . '||CP-1'], works($db));

/* A person saving the Work makes its numbers theirs, even when unchanged. */
$confirm = [
    'Manage works' => static fn(int $w, string $slug) => lh_page($ctx, 'alpha', '/manage/works.php', ['cookie' => $token, 'post' => [
        'action' => 'update', 'id' => $w, 'title' => 'Hymn 1', 'slug' => $slug, 'iswc' => ISWC_A, 'ccli' => CCLI_B, 'member_song_ids' => ['CP-1']]]),
    'admin_work_update' => static fn(int $w, string $slug) => lh_call($ctx, 'alpha', 'admin_work_update', ['bearer' => $token, 'body' => ['id' => $w, 'title' => 'Hymn 1', 'slug' => $slug, 'iswc' => ISWC_A]]),
];
foreach ($confirm as $where => $send) {
    fresh($db); song($db, 'CP-1', 1);
    $saveSong(ISWC_A, CCLI_B);
    [$w, $slug] = array_values(rows($db, 'SELECT `Id`, `Slug` FROM `tblWorks`')[0]);
    $recorded = static fn(): array => rows($db, 'SELECT `IswcFromSong`, `CcliFromSong` FROM `tblWorkSongs`');
    chk("the song made the Work and it is recorded ({$where})", $recorded() === [['IswcFromSong' => ISWC_A, 'CcliFromSong' => CCLI_B]], $recorded());
    $r = $send((int)$w, (string)$slug);
    chk("{$where}, saved unchanged: the record is cleared", $recorded() === [['IswcFromSong' => null, 'CcliFromSong' => null]], [$r['status'], $recorded()]);
    $warning = $save('one field', 'ccli', ISWC_A, CCLI_A);
    chk('...so correcting the song changes nothing', array_values(works($db)) === [ISWC_A . '|' . CCLI_B . '||CP-1'] && str_contains($warning, 'Nothing was changed'), [works($db), $warning]);
}

/* The person's save holds the Work while the correction waits to write it. */
fresh($db); song($db, 'CP-1', 1);
$saveSong(ISWC_A, CCLI_B);
$w = (int)array_key_first(works($db));
$r = whileHolding($db, api2Handle($ctx, $token, 'metadata_field_update', ['songId' => 'CP-1', 'field' => 'ccli', 'value' => CCLI_A]),
    "UPDATE `tblWorks` SET `Title` = 'Confirmed' WHERE `Id` = {$w}",
    "UPDATE `tblWorkSongs` SET `IswcFromSong` = NULL, `CcliFromSong` = NULL WHERE `WorkId` = {$w}");
chk('a person saving the Work during the correction: their number survives', $r['status'] === 200 && works($db) === [$w => ISWC_A . '|' . CCLI_B . '||CP-1'], [$r['raw'], works($db)]);

/* Every save takes the song's link to the Work first and the Work second, so a
   person's save and a correction cannot each hold what the other waits for. */

/** Hold the Work's song links, start the request, and ask whether the Work row is still free. */
function workStillFree(\mysqli $db, \CurlHandle $ch, int $w): array
{
    $db->begin_transaction();
    $db->query("SELECT 1 FROM `tblWorkSongs` WHERE `WorkId` = {$w} FOR UPDATE");
    $multi = curl_multi_init();
    curl_multi_add_handle($multi, $ch);
    $until = microtime(true) + 2.0;
    do { curl_multi_exec($multi, $running); curl_multi_select($multi, 0.1); } while ($running && microtime(true) < $until);
    $waiting = (bool)$running;
    try {
        $db->query("SELECT `Id` FROM `tblWorks` WHERE `Id` = {$w} FOR UPDATE NOWAIT")->free();
        $free = true;
    } catch (\mysqli_sql_exception $e) {
        $free = false;
    }
    $db->commit();
    $until = microtime(true) + 30.0;
    do { curl_multi_exec($multi, $running); curl_multi_select($multi, 0.1); } while ($running && microtime(true) < $until);
    $answer = answerOf($ch, (string)curl_multi_getcontent($ch));
    curl_multi_remove_handle($multi, $ch);
    return ['waiting' => $waiting, 'free' => $free] + $answer;
}
$holders = [
    'Manage works' => static function (int $w, string $slug) use ($ctx, $token): \CurlHandle {
        $url = $ctx['servers']['alpha'];
        $ch = curl_init($url . '/manage/works.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIE => 'ihymns_auth=' . $token,
            CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', 'Origin: ' . $url, 'X-Test-Remote-Addr: 10.0.0.1'],
            CURLOPT_POSTFIELDS => http_build_query(['action' => 'update', 'id' => $w, 'title' => 'Hymn 1', 'slug' => $slug,
                'iswc' => ISWC_A, 'ccli' => CCLI_B, 'member_song_ids' => ['CP-1']])]);
        return $ch;
    },
    'admin_work_update' => static function (int $w, string $slug) use ($ctx, $token): \CurlHandle {
        $ch = curl_init($ctx['servers']['alpha'] . '/api.php?action=admin_work_update');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', 'Authorization: Bearer ' . $token, 'Content-Type: application/json', 'X-Test-Remote-Addr: 10.0.0.1'],
            CURLOPT_POSTFIELDS => json_encode(['id' => $w, 'title' => 'Hymn 1', 'slug' => $slug, 'iswc' => ISWC_A])]);
        return $ch;
    },
    'a correction' => static fn(int $w, string $slug): \CurlHandle
        => api2Handle($ctx, $token, 'metadata_field_update', ['songId' => 'CP-1', 'field' => 'ccli', 'value' => CCLI_A]),
];
foreach ($holders as $where => $request) {
    fresh($db); song($db, 'CP-1', 1);
    $saveSong(ISWC_A, CCLI_B);
    [$w, $slug] = array_values(rows($db, 'SELECT `Id`, `Slug` FROM `tblWorks`')[0]);
    $r = workStillFree($db, $request((int)$w, (string)$slug), (int)$w);
    chk("{$where}: waits for the song links before it takes the Work", $r['waiting'] && $r['free'] && $r['status'] === 200, [$r['waiting'], $r['free'], $r['status']]);
}

/* The same order when automatic linking only fills an empty number. */
fresh($db); song($db, 'CP-1', 1);
$saveSong('', CCLI_B);
$w = (int)array_key_first(works($db));
$r = workStillFree($db, api2Handle($ctx, $token, 'metadata_field_update', ['songId' => 'CP-1', 'field' => 'iswc', 'value' => ISWC_A]), $w);
chk('a fill: waits for the song link before it takes the Work', $r['waiting'] && $r['free'] && works($db) === [$w => ISWC_A . '|' . CCLI_B . '||CP-1'], [$r['waiting'], $r['free'], $r['raw'], works($db)]);

/* A person's save that has started (links first) while a correction arrives. */
fresh($db); song($db, 'CP-1', 1);
$saveSong(ISWC_A, CCLI_B);
$w = (int)array_key_first(works($db));
$r = whileHolding($db, api2Handle($ctx, $token, 'metadata_field_update', ['songId' => 'CP-1', 'field' => 'ccli', 'value' => CCLI_A]),
    "UPDATE `tblWorkSongs` SET `IswcFromSong` = NULL, `CcliFromSong` = NULL WHERE `WorkId` = {$w}",
    "UPDATE `tblWorks` SET `Title` = 'Confirmed' WHERE `Id` = {$w}");
chk('the correction keeps the person\'s number', $r['status'] === 200 && works($db) === [$w => ISWC_A . '|' . CCLI_B . '||CP-1'], [$r['raw'], works($db)]);
chk('...and the editor is still warned', str_contains((string)($r['data']['workAutolink']['conflict'] ?? ''), 'Nothing was changed'), $r['raw']);

echo "before the database card is run\n";
fresh($db); song($db, 'CP-1', 1);
$db->query('ALTER TABLE `tblWorkSongs` DROP COLUMN `IswcFromSong`, DROP COLUMN `CcliFromSong`');
$a = $saveSong(ISWC_A, CCLI_B);
chk('linking still works', array_values(works($db)) === [ISWC_A . '|' . CCLI_B . '||CP-1'], [$a['raw'], works($db)]);
$r = set($ctx, $token, 'CP-1', 'ccli', CCLI_A);
chk('a correction only warns', $r['status'] === 200 && array_values(works($db)) === [ISWC_A . '|' . CCLI_B . '||CP-1']
    && str_contains((string)($r['data']['workAutolink']['conflict'] ?? ''), 'Nothing was changed'), $r['raw']);
$r = lh_call($ctx, 'alpha', 'admin_work_update', ['bearer' => $token, 'body' => ['id' => (int)array_key_first(works($db)), 'title' => 'Hymn 1', 'slug' => 'hymn-1', 'iswc' => ISWC_A]]);
chk('and saving a Work by hand still works', $r['status'] === 200, $r['raw']);

echo "\n  {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
