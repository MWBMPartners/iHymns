<?php

declare(strict_types=1);

/**
 * iHymns — running orders move with their sections in the song editor (#2489)
 *
 * ELI5: a running order says "play section 0, then 2". Deleting, moving or
 * pasting over sections used to leave the numbers alone, so the wrong words were
 * played. Now the server moves the numbers with the sections.
 *
 * Real api2.php and database when IHYMNS_TEST_DSN is set (otherwise NOT RUN).
 * All words here are invented.
 *
 *   php tests/php/test-editor-running-orders.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : " - {$detail}") . "\n"; }
}

$ctx = lh_boot('ihymns_t2489_orders');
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
$abc = [
    $sec('verse', 1, 'invented morning on the hill', 'a lantern by the door', 'the quiet river turns'),
    $sec('chorus', 0, 'sing the invented chorus', 'over and again'),
    $sec('verse', 2, 'a second verse of nothing real', 'with words we made ourselves', 'to end the little song'),
];
$n = 0;
/* A new song with the given sections, a main order and two named ones. Returns [songId, section ids]. */
$make = static function (array $sections, ?string $main = '[0,1,2,1]', ?array $named = ['Full' => '[2,1,0]', 'Short' => '[0,1]']) use ($db, $send, &$n): array {
    $id = 'TST-' . (++$n);
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$n}, 'Song {$n}', 'TST', 'en')");
    $r = $send('components_replace', ['songId' => $id, 'components' => $sections, 'mode' => 'replace']);
    if (($r['ok'] ?? false) !== true) { echo "set-up failed: {$r['_raw']}\n"; exit(1); }
    $db->query("UPDATE tblSongs SET ArrangementJson = " . ($main === null ? 'NULL' : "'{$main}'") . " WHERE SongId = '{$id}'");
    foreach ($named ?? [] as $name => $json) {
        $db->query("INSERT INTO tblSongArrangements (SongId, Name, ComponentOrderJson) VALUES ('{$id}', '{$name}', '{$json}')");
    }
    return [$id, array_column($r['components'], 'id')];
};
$main = static fn(string $id): mixed => json_decode((string)$db->query("SELECT ArrangementJson FROM tblSongs WHERE SongId = '{$id}'")->fetch_row()[0], true);
$named = static fn(string $id, string $name): mixed => json_decode((string)$db->query("SELECT ComponentOrderJson FROM tblSongArrangements WHERE SongId = '{$id}' AND Name = '{$name}'")->fetch_row()[0], true);
$all = static fn(string $id): array => [$main($id), $named($id, 'Full'), $named($id, 'Short')];
$show = static fn(array $r, string $id): string => json_encode([$r['_raw'], $all($id)]);
$log = static fn(string $id): string => (string)($db->query("SELECT GROUP_CONCAT(Details) FROM tblActivityLog WHERE Action = 'song.running_order.changed' AND EntityId = '{$id}'")->fetch_row()[0] ?? '');

echo "delete\n";
[$id, $ids] = $make($abc);
$r = $send('component_delete', ['songId' => $id, 'componentId' => $ids[1]]);
ok('the deleted section leaves every order and the rest move up', $all($id) === [[0, 1], [1, 0], [0]], $show($r, $id));
ok('the answer carries the new main order', ($r['arrangement'] ?? null) === [0, 1], $r['_raw']);
ok('the old orders are in the activity log', str_contains($log($id), '[0,1,2,1]') && str_contains($log($id), '[2,1,0]'), $log($id));
[$id, $ids] = $make($abc, '[1,1]', ['Full' => '[1]', 'Short' => '[0,2]']);
$r = $send('component_delete', ['songId' => $id, 'componentId' => $ids[1]]);
ok('an order with nothing left is cleared', $all($id) === [null, [], [0, 1]], $show($r, $id));
[$id, $ids] = $make($abc);
$r = $send('component_delete', ['songId' => $id, 'componentId' => 999999]);
ok('a section that is not there changes nothing', $all($id) === [[0, 1, 2, 1], [2, 1, 0], [0, 1]], $show($r, $id));

echo "\nreorder\n";
[$id, $ids] = $make($abc);
$r = $send('component_reorder', ['songId' => $id, 'order' => [$ids[2], $ids[0], $ids[1]]]);
ok('the orders follow the sections', $all($id) === [[1, 2, 0, 2], [0, 2, 1], [1, 2]] && ($r['arrangement'] ?? null) === [1, 2, 0, 2], $show($r, $id));

echo "\npositions are counted as readers count them\n";
[$id, $ids] = $make([$sec('verse', 9), $abc[0], $abc[1]], '[1,0]', null);   // the first section has no lines
$r = $send('component_reorder', ['songId' => $id, 'order' => [$ids[0], $ids[2], $ids[1]]]);
ok('an empty section has no number', $main($id) === [0, 1], json_encode([$r['_raw'], $main($id)]));

echo "\npaste and reflow\n";
[$id] = $make($abc);
$r = $send('components_replace', ['songId' => $id, 'mode' => 'replace',
    'components' => [$abc[2], $sec('bridge', 0, 'a brand new bridge'), $abc[0], $abc[1]]]);
ok('unchanged sections are followed', $all($id) === [[2, 3, 0, 3], [0, 3, 2], [2, 3]] && ($r['arrangement'] ?? null) === [2, 3, 0, 3], $show($r, $id));
ok('nothing is reported as cleared', !isset($r['runningOrderNote']), $r['_raw']);
[$id] = $make($abc);
$typo = $abc; $typo[0]['lines'][1] = 'a lantern by the door,';
$r = $send('components_replace', ['songId' => $id, 'mode' => 'replace', 'components' => $typo]);
ok('one corrected line keeps the same section', $all($id) === [[0, 1, 2, 1], [2, 1, 0], [0, 1]], $show($r, $id));
[$id] = $make($abc);
$r = $send('components_replace', ['songId' => $id, 'mode' => 'replace',
    'components' => [$abc[0], $abc[1], $sec('verse', 2, 'entirely different words now', 'nothing of the old remains')]]);
ok('rewritten words are not guessed at', $all($id) === [null, [], [0, 1]], $show($r, $id));
ok('the person is told', str_contains((string)($r['runningOrderNote'] ?? ''), 'running order') && str_contains((string)($r['runningOrderNote'] ?? ''), 'Full')
    && array_key_exists('arrangement', $r) && $r['arrangement'] === null, $r['_raw']);
ok('the old orders are in the activity log', str_contains($log($id), '[0,1,2,1]') && str_contains($log($id), '[2,1,0]'), $log($id));
[$id] = $make([$abc[0], $abc[1], $abc[2], $abc[1]], '[0,1,2,3]', null);
$r = $send('components_replace', ['songId' => $id, 'mode' => 'replace', 'components' => [$abc[0], $abc[1], $abc[2]]]);
ok('a repeated chorus merged into one still plays the same words', $main($id) === [0, 1, 2, 1], json_encode([$r['_raw'], $main($id)]));
[$id] = $make($abc);
$r = $send('components_replace', ['songId' => $id, 'mode' => 'append', 'components' => [$sec('bridge', 0, 'an added bridge')]]);
ok('adding at the end leaves the orders alone', $all($id) === [[0, 1, 2, 1], [2, 1, 0], [0, 1]], $show($r, $id));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
