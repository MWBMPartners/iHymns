<?php

declare(strict_types=1);

/**
 * iHymns — the editor's replies for the shared details and themes (#2441, plan step 9a)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: moving the saving code into one place must not change what the editor
 * answers or what ends up in the database. This sends real requests and checks.
 *
 * DETAILED: real api2.php, real requests, real database. It was run against the
 * code from before step 9a as well, and passed there, so it pins behaviour that
 * the move had to keep. Without IHYMNS_TEST_DSN: NOT RUN (said loudly).
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-song-shared-writers-endpoint.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : " - {$detail}") . "\n"; }
}

$ctx = lh_boot('ihymns_t2441_writers_ep');
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$db = $ctx['db'];
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });

$token = bin2hex(random_bytes(32));
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'ed', 'x', 'global_admin', 1)");
$db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $token) . "', 7001, NOW() + INTERVAL 1 DAY)");
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test book', 1, 0)");
$db->query("INSERT INTO tblPlaces (Id, DisplayName) VALUES (31, 'Olney, England')");
/* New works take their numbers from this; schema.sql leaves it for the migration to fill. */
$db->query("INSERT IGNORE INTO tblIlyricsIdSequence (EntityType, Prefix, NextValue) VALUES ('song', 'ILS', 1), ('work', 'ILW', 1)");
foreach (['TST-1', 'TST-2'] as $id) {
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', NULL, 'Title {$id}', 'TST', 'en')");
}

function call(array $ctx, string $token, string $action, array $body): array
{
    $ch = curl_init($ctx['servers']['alpha'] . '/manage/editor/api2.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
    $raw = (string)curl_exec($ch);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'data' => json_decode($raw, true) ?: [], 'raw' => $raw];
}
function field(array $ctx, string $token, string $field, mixed $value): array
{
    return call($ctx, $token, 'metadata_field_update', ['songId' => 'TST-1', 'field' => $field, 'value' => $value]);
}
function col(\mysqli $db, string $column, string $id = 'TST-1'): mixed
{
    return $db->query("SELECT `{$column}` FROM tblSongs WHERE SongId = '{$id}'")->fetch_row()[0];
}
function tags(\mysqli $db, string $id): array
{
    return $db->query("SELECT TagId, TaggedBy FROM tblSongTagMap WHERE SongId = '{$id}' ORDER BY TagId")->fetch_all(MYSQLI_NUM);
}

echo "1. the seven shared details\n";
/* [field, sent, stored column, expected reply value = expected stored value] */
$cases = [
    ['firstPublishedYear', '1779', 'FirstPublishedYear', 1779],
    ['firstPublishedYear', 500, 'FirstPublishedYear', 500],
    ['firstPublishedYear', 2100, 'FirstPublishedYear', 2100],
    ['firstPublishedYear', '', 'FirstPublishedYear', null],
    ['firstPublishedYear', -3, 'FirstPublishedYear', null],
    ['originCityId', 31, 'OriginCityId', 31],
    ['originCityId', 0, 'OriginCityId', null],
    ['iswc', '  T-345246800-1 ', 'Iswc', 'T-345246800-1'],
    ['iswc', '  ', 'Iswc', null],
    ['ccli', ' 22025 ', 'Ccli', '22025'],
    ['ccli', null, 'Ccli', ''],
    ['copyright', '  Public domain ', 'Copyright', 'Public domain'],
    ['copyright', '', 'Copyright', ''],
    ['copyrightYears', ' 1900, 1920 ', 'CopyrightYears', '1900, 1920'],
    ['originCity', ' Olney ', 'OriginCity', 'Olney'],
    ['originCity', '', 'OriginCity', null],
];
foreach ($cases as [$f, $sent, $column, $want]) {
    $r = field($ctx, $token, $f, $sent);
    $data = $r['data'];
    $work = array_key_exists('workAutolink', $data);
    unset($data['workAutolink']);
    $stored = col($db, $column);
    if (is_int($want)) { $stored = $stored === null ? null : (int)$stored; }
    ok("{$f} " . json_encode($sent) . ' -> ' . json_encode($want),
        $r['status'] === 200 && $data === ['ok' => true, 'field' => $f, 'value' => $want] && $stored === $want,
        $r['status'] . ' ' . $r['raw'] . ' stored ' . json_encode($stored));
    if ($f === 'ccli' && $want === '22025') { ok('a CCLI number reports its work link', $work, $r['raw']); }
    if ($f === 'copyright') { ok('a detail that is not a number reports no work link', !$work, $r['raw']); }
}
ok('each save kept a history row', (int)$db->query("SELECT COUNT(*) FROM tblSongRevisions WHERE SongId = 'TST-1' AND Action = 'metadata'")->fetch_row()[0] >= 1);

field($ctx, $token, 'firstPublishedYear', 1779);
foreach ([499, 2101] as $bad) {
    $r = field($ctx, $token, 'firstPublishedYear', $bad);
    ok("year {$bad} is refused and the old year stays",
        $r['status'] === 422 && $r['data'] === ['ok' => false, 'error' => 'First published year must be a year between 500 and 2100.'] && (int)col($db, 'FirstPublishedYear') === 1779,
        $r['status'] . ' ' . $r['raw']);
}

echo "\n2. themes\n";
$a = call($ctx, $token, 'tag_attach', ['songId' => 'TST-1', 'name' => 'grace']);
$tagId = (int)($a['data']['tag']['id'] ?? 0);
ok('attach says it was added', $a['status'] === 200 && ($a['data']['attached'] ?? null) === true && $tagId > 0, $a['raw']);
ok('...with the person against it', tags($db, 'TST-1') === [[$tagId, 7001]] || tags($db, 'TST-1') === [[(string)$tagId, '7001']], json_encode(tags($db, 'TST-1')));
$a = call($ctx, $token, 'tag_attach', ['songId' => 'TST-1', 'name' => 'grace']);
ok('a second attach says it was already there', ($a['data']['attached'] ?? null) === false, $a['raw']);
$d = call($ctx, $token, 'tag_detach', ['songId' => 'TST-1', 'tagId' => $tagId]);
ok('detach counts one', $d['data'] === ['ok' => true, 'removed' => 1], $d['raw']);
$d = call($ctx, $token, 'tag_detach', ['songId' => 'TST-1', 'tagId' => $tagId]);
ok('a second detach counts none', $d['data'] === ['ok' => true, 'removed' => 0], $d['raw']);

$ids = ['TST-1', 'TST-2', 'NOPE-9'];
$b = call($ctx, $token, 'bulk_tag_attach', ['songIds' => $ids, 'name' => 'grace']);
ok('bulk attach counts two and skips the missing song', ($b['data']['attached'] ?? null) === 2 && ($b['data']['count'] ?? null) === 3, $b['raw']);
$b = call($ctx, $token, 'bulk_tag_attach', ['songIds' => $ids, 'name' => 'grace']);
ok('a second bulk attach counts none', ($b['data']['attached'] ?? null) === 0, $b['raw']);
$b = call($ctx, $token, 'bulk_tag_detach', ['songIds' => $ids, 'name' => 'grace']);
ok('bulk detach counts two', ($b['data']['detached'] ?? null) === 2 && tags($db, 'TST-1') === [], $b['raw']);

echo "\n3. duplicate and restore\n";
call($ctx, $token, 'tag_attach', ['songId' => 'TST-1', 'name' => 'grace']);
/* Saves within 15 seconds share one history row, so clear it to get a row holding the state below. */
$db->query("DELETE FROM tblSongRevisions WHERE SongId = 'TST-1'");
/* Out of the Work the ISWC cases above left it in: a song in a numbered Work is not filed in a second (#2604). */
$db->query("DELETE FROM tblWorkSongs WHERE SongId = 'TST-1'");
field($ctx, $token, 'ccli', '22025');
$dup = call($ctx, $token, 'duplicate_song', ['sourceId' => 'TST-1']);
$new = (string)($dup['data']['songId'] ?? $dup['data']['id'] ?? $dup['data']['song']['id'] ?? '');
ok('the song is duplicated', $dup['status'] === 200 && $new !== '', $dup['raw']);
if ($new !== '') {
    ok('the copy keeps the year 1779', (int)col($db, 'FirstPublishedYear', $new) === 1779);
    ok('the copy keeps the theme', count(tags($db, $new)) === 1);
    ok('the copy is linked to the work for that CCLI number', (int)$db->query("SELECT COUNT(*) FROM tblWorkSongs ws JOIN tblWorks w ON w.Id = ws.WorkId WHERE w.Ccli = '22025' AND ws.SongId IN ('TST-1', '{$new}')")->fetch_row()[0] === 2);
}
$rev = (int)$db->query("SELECT Id FROM tblSongRevisions WHERE SongId = 'TST-1' ORDER BY Id DESC LIMIT 1")->fetch_row()[0];
$db->query("UPDATE tblSongs SET FirstPublishedYear = 1900, Ccli = '', OriginCity = 'Elsewhere' WHERE SongId = 'TST-1'");
$db->query("DELETE FROM tblSongTagMap WHERE SongId = 'TST-1'");
$db->query("DELETE FROM tblWorkSongs WHERE SongId = 'TST-1'");
$r = call($ctx, $token, 'revision_restore', ['revisionId' => $rev, 'songId' => 'TST-1']);
ok('restore succeeds', $r['status'] === 200, $r['raw']);
ok('...the year is 1779 again', (int)col($db, 'FirstPublishedYear') === 1779);
ok('...the CCLI number is back', col($db, 'Ccli') === '22025');
ok('...the empty origin city is empty again', col($db, 'OriginCity') === null);
ok('...the theme is back', count(tags($db, 'TST-1')) === 1);
ok('...the work link is back', (int)$db->query("SELECT COUNT(*) FROM tblWorkSongs WHERE SongId = 'TST-1'")->fetch_row()[0] === 1);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
