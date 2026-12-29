<?php

declare(strict_types=1);

/**
 * iHymns — editor faults found by the independent check of #1601
 *
 * ELI5: saving chords must not fail on MySQL 8.0; an old-editor save must keep a copy of the
 * original; restoring a copy that holds no sections must say so and show its words; re-flowing a
 * song must not move a section's name, languages or work onto other words; and the original copy
 * must still be reachable after many later saves.
 *
 * Needs IHYMNS_TEST_DSN (NOT RUN without it). The chords part can only fail on MySQL 8.0:
 * on MariaDB it passes either way, so run it against MySQL 8.0 as well.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-editor-check-fixes.php
 *
 * Mutation log (made, seen red, restored): see the commit that added this file.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(string $label, bool $cond, string $more = ''): void { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label} {$more}\n"; } }

$ctx = lh_boot('ihymns_t1601_check');
if ($ctx === null) { echo "  SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$db = $ctx['db'];
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
echo 'server ', $db->server_info, "\n";

$token = bin2hex(random_bytes(32));
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'ed', 'x', 'global_admin', 1)");
$db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $token) . "', 7001, NOW() + INTERVAL 1 DAY)");
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test book', 1, 0)");

/** One editor request; a body makes it a POST. */
function call(string $file, string $action, ?array $body = null, string $query = ''): array
{
    global $ctx, $token;
    $ch = curl_init($ctx['servers']['alpha'] . "/manage/editor/{$file}.php?action={$action}{$query}");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest', 'Authorization: Bearer ' . $token]];
    if ($body !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($body); }
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'data' => json_decode($raw, true) ?: [], 'raw' => $raw];
}
function mk(string $id): void
{
    global $db;
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', " . (int)substr($id, 4) . ", 'Original title', 'TST', 'en')");
}
function upsert(string $id, array $component): array { return call('api2', 'component_upsert', ['songId' => $id, 'component' => $component]); }
function replaceAll(string $id, array $components): array { return call('api2', 'components_replace', ['songId' => $id, 'mode' => 'replace', 'components' => $components]); }
function sections(string $id): array { return call('api2', 'load_song', null, "&id={$id}")['data']['components'] ?? []; }
function revisions(string $id): array
{
    global $db;
    return $db->query("SELECT Id, Action, NewData FROM tblSongRevisions WHERE SongId = '{$id}' ORDER BY Id")->fetch_all(MYSQLI_ASSOC);
}
function sec(string $type, int $n, array $lines, array $more = []): array { return ['type' => $type, 'number' => $n, 'lines' => $lines] + $more; }

echo "\n1. chords on a later line (MySQL 8.0 refused these)\n";
mk('TST-1');
$r = upsert('TST-1', sec('verse', 1, ['a1', 'a2'], ['chords' => [null, 'G']]));
ok('a new section with a chord on its second line saves', $r['status'] === 200, $r['raw']);
mk('TST-2');
upsert('TST-2', sec('verse', 1, ['a1', 'a2', 'a3', 'a4']));
upsert('TST-2', sec('verse', 2, ['b1', 'b2'], ['chords' => ['G', null]]));
$r = replaceAll('TST-2', [sec('verse', 1, ['a1', 'a2']), sec('verse', 2, ['a3', 'a4']), sec('verse', 2, ['b1', 'b2'])]);
ok('re-flowing a song with chords saves', $r['status'] === 200, $r['raw']);
ok('...and the chord stays with its line', (sections('TST-2')[2]['chords'] ?? null) === ['G', null], json_encode(sections('TST-2')));

echo "\n2. a save from the old editor keeps the original\n";
foreach (['api2' => 'TST-3', 'api' => 'TST-4'] as $file => $id) {
    mk($id);
    upsert($id, sec('verse', 1, ['original words']));
    $db->query("DELETE FROM tblSongRevisions WHERE SongId = '{$id}'");
    $r = call($file, 'save_song', ['id' => $id, 'title' => 'Changed', 'songbook' => 'TST', 'number' => (int)substr($id, 4), 'language' => 'en',
        'components' => [sec('verse', 1, ['changed words'])]]);
    $h = revisions($id);
    ok("{$file}.php save_song: saved, with a copy of the original first", $r['status'] === 200 && ($h[0]['Action'] ?? '') === 'baseline'
        && str_contains((string)$h[0]['NewData'], 'original words') && !str_contains((string)$h[0]['NewData'], 'changed words'), $r['status'] . ' ' . implode(',', array_column($h, 'Action')));
    ok('...with its sections', isset(json_decode((string)($h[0]['NewData'] ?? ''), true)['components'][0]));
}

/* The website signs in with a cookie, and a same-site Origin header alone is enough for this API. */
mk('TST-17');
$ch = curl_init($ctx['servers']['alpha'] . '/manage/editor/api.php?action=save_song');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_COOKIE => 'ihymns_auth=' . $token,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Origin: ' . $ctx['servers']['alpha']],
    CURLOPT_POSTFIELDS => json_encode(['id' => 'TST-17', 'title' => 'From the browser', 'songbook' => 'TST', 'number' => 17, 'language' => 'en', 'components' => [sec('verse', 1, ['q'])]])]);
$raw = (string)curl_exec($ch);
ok('a browser sign-in with only an Origin header can still save', curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200, $raw);

echo "\n3. restoring a copy that holds only the song row\n";
mk('TST-5');
upsert('TST-5', sec('verse', 1, ['words of today']));
$db->query("DELETE FROM tblSongRevisions WHERE SongId = 'TST-5'");
$old = json_encode(['SongId' => 'TST-5', 'Title' => 'Old title', 'SongbookAbbr' => 'TST', 'LyricsText' => "the old words\nsecond old line"]);
$new = json_encode(['id' => 'TST-5', 'title' => 'Original title']);
$st = $db->prepare("INSERT INTO tblSongRevisions (SongId, Action, PreviousData, NewData, CreatedAt) VALUES ('TST-5', 'edit', ?, ?, NOW() - INTERVAL 5 DAY)");
$st->bind_param('ss', $old, $new);
$st->execute();
$oldest = (int)$db->insert_id;
for ($i = 0; $i < 55; $i++) { $db->query("INSERT INTO tblSongRevisions (SongId, Action, NewData) VALUES ('TST-5', 'edit', '{\"Title\":\"y\"}')"); }
$list = array_column(call('api2', 'revision_list', null, '&songId=TST-5')['data']['revisions'] ?? [], null, 'id');
ok('after 55 later saves the oldest row is still listed', isset($list[$oldest]) && ($list[$oldest]['hasBefore'] ?? false) === true, (string)count($list));
ok('it says what that copy does not hold', ($list[$oldest]['beforeMissing'] ?? null) === ['sections', 'credits', 'tags', 'links'], json_encode($list[$oldest]['beforeMissing'] ?? null));
ok('and gives its words', str_contains((string)($list[$oldest]['beforeWords'] ?? ''), 'the old words'));
$r = call('api2', 'revision_restore', ['revisionId' => $oldest, 'songId' => 'TST-5', 'side' => 'before']);
$fields = array_column($r['data']['notRestored'] ?? [], 'field');
ok('the result names each part that was not restored', $r['status'] === 200 && array_intersect(['sections', 'credits', 'tags', 'links'], $fields) === ['sections', 'credits', 'tags', 'links'], $r['raw']);
ok('the result gives the old words', str_contains((string)($r['data']['oldWords'] ?? ''), 'second old line'));
ok('the words on the song are unchanged, not guessed', (sections('TST-5')[0]['lines'] ?? null) === ['words of today']);

echo "\n4. re-flow and a section's name, languages and work\n";
$start = static function (string $id): void {
    mk($id);
    upsert($id, sec('verse', 1, ['a1', 'a2', 'a3', 'a4']));
    upsert($id, sec('verse', 2, ['b1', 'b2'], ['label' => 'Kyrie', 'languages' => ['el', null]]));
};
/* A split above: the labelled section keeps its lines but the number and line count of another now match it. */
$start('TST-6');
replaceAll('TST-6', [sec('verse', 1, ['a1', 'a2']), sec('verse', 2, ['a3', 'a4']), sec('verse', 3, ['b1', 'b2'])]);
$s = sections('TST-6');
ok('the name stays with its own words after a split above', ($s[2]['label'] ?? null) === 'Kyrie' && ($s[1]['label'] ?? null) === null, json_encode(array_column($s, 'label', 'number')));
ok('so do the line languages', ($s[2]['languages'] ?? null) === ['el', null] && ($s[1]['languages'] ?? null) === null, json_encode(array_column($s, 'languages')));
$start('TST-7');
replaceAll('TST-7', [sec('verse', 1, ['a1', 'a2', 'a3', 'a4']), sec('verse', 2, ['completely', 'different'])]);
$s = sections('TST-7');
ok('new words in the same place get neither', ($s[1]['label'] ?? null) === null && ($s[1]['languages'] ?? null) === null, json_encode($s[1] ?? null));
$start('TST-8');
replaceAll('TST-8', [sec('verse', 1, ['a1', 'a2', 'a3', 'a4', '', 'b1', 'b2'])]);
$s = sections('TST-8');
ok('a merge: the lines keep their language, the joined section takes no name', ($s[0]['languages'][5] ?? null) === 'el' && ($s[0]['label'] ?? null) === null, json_encode($s[0] ?? null));
$start('TST-9');
replaceAll('TST-9', [sec('verse', 1, ['a1', 'a2', 'a3', 'a4']), sec('verse', 2, ['b1', 'b2', 'b3'])]);
ok('a line added to a section keeps its name', (sections('TST-9')[1]['label'] ?? null) === 'Kyrie');

$start('TST-11');
replaceAll('TST-11', [sec('verse', 1, ['a1', 'a2', 'a3', 'a4']), sec('verse', 2, ['b1']), sec('verse', 3, ['b2'])]);
ok('a named section split in two: neither half takes the name', array_filter(array_column(sections('TST-11'), 'label')) === [] && count(sections('TST-11')) === 3, json_encode(sections('TST-11')));
$start('TST-12');
replaceAll('TST-12', [sec('verse', 1, ['b1', 'b2', '', 'a1', 'a2', 'a3', 'a4'])]);
ok('a named section merged with another: the joined section takes no name', (sections('TST-12')[0]['label'] ?? null) === null, json_encode(sections('TST-12')));

/* A rewritten section that only shares an "Amen" (or one look-alike line) is not the same section. */
$db->query("INSERT INTO tblWorks (Id, Title, Slug) VALUES (900, 'Work nine', 'w9')");
$rewrite = static function (string $id, array $was, array $now): array {
    mk($id);
    upsert($id, sec('verse', 1, ['a1', 'a2']));
    upsert($id, sec('verse', 2, $was, ['label' => 'isiZulu', 'sourceWorkId' => 900]));
    replaceAll($id, [sec('verse', 1, ['a1', 'a2']), sec('verse', 2, $now)]);
    return sections($id)[1] ?? [];
};
foreach ([
    'TST-13' => ['same line count, shared Amen', ['z1 siyakudumisa', 'z2 nkosi yethu', 'Amen'], ['We praise you now', 'for all your love', 'Amen']],
    'TST-14' => ['three lines for four, shared Amen', ['z1', 'z2', 'z3', 'Amen'], ['We praise', 'for all', 'Amen']],
    'TST-15' => ['one look-alike line only', ['z1 siyakudumisa', 'Glory to the Father'], ['New words entirely here', 'Glory to the Saviour']],
    'TST-19' => ['only look-alike lines', ['Glory to the Father', 'Praise to the Father'], ['Glory to the Saviour', 'Praise to the Saviour']],
    'TST-20' => ['only the Amen left of five lines', ['z1', 'z2', 'z3', 'z4', 'Amen'], ['Amen']],
    'TST-21' => ['two old lines among five', ['z1', 'z2'], ['z1', 'z2', 'quite new words', 'and more of them', 'still more here']],
] as $id => [$what, $was, $now]) {
    $s = $rewrite($id, $was, $now);
    ok("{$what}: no name and no work link", ($s['lines'] ?? null) === $now && ($s['label'] ?? null) === null && ($s['sourceWorkId'] ?? null) === null, json_encode($s));
}
$s = $rewrite('TST-16', ['z1', 'z2', 'Amen'], ['z1', 'z2 changed', 'Amen']);
ok('two of three lines unchanged: name and work link stay', ($s['label'] ?? null) === 'isiZulu' && ($s['sourceWorkId'] ?? null) === 900, json_encode($s));

echo "\n5. an install that still has the old JSON columns on the sections\n";
$db->query('ALTER TABLE tblSongComponents ADD LinesJson JSON NULL, ADD ChordsJson JSON NULL, ADD NotesJson JSON NULL, ADD LanguagesJson JSON NULL');
mk('TST-10');
upsert('TST-10', sec('verse', 1, ['a1']));
$r = replaceAll('TST-10', [sec('verse', 1, ['a1']), sec('verse', 2, ['c1']), sec('verse', 3, ['b1', 'b2'], ['chords' => [null, 'G'], 'notes' => [null, 'n']])]);
ok('a section with no chords followed by one with chords saves', $r['status'] === 200 && (sections('TST-10')[2]['chords'] ?? null) === [null, 'G'], $r['raw']);

echo "\n6. an install without the new line table columns (the oldest write path)\n";
mk('TST-18');
$db->query("INSERT INTO tblSongComponents (SongId, Type, Number, SortOrder, LinesJson, ChordsJson) VALUES ('TST-18', 'verse', 1, 0, '[\"a\"]', NULL), ('TST-18', 'verse', 2, 1, '[\"b\"]', '[\"G\"]')");
$db->query('ALTER TABLE tblLyricLines DROP COLUMN Note');
$ids = array_column($db->query("SELECT Id FROM tblSongComponents WHERE SongId = 'TST-18' ORDER BY SortOrder")->fetch_all(MYSQLI_ASSOC), 'Id');
$r = call('api2', 'component_reorder', ['songId' => 'TST-18', 'order' => array_map('intval', $ids)]);
ok('a section with no chords followed by one with chords saves there too', $r['status'] === 200
    && (int)$db->query("SELECT COUNT(*) FROM tblSongComponents WHERE SongId = 'TST-18' AND ChordsJson IS NOT NULL")->fetch_row()[0] === 1, $r['raw']);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
