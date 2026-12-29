<?php

declare(strict_types=1);

/**
 * iHymns — the first edit of a song with no history keeps a copy of the original (#1601, D-173)
 *
 * ELI5
 * ----
 * The old song editor saved the song as it was before you changed it. The new editor saves the
 * song only AFTER each change, so for a song that had never been edited the original words were
 * gone after the first change. Now the new editor saves a copy called `baseline` first, and if
 * that copy cannot be saved it changes nothing.
 *
 * WHAT IT PROVES (real api2.php, real requests, real database)
 *   1. a first section edit leaves the original words in a `baseline` row, then the edit's own row
 *      (the 15-second rule must not swallow it) chained to it;
 *   2. a song that already has history gets no extra copy;
 *   3. writes that name a list of songs, a song `id` (delete) or a media file are covered too;
 *      a read that lists songs, or a song that does not exist, adds nothing;
 *   4. when the copy cannot be saved the write is refused (500 baseline_copy_failed).
 *   5. `revision_restore` with side `before` puts back the old editor's pre-edit copy, offered
 *      only on the song's oldest row.
 *
 * Part 0 reads the source and always runs. The rest needs IHYMNS_TEST_DSN; without it they are
 * NOT RUN (said loudly).
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-revision-baseline.php
 *
 * Mutation log (made, seen red, restored): the gate call removed (1, 3, 4 red); `Action <> 'baseline'`
 * removed from the 15-second check (1 red); the strict flag dropped from the baseline copy (4 red).
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$pass = 0; $fail = 0;
function ok(string $label, bool $cond): void { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label}\n"; } }

echo "0. the source\n";
$code = '';
foreach (token_get_all((string)file_get_contents($web . '/manage/editor/api2.php')) as $t) {
    $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $t[1]) : $t;
}
$gate = strpos($code, 'ed2_baselineBeforeWrite($db,');
$switch = strpos($code, 'switch ($action) {');
ok('the one shared call is made before any action runs', $gate !== false && $switch !== false && $gate < $switch && substr_count($code, 'ed2_baselineBeforeWrite($db,') === 1);

$ctx = lh_boot('ihymns_t1601_baseline');
if ($ctx === null) {
    echo "  SKIP  no database - the request tests are NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail ? 1 : 0);
}
$db = $ctx['db'];
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });

$token = bin2hex(random_bytes(32));
$db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES (7001, 'ed', 'x', 'global_admin', 1)");
$db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $token) . "', 7001, NOW() + INTERVAL 1 DAY)");
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test book', 1, 0)");

function call(array $ctx, string $token, string $action, array $body): array
{
    $ch = curl_init($ctx['servers']['alpha'] . '/manage/editor/api2.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
    $raw = (string)curl_exec($ch);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'data' => json_decode($raw, true) ?: [], 'raw' => $raw];
}
function mkSong(\mysqli $db, string $id): void
{
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', NULL, 'Original title', 'TST', 'en')");
}
/** @return list<array> the song's history rows, oldest first */
function rows(\mysqli $db, string $id): array
{
    return $db->query("SELECT Action, UserId, PreviousData, NewData FROM tblSongRevisions WHERE SongId = '{$id}' ORDER BY Id")->fetch_all(MYSQLI_ASSOC);
}
function actions(\mysqli $db, string $id): array { return array_column(rows($db, $id), 'Action'); }

echo "\n1. the first edit\n";
mkSong($db, 'TST-1');
$r = call($ctx, $token, 'component_upsert', ['songId' => 'TST-1', 'component' => ['type' => 'verse', 'number' => 1, 'lines' => ['the first words']]]);
$db->query("DELETE FROM tblSongRevisions WHERE SongId = 'TST-1'");   // start again from a song with words and no history
$compId = (int)($db->query("SELECT Id FROM tblSongComponents WHERE SongId = 'TST-1'")->fetch_row()[0] ?? 0);
$r = call($ctx, $token, 'component_upsert', ['songId' => 'TST-1', 'component' => ['id' => $compId, 'type' => 'verse', 'number' => 1, 'lines' => ['changed words']]]);
ok('the edit is saved', $r['status'] === 200 && $compId > 0);
$h = rows($db, 'TST-1');
ok('history holds the original copy and then the edit', array_column($h, 'Action') === ['baseline', 'component']);
ok('the original copy has the words as they were', isset($h[0]) && str_contains((string)$h[0]['NewData'], 'the first words') && !str_contains((string)$h[0]['NewData'], 'changed words'));
ok('the copy is nobody\'s edit (no person against it)', isset($h[0]) && $h[0]['UserId'] === null);
ok('the edit row follows on from it', isset($h[1]) && $h[1]['PreviousData'] === $h[0]['NewData'] && str_contains((string)$h[1]['NewData'], 'changed words'));

echo "\n2. a song that already has history\n";
call($ctx, $token, 'metadata_field_update', ['songId' => 'TST-1', 'field' => 'title', 'value' => 'New title']);
ok('no second original copy', count(array_keys(actions($db, 'TST-1'), 'baseline', true)) === 1);

echo "\n3. the other ways a write names a song\n";
foreach (['TST-2', 'TST-3', 'TST-4', 'TST-5', 'TST-6'] as $id) { mkSong($db, $id); }
$r = call($ctx, $token, 'bulk_verify', ['songIds' => ['TST-2', 'TST-3'], 'verified' => true]);
ok('a list of songs: each gets its copy', $r['status'] === 200 && actions($db, 'TST-2') === ['baseline'] && actions($db, 'TST-3') === ['baseline']);
/* Decoded, not matched as text: MySQL and MariaDB space stored JSON differently. */
ok('...taken before the change', (json_decode((string)(rows($db, 'TST-2')[0]['NewData'] ?? ''), true)['song']['Verified'] ?? null) === 0);
$r = call($ctx, $token, 'delete_song', ['id' => 'TST-4']);
ok('delete, which sends `id`, gets one', $r['status'] === 200 && in_array('baseline', actions($db, 'TST-4'), true));
$db->query("INSERT INTO tblSongMedia (Id, SongId, Kind, FileName, MimeType, SizeBytes, Sha256, StorageBackend, StoragePath) VALUES (8001, 'TST-5', 'audio', 'a.mp3', 'audio/mpeg', 1, REPEAT('a', 64), 'filesystem', 'x/a.mp3')");
call($ctx, $token, 'media_update', ['mediaId' => 8001, 'annotation' => 'n']);
ok('a media write, which sends only the file\'s number, gets one', (actions($db, 'TST-5')[0] ?? '') === 'baseline');
call($ctx, $token, 'export_songs', ['ids' => ['TST-6']]);
ok('reading a list of songs adds nothing', actions($db, 'TST-6') === []);
call($ctx, $token, 'component_upsert', ['songId' => 'TST-999', 'component' => ['type' => 'verse', 'lines' => ['x']]]);
ok('a song that does not exist adds nothing', actions($db, 'TST-999') === []);

echo "\n5. the copy from before the oldest edit (old-editor rows)\n";
mkSong($db, 'TST-7');
$old = json_encode(['id' => 'TST-7', 'title' => 'Title before the old edit']);
$st = $db->prepare('INSERT INTO tblSongRevisions (SongId, Action, PreviousData, NewData) VALUES (?, ?, ?, ?)');
$id7 = 'TST-7'; $act = 'edit'; $new = json_encode(['id' => 'TST-7', 'title' => 'Original title']);
$st->bind_param('ssss', $id7, $act, $old, $new);
$st->execute();
$oldestId = (int)$db->insert_id;
$st->execute();   // a later row with the same pair
$laterId = (int)$db->insert_id;
$ch = curl_init($ctx['servers']['alpha'] . '/manage/editor/api2.php?action=revision_list&songId=TST-7');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token]]);
$list = array_column(json_decode((string)curl_exec($ch), true)['revisions'] ?? [], null, 'id');
ok('the history says the oldest row has a "before" copy', ($list[$oldestId]['hasBefore'] ?? false) === true);
ok('...and offers it on no other row', isset($list[$laterId]) && empty($list[$laterId]['hasBefore']));
$r = call($ctx, $token, 'revision_restore', ['revisionId' => $oldestId, 'songId' => 'TST-7', 'side' => 'before']);
ok('restoring the "before" copy puts the old title back', $r['status'] === 200 && $db->query("SELECT Title FROM tblSongs WHERE SongId = 'TST-7'")->fetch_row()[0] === 'Title before the old edit');
ok('...after saving a safety copy', in_array('before-restore', actions($db, 'TST-7'), true));
$r = call($ctx, $token, 'revision_restore', ['revisionId' => $oldestId, 'songId' => 'TST-7']);
ok('with no side it still restores the "after" copy', $r['status'] === 200 && $db->query("SELECT Title FROM tblSongs WHERE SongId = 'TST-7'")->fetch_row()[0] === 'Original title');
$r = call($ctx, $token, 'revision_restore', ['revisionId' => $oldestId, 'songId' => 'TST-1', 'side' => 'before']);
ok('another song\'s row is refused', $r['status'] === 409);
$r = call($ctx, $token, 'revision_restore', ['revisionId' => $oldestId, 'side' => 'sideways']);
ok('an unknown side is refused', $r['status'] === 400);
ok('the button asks for the "before" side', str_contains((string)file_get_contents($web . '/manage/editor/v2/revisions-tab.js'), "restore(rev, 'before')")
    && str_contains((string)file_get_contents($web . '/manage/editor/v2/api-client.js'), "side: side || 'after'"));

echo "\n4. the copy cannot be saved\n";
$db->query("DELETE FROM tblSongRevisions WHERE Action = 'baseline'");
$db->query("ALTER TABLE tblSongRevisions ADD CONSTRAINT chkNoBaseline CHECK (Action <> 'baseline')");
$r = call($ctx, $token, 'metadata_field_update', ['songId' => 'TST-6', 'field' => 'title', 'value' => 'Must not land']);
ok('the write is refused', $r['status'] === 500 && ($r['data']['reason'] ?? '') === 'baseline_copy_failed');
ok('...and nothing changed', $db->query("SELECT Title FROM tblSongs WHERE SongId = 'TST-6'")->fetch_row()[0] === 'Original title');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
