<?php

declare(strict_types=1);

/**
 * iHymns — a song section and its lines keep their identity (#SECID)
 *
 * ELI5: a section has an id. Saving, deleting or moving sections must never hand
 * that id to different words, or the next save overwrites the wrong section.
 * Before the fix the writer handed ids out by position.
 *
 * Real api2.php and database when IHYMNS_TEST_DSN is set (otherwise NOT RUN).
 * All words here are invented.
 *
 *   php tests/php/test-editor-section-identity.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';
$inc = dirname(__DIR__, 2) . '/appWeb/public_html/includes';

$pass = 0; $fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : " - {$detail}") . "\n"; }
}

$ctx = lh_boot('ihymns_tsecid_sections');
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

$send = static function (string $action, array $body) use ($ctx, $token): array {
    $ch = curl_init($ctx['servers']['alpha'] . '/manage/editor/api2.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
    $raw = (string)curl_exec($ch);
    return (json_decode($raw, true) ?: []) + ['_status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), '_raw' => $raw];
};
$sec = static fn(string $type, int $n, string ...$lines): array => ['type' => $type, 'number' => $n, 'lines' => $lines];
$v1 = $sec('verse', 1, 'invented morning on the hill', 'a lantern by the door');
$ch = $sec('chorus', 0, 'sing the invented chorus', 'over and again');
$v2 = $sec('verse', 2, 'a second verse of nothing real', 'with words we made ourselves');
$n = 0;
/* A new song with the given sections. Returns [songId, section ids]. */
$make = static function (array $sections) use ($db, $send, &$n): array {
    $id = 'TST-' . (++$n);
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$n}, 'Song {$n}', 'TST', 'en')");
    $r = $send('components_replace', ['songId' => $id, 'components' => $sections, 'mode' => 'replace']);
    if (($r['ok'] ?? false) !== true) { echo "set-up failed: {$r['_raw']}\n"; exit(1); }
    return [$id, array_column($r['components'], 'id')];
};
/* The stored sections in order: [id, [line, ...]]. */
$stored = static function (string $songId) use ($db): array {
    $out = [];
    foreach ($db->query("SELECT Id FROM tblSongComponents WHERE SongId = '{$songId}' ORDER BY SortOrder, Id")->fetch_all(MYSQLI_ASSOC) as $c) {
        $lines = [];
        foreach ($db->query("SELECT LineText FROM tblLyricLines WHERE ComponentId = " . (int)$c['Id'] . " ORDER BY SortOrder, Id")->fetch_all(MYSQLI_ASSOC) as $l) { $lines[] = $l['LineText']; }
        $out[] = [(int)$c['Id'], $lines];
    }
    return $out;
};
/* text => line id, for one section id. */
$lineIds = static function (int $componentId) use ($db): array {
    $out = [];
    foreach ($db->query("SELECT Id, LineText FROM tblLyricLines WHERE ComponentId = {$componentId} ORDER BY SortOrder, Id")->fetch_all(MYSQLI_ASSOC) as $l) { $out[$l['LineText']] = (int)$l['Id']; }
    return $out;
};
$translate = static function (int $lineId, string $text) use ($db): void {
    $lyrics = (int)$db->query("SELECT LyricsId FROM tblLyricLines WHERE Id = {$lineId}")->fetch_row()[0];
    $db->query("INSERT INTO tblLyricLineTranslations (LineId, LyricsId, TargetLanguage, Text) VALUES ({$lineId}, {$lyrics}, 'fr', '{$text}')");
};
/* translation text => the line words it is attached to. */
$translations = static function (string $songId) use ($db): array {
    $out = [];
    $q = "SELECT t.Text, l.LineText FROM tblLyricLineTranslations t JOIN tblLyricLines l ON l.Id = t.LineId
            JOIN tblSongComponents c ON c.Id = l.ComponentId WHERE c.SongId = '{$songId}' ORDER BY t.Text";
    foreach ($db->query($q)->fetch_all(MYSQLI_ASSOC) as $r) { $out[$r['Text']] = $r['LineText']; }
    return $out;
};

echo "reorder, then edit a section by the id on screen\n";
[$id, $ids] = $make([$v1, $ch, $v2]);
$r = $send('component_reorder', ['songId' => $id, 'order' => [$ids[2], $ids[0], $ids[1]]]);
ok('each section keeps its id', $stored($id) === [[$ids[2], $v2['lines']], [$ids[0], $v1['lines']], [$ids[1], $ch['lines']]], json_encode($stored($id)));
$edited = ['invented evening on the hill', 'a lantern by the door'];
$r = $send('component_upsert', ['songId' => $id, 'component' => ['id' => $ids[0], 'type' => 'verse', 'number' => 1, 'lines' => $edited]]);
ok('the edit lands on verse 1 and verse 2 is intact', $stored($id) === [[$ids[2], $v2['lines']], [$ids[0], $edited], [$ids[1], $ch['lines']]], json_encode([$r['_raw'], $stored($id)]));

echo "\ndelete two sections in one go\n";
[$id, $ids] = $make([$v1, $ch, $v2]);
$send('component_delete', ['songId' => $id, 'componentId' => $ids[0]]);
$r = $send('component_delete', ['songId' => $id, 'componentId' => $ids[1]]);
ok('only verse 2 is left, under its own id', $stored($id) === [[$ids[2], $v2['lines']]], json_encode([$r['_raw'], $stored($id)]));

echo "\nper-line data stays with its words\n";
[$id, $ids] = $make([$v1, $ch, $v2]);
foreach ([0, 2] as $s) { $translate(array_values($lineIds($ids[$s]))[0], "fr{$s}"); }
$db->query("UPDATE tblLyricLines SET Note = 'note on verse 2' WHERE ComponentId = {$ids[2]} ORDER BY SortOrder LIMIT 1");
$before = [$lineIds($ids[0]), $lineIds($ids[1]), $lineIds($ids[2])];
$send('component_reorder', ['songId' => $id, 'order' => [$ids[2], $ids[1], $ids[0]]]);
ok('line ids are unchanged by a reorder', [$lineIds($ids[0]), $lineIds($ids[1]), $lineIds($ids[2])] === $before);
$send('component_delete', ['songId' => $id, 'componentId' => $ids[1]]);
ok('translations are on the same words after reorder and delete', $translations($id) === ['fr0' => $v1['lines'][0], 'fr2' => $v2['lines'][0]], json_encode($translations($id)));
ok('the note is still on verse 2', (string)$db->query("SELECT LineText FROM tblLyricLines l JOIN tblSongComponents c ON c.Id = l.ComponentId WHERE c.SongId = '{$id}' AND l.Note = 'note on verse 2'")->fetch_row()[0] === $v2['lines'][0]);

echo "\ntwo sections with exactly the same words\n";
[$id, $ids] = $make([$ch, $v1, $ch]);
$a = $lineIds($ids[0]); $b = $lineIds($ids[2]);
$translate(array_values($a)[0], 'first'); $translate(array_values($b)[0], 'second');
$send('component_reorder', ['songId' => $id, 'order' => [$ids[2], $ids[1], $ids[0]]]);
ok('a reorder does not swap their lines', [$lineIds($ids[0]), $lineIds($ids[2])] === [$a, $b], json_encode([$a, $b, $lineIds($ids[0]), $lineIds($ids[2])]));
$send('component_delete', ['songId' => $id, 'componentId' => $ids[2]]);
ok('deleting one keeps the other\'s own lines', $lineIds($ids[0]) === $a, json_encode([$a, $lineIds($ids[0])]));

echo "\nan id is never handed to other words\n";
[$id, $ids] = $make([$v1, $ch]);
$r = $send('components_replace', ['songId' => $id, 'mode' => 'replace',
    'components' => [$sec('bridge', 0, 'a brand new bridge'), $sec('verse', 3, 'entirely other words')]]);
$new = array_column($r['components'] ?? [], 'id');
ok('unrelated pasted sections get new ids', count($new) === 2 && array_intersect($new, $ids) === [], json_encode([$ids, $new]));
[$id, $ids] = $make([$v1, $ch, $v2]);
$r = $send('components_replace', ['songId' => $id, 'mode' => 'replace', 'components' => [$v2, $v1, $ch]]);
ok('pasted sections in a new order keep their ids', array_column($r['components'] ?? [], 'id') === [$ids[2], $ids[0], $ids[1]], $r['_raw']);
[$other, $otherIds] = $make([$v2]);
[$id, $ids] = $make([$v1]);
$r = $send('component_upsert', ['songId' => $id, 'component' => ['id' => $otherIds[0], 'type' => 'verse', 'number' => 9, 'lines' => ['added words']]]);
ok('another song\'s id adds a section and changes nothing else', $stored($other) === [[$otherIds[0], $v2['lines']]]
    && count($stored($id)) === 2 && $stored($id)[0] === [$ids[0], $v1['lines']] && ($r['componentId'] ?? 0) === $stored($id)[1][0], json_encode([$r['_raw'], $stored($id)]));

echo "\nrestore a saved copy\n";
[$id, $ids] = $make([$v1, $ch, $v2]);
$send('component_upsert', ['songId' => $id, 'component' => ['id' => $ids[0], 'type' => 'verse', 'number' => 1, 'lines' => $v1['lines']]]);
$rev = (int)$db->query("SELECT Id FROM tblSongRevisions WHERE SongId = '{$id}' ORDER BY Id DESC LIMIT 1")->fetch_row()[0];
$translate(array_values($lineIds($ids[2]))[0], 'kept');
$send('component_delete', ['songId' => $id, 'componentId' => $ids[0]]);
$r = $send('revision_restore', ['songId' => $id, 'revisionId' => $rev]);
$s = $stored($id);
ok('the words come back and the surviving sections keep their ids', array_column($s, 1) === [$v1['lines'], $ch['lines'], $v2['lines']]
    && $s[1][0] === $ids[1] && $s[2][0] === $ids[2], json_encode([$r['_raw'], $ids, $s]));
ok('the translation is still on verse 2', $translations($id) === ['kept' => $v2['lines'][0]], json_encode($translations($id)));

/* The writer itself, as the importers and the language tools call it. */
require_once $inc . '/db_mysql.php';
require_once $inc . '/lyric_lines_sync.php';
require_once $inc . '/lyric_lines_read.php';

echo "\nthe shared writer\n";
[$id, $ids] = $make([$v1, $ch, $v2]);
$db->query("UPDATE tblSongComponents SET Label = 'Kyrie' WHERE Id = {$ids[2]}");
$comps = lyricLinesEditableComponents($db, $id);
$moved = [$comps[2], $comps[0], $comps[1]];
unset($moved[0]['label'], $moved[1]['label'], $moved[2]['label']);
lyricLinesWriteComponents($db, $id, $moved);
$label = $db->query("SELECT Id FROM tblSongComponents WHERE SongId = '{$id}' AND Label = 'Kyrie'")->fetch_all(MYSQLI_ASSOC);
ok('a name the caller did not mention follows its section', count($label) === 1 && (int)$label[0]['Id'] === $ids[2], json_encode($label));
[$id, $ids] = $make([$v1, $ch]);
lyricLinesWriteComponents($db, $id, [$v1, $sec('chorus', 0, 'sing the invented chorus', 'over and over')]);
ok('a caller with no ids still updates the rows in place', array_column($stored($id), 0) === $ids, json_encode($stored($id)));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
