<?php

declare(strict_types=1);

/**
 * iHymns — the API for details shared by linked songs (#2441, plan step 11)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: asks the real api.php to compare, preview, copy, undo, answer and join,
 * and checks who is let in, what each refusal says, and the warning about songs
 * confirmed out of copyright (D-194).
 *
 * DETAILED: real requests to a throw-away server and database. Without
 * IHYMNS_TEST_DSN it prints SKIP: NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-linked-details-api.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}
$is = static function (string $label, mixed $want, mixed $got): void { chk($label, $got === $want, 'got ' . json_encode($got)); };

$ctx = lh_boot('ihymns_t2441_api');
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
$db = $ctx['db'];
$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;

$tokens = [];
foreach ([7001 => 'editor', 7002 => 'user'] as $uid => $role) {
    $tokens[$role] = bin2hex(random_bytes(32));
    $db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, Role, IsActive) VALUES ({$uid}, '{$role}', 'x', '{$role}', 1)");
    $db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $tokens[$role]) . "', {$uid}, NOW() + INTERVAL 1 DAY)");
}
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('AA', 'A', 1, 0), ('BB', 'B', 1, 0), ('CC', 'C', 1, 0), ('DD', 'D', 1, 0)");
foreach (['AA-1', 'BB-1', 'CC-1', 'DD-1'] as $id) {
    [$book, $number] = explode('-', $id);
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$number}, 'Title {$id}', '{$book}', 'en')");
}
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (1, 'AA-1', ''), (1, 'BB-1', ''), (1, 'CC-1', '')");
$db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('AA-1', 'Zed Last')");
/* BB-1 is confirmed for words; CC-1 is only ticked, which is not a confirmation. */
$db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = NOW(), LyricsPdConfirmedBy = 7001 WHERE SongId = 'BB-1'");
$db->query("UPDATE tblSongs SET MusicPublicDomain = 1 WHERE SongId = 'CC-1'");

$get = static fn(string $query, string $role = 'editor'): array
    => lh_call($ctx, 'alpha', 'admin_linked_details', ['bearer' => $tokens[$role] ?? null, 'query' => $query]);
$post = static fn(string $action, array $body, ?string $role = 'editor'): array
    => lh_call($ctx, 'alpha', $action, ['bearer' => $role === null ? null : $tokens[$role], 'body' => $body]);
/* A browser: the sign-in cookie, and whatever Origin it is given. */
$cookie = static function (string $action, array $body, string $origin) use ($ctx, $tokens): array {
    $ch = curl_init($ctx['servers']['alpha'] . '/api.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_COOKIE => 'ihymns_auth=' . $tokens['editor'],
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest', 'Origin: ' . $origin]]);
    $raw = (string)curl_exec($ch);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'data' => (array)json_decode($raw, true), 'raw' => $raw];
};
$answer = static fn(array $r): array => [$r['status'], $r['data']['reason'] ?? ''];
$writers = static fn(string $id): int => (int)$one("SELECT COUNT(*) FROM tblSongWriters WHERE SongId = '{$id}'");

echo "who is let in\n";
$posts = ['admin_linked_details_preview', 'admin_linked_details_apply', 'admin_linked_details_undo', 'admin_linked_details_mark', 'admin_song_link_join'];
$is('linking: a browser from another site is refused', [403, 'csrf'], $answer($cookie('admin_song_link', [], 'https://elsewhere.test')));
foreach ($posts as $action) {
    $is("{$action}: an ordinary user is refused", [403, 'forbidden'], $answer($post($action, [], 'user')));
    $is("{$action}: nobody is told to sign in", [401, 'signed_out'], $answer($post($action, [], null)));
    $is("{$action}: a GET is refused", 405, lh_call($ctx, 'alpha', $action, ['bearer' => $tokens['editor']])['status']);
    $is("{$action}: a browser from another site is refused", [403, 'csrf'], $answer($cookie($action, [], 'https://elsewhere.test')));
}
$is('compare: an ordinary user is refused', [403, 'forbidden'], $answer($get('&song=AA-1', 'user')));
$is('compare: a POST is refused', 405, $post('admin_linked_details', [])['status']);
$listing = static fn(string $query = '', ?string $role = 'editor'): array
    => lh_call($ctx, 'alpha', 'admin_linked_details_groups', ['bearer' => $role === null ? null : $tokens[$role], 'query' => $query]);
$is('compare: nobody is told to sign in', [401, 'signed_out'], $answer(lh_call($ctx, 'alpha', 'admin_linked_details', ['query' => '&song=AA-1'])));
$is('list: nobody is told to sign in', [401, 'signed_out'], $answer($listing('', null)));
$is('list: an ordinary user is refused', [403, 'forbidden'], $answer($listing('', 'user')));
$is('list: a POST is refused', 405, $post('admin_linked_details_groups', [])['status']);

echo "\ncompare\n";
$r = $get('&song=BB-1&source=AA-1');
$d = $r['data'];
chk('the group is found from any of its songs', $r['status'] === 200 && array_keys($d['songs'] ?? []) === ['AA-1', 'BB-1', 'CC-1'], $r['raw']);
$is('with its group and the source asked for', [1, 'AA-1'], [$d['groupId'] ?? 0, $d['sourceId'] ?? '']);
$is('confirmation is told per copy', [true, false], [$d['songs']['BB-1']['publicDomain']['words']['confirmed'] ?? null, $d['songs']['CC-1']['publicDomain']['music']['confirmed'] ?? null]);
chk('the detail list is sent, without server names', ($d['fields'][0] ?? null) === ['key' => 'writers', 'label' => 'Writers', 'side' => 'words', 'mode' => 'people'] && !str_contains($r['raw'], 'ed2_'));
chk('nothing internal is sent, and empty maps stay maps', !str_contains($r['raw'], 'titleKeys') && str_contains($r['raw'], '"unavailable":{}'));
$is('no copies yet', [], $d['batches'] ?? null);
$is('a song linked to nothing', [409, 'not_linked'], $answer($get('&song=DD-1')));
$is('no song at all', [422, 'bad_request'], $answer($get('')));
$is('a narrowed comparison', ['AA-1', 'CC-1'], array_keys($get('&song_ids=AA-1,CC-1')['data']['songs'] ?? []));
$is('no words unless asked', false, isset($d['words']) || isset($d['songs']['AA-1']['lines']));
foreach (['AA-1' => 'first line', 'CC-1' => 'third line', 'BB-1' => 'second line'] as $id => $line) {
    $db->query("INSERT INTO tblLyrics (SongId) VALUES ('{$id}')");
    $lyrics = (int)$db->insert_id;
    $db->query("INSERT INTO tblSongComponents (SongId, Type, Number, SortOrder) VALUES ('{$id}', 'verse', 1, 0)");
    $db->query("INSERT INTO tblLyricLines (LyricsId, ComponentId, LineText, SortOrder) VALUES ({$lyrics}, " . (int)$db->insert_id . ", '{$line}', 0)");
}
$is('the words of the copy-from song and one other copy', ['AA-1' => ['first line'], 'CC-1' => ['third line']], $get('&song=BB-1&source=AA-1&words=cc-1')['data']['words'] ?? null);
$is('words of the copy-from song alone', [422, 'bad_request'], $answer($get('&song=AA-1&source=AA-1&words=AA-1')));
$is('words of a song outside the comparison', [422, 'bad_request'], $answer($get('&song=AA-1&words=DD-1')));
$db->query("DELETE FROM tblSongComponents");
$db->query("DELETE FROM tblLyrics");
$r = $listing();
$is('the list: the one set, with what differs', [200, 1, ['AA-1', 'BB-1', 'CC-1'], ['writers', 'altTitles'], null],
    [$r['status'], $r['data']['checked'] ?? null, array_column($r['data']['groups'][0]['songs'] ?? [], 'songId'), $r['data']['groups'][0]['differs'] ?? null, $r['data']['next'] ?? null]);
$is('the list: carry on after it', [[], 0, null], array_values(array_intersect_key($listing('&after=1')['data'], ['groups' => 1, 'checked' => 1, 'next' => 1])));

$db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = 'CC-1'");
$is('song= naming a removed song', [404, 'not_found'], $answer($get('&song=CC-1')));
$is('...also with the copies named', [404, 'not_found'], $answer($get('&song=CC-1&song_ids=AA-1,BB-1')));
$is('...the rest of the group is still shown from a song that is there', 200, $get('&song=AA-1')['status']);
$db->query("UPDATE tblSongs SET IsDeleted = 0 WHERE SongId = 'CC-1'");
$is('song= naming no song at all', [404, 'not_found'], $answer($get('&song=ZZ-9')));

echo "\npreview\n";
$want = ['sourceId' => 'AA-1', 'choices' => ['BB-1' => ['writers' => 'fill'], 'CC-1' => ['writers' => 'fill']]];
$before = $one('CHECKSUM TABLE tblSongWriters');
$r = $post('admin_linked_details_preview', $want);
$p = $r['data'];
$is('it answers', [200, true, 2, []], [$r['status'], $p['ok'] ?? null, $p['changes'] ?? null, $p['blocked'] ?? null]);
$is('it gives back what apply needs', ['AA-1', $want['choices'], ['AA-1', 'BB-1', 'CC-1']], [$p['sourceId'], $p['choices'], array_keys($p['fingerprints'])]);
$is('only the confirmed copy is warned about', [['BB-1', true, false, ['writers']]],
    array_map(static fn(array $w): array => [$w['songId'], $w['words'], $w['music'], $w['fields']], $p['warnings'] ?? []));
chk('...in words that name it', str_contains($p['warnings'][0]['message'] ?? '', 'BB-1 is confirmed out of copyright (words)'));
$is('a confirmed copy with nothing ticked is not warned about', [],
    $post('admin_linked_details_preview', ['sourceId' => 'AA-1', 'songIds' => ['BB-1'], 'choices' => new stdClass()])['data']['warnings'] ?? null);
$r = $post('admin_linked_details_preview', ['sourceId' => 'AA-1', 'choices' => ['BB-1' => ['title' => 'replace']]]);
$is('something that cannot be done is listed', [200, 'title'], [$r['status'], $r['data']['blocked'][0]['field'] ?? '']);
$is('no source named', [422, 'bad_request'], $answer($post('admin_linked_details_preview', ['songIds' => ['BB-1']])));
$is('a song outside the group', [409, 'not_linked'], $answer($post('admin_linked_details_preview', ['sourceId' => 'AA-1', 'songIds' => ['DD-1']])));
$is('a preview writes nothing', $before, $one('CHECKSUM TABLE tblSongWriters'));

echo "\nanswer\n";
$mark = ['sourceId' => 'AA-1', 'songId' => 'BB-1', 'kind' => 'words', 'answer' => 'same', 'fingerprints' => $p['fingerprints']];
$is('saved', [200, true], [($r = $post('admin_linked_details_mark', $mark))['status'], $r['data']['ok'] ?? null]);
$is('...once', 1, (int)$one('SELECT COUNT(*) FROM tblSongLinkAnswers'));
$is('the old fingerprints are now out of date', [409, 'changed_since_preview'], $answer($post('admin_linked_details_mark', $mark)));
$is('an answer that does not exist', [422, 'bad_answer'], $answer($post('admin_linked_details_mark', ['answer' => 'perhaps'] + $mark)));

$ask = ['sourceId' => 'aa-1', 'songId' => 'cc-1', 'kind' => 'words', 'answer' => 'same', 'fingerprints' => $get('&song=aa-1&source=aa-1')['data']['songs'] ?? []];
$ask['fingerprints'] = array_map(static fn(array $s): string => $s['fingerprint'], $ask['fingerprints']);
$is('an answer about songs named in small letters is saved', 200, $post('admin_linked_details_mark', $ask)['status']);
$is('...under the stored ids, and is read back', [['AA-1', 'CC-1'], 'person'],
    [$db->query("SELECT SongIdA, SongIdB FROM tblSongLinkAnswers WHERE SongIdB = 'CC-1'")->fetch_row(), $get('&song=aa-1&source=aa-1')['data']['songs']['CC-1']['answers']['words']['from'] ?? null]);

echo "\naccept a difference\n";
$prints = static fn(): array => array_map(static fn(array $s): string => $s['fingerprint'], $get('&song=AA-1&source=AA-1')['data']['songs']);
$old = $post('admin_linked_details_preview', $want)['data'];
$accept = ['sourceId' => 'AA-1', 'songId' => 'BB-1', 'field' => 'writers', 'accepted' => true, 'fingerprints' => $prints()];
foreach (['both an answer and a difference' => $accept + ['kind' => 'words', 'answer' => 'same'], 'neither' => ['field' => 1, 'kind' => 1],
          'accepted left out' => array_diff_key($accept, ['accepted' => 1]), 'accepted as a word' => ['accepted' => 'true'] + $accept] as $label => $body) {
    if ($label === 'neither') { $body = array_diff_key($accept, ['field' => 1, 'accepted' => 1]); }
    $is("refused: {$label}", [422, 'bad_request'], $answer($post('admin_linked_details_mark', $body)));
}
$is('refused: no such detail', [422, 'bad_field'], $answer($post('admin_linked_details_mark', ['field' => 'title'] + $accept)));
$is('refused: nothing differs', [422, 'no_difference'], $answer($post('admin_linked_details_mark', ['field' => 'ccli'] + $accept)));
$is('...and nothing was written', 0, (int)$one('SELECT COUNT(*) FROM tblSongDetailDifferences'));
$r = $post('admin_linked_details_mark', $accept);
$is('accepted', [200, true, 'writers', true], [$r['status'], $r['data']['ok'] ?? null, $r['data']['field'] ?? null, $r['data']['accepted'] ?? null]);
$is('an apply from before the mark is refused', [409, 'changed_since_preview'],
    $answer($post('admin_linked_details_apply', ['sourceId' => 'AA-1', 'choices' => $old['choices'], 'fingerprints' => $old['fingerprints'], 'previewKey' => $old['previewKey']])));
$r = $get('&song=AA-1&source=AA-1');
$is('compare says who accepted it', 'editor', $r['data']['accepted']['BB-1']['writers']['by'] ?? null);
$is('...and no longer counts it out of step', [true, false, true], [in_array('writers', $r['data']['differences']['BB-1'], true),
    in_array('writers', $r['data']['outOfStep']['BB-1'], true), in_array('writers', $r['data']['outOfStep']['CC-1'], true)]);
$hashHeld = (string)$one('SELECT ValueHash FROM tblSongDetailDifferences LIMIT 1');
$shownPreview = $post('admin_linked_details_preview', ['sourceId' => 'AA-1', 'songIds' => ['BB-1']]);
chk('neither reply holds the stored hashes', $hashHeld !== '' && !str_contains($r['raw'] . $shownPreview['raw'], $hashHeld) && !preg_match('/"accepted":\{"[0-9a-f]{32}"/', $r['raw']));
chk('a copy with nothing accepted is still a map', str_contains($r['raw'], '"CC-1":{}'));
$row = $shownPreview['data']['plan']['BB-1']['writers'];
$is('the preview row says so, is offered and is not ticked', ['editor', false, true, false],
    [$row['accepted']['by'] ?? null, $row['tick'], isset($row['offers']['fill']), isset($shownPreview['data']['choices']['BB-1']['writers'])]);
$r = $post('admin_linked_details_mark', ['accepted' => false, 'fingerprints' => $prints()] + $accept);
$is('taken back', [200, 0], [$r['status'], (int)$one('SELECT COUNT(*) FROM tblSongDetailDifferences')]);

echo "\napply and undo\n";
$is('a preview older than the answer is refused', [409, 'changed_since_preview'], $answer($post('admin_linked_details_apply', $p)));
$p = $post('admin_linked_details_preview', $want)['data'];
$send = ['sourceId' => $p['sourceId'], 'choices' => $p['choices'], 'fingerprints' => $p['fingerprints'], 'previewKey' => $p['previewKey'] ?? ''];
/* Apply is tied to what the preview showed, so its warnings cannot be skipped. */
$before = $one('CHECKSUM TABLE tblSongWriters');
$is('apply with no preview key', [422, 'bad_request'], $answer($post('admin_linked_details_apply', array_diff_key($send, ['previewKey' => 1]))));
$is('...or an empty one', [422, 'bad_request'], $answer($post('admin_linked_details_apply', ['previewKey' => ''] + $send)));
$db->query("INSERT INTO tblSongWriters (SongId, Name) VALUES ('CC-1', 'Zed Last')");
$q = $post('admin_linked_details_preview', ['sourceId' => 'AA-1', 'songIds' => ['CC-1'], 'choices' => ['BB-1' => ['writers' => 'fill']]])['data'];
$is('apply copying from a song the preview did not use', [409, 'not_as_previewed'],
    $answer($post('admin_linked_details_apply', ['sourceId' => 'CC-1', 'choices' => $q['choices'], 'fingerprints' => $q['fingerprints'], 'previewKey' => $q['previewKey'] ?? 'x'])));
$db->query("DELETE FROM tblSongWriters WHERE SongId = 'CC-1'");
$is('apply with fewer actions than previewed', [409, 'not_as_previewed'], $answer($post('admin_linked_details_apply', ['choices' => ['BB-1' => ['writers' => 'fill']]] + $send)));
$db->query("UPDATE tblSongs SET LyricsPdConfirmedAt = NOW(), LyricsPublicDomain = 1 WHERE SongId = 'CC-1'");
$is('a copy confirmed out of copyright after the preview', [409, 'not_as_previewed'], $answer($r = $post('admin_linked_details_apply', $send)));
$is('...says so', 'This is not what the preview showed. Nothing was written. Preview again.', $r['data']['error'] ?? '');
$db->query("UPDATE tblSongs SET LyricsPdConfirmedAt = NULL, LyricsPublicDomain = 0 WHERE SongId = 'CC-1'");
$is('...and nothing was written by any of them', $before, $one('CHECKSUM TABLE tblSongWriters'));
$r = $post('admin_linked_details_apply', $send);
$batch = (int)($r['data']['batchId'] ?? 0);
$is('applied', [200, true], [$r['status'], $batch > 0]);
$is('...to both copies', [1, 1], [$writers('BB-1'), $writers('CC-1')]);
$is('the confirmation is kept', 1, (int)$one("SELECT COUNT(*) FROM tblSongs WHERE SongId = 'BB-1' AND LyricsPdConfirmedAt IS NOT NULL"));
$is('the copy is listed for the group', [$batch], array_column($get('&song=AA-1')['data']['batches'] ?? [], 'id'));
$r = $post('admin_linked_details_undo', ['batchId' => $batch]);
$is('undone', [200, 'undone', 0, 0], [$r['status'], $r['data']['batchStatus'] ?? '', $writers('BB-1'), $writers('CC-1')]);
$is('a second undo', [409, 'already_undone'], $answer($post('admin_linked_details_undo', ['batchId' => $batch])));
$is('an unknown change', [404, 'not_found'], $answer($post('admin_linked_details_undo', ['batchId' => 999999])));
$is('no change named', [422, 'bad_request'], $answer($post('admin_linked_details_undo', [])));
$is('a browser from this site is let in', [409, 'already_undone'], $answer($cookie('admin_linked_details_undo', ['batchId' => $batch], $ctx['servers']['alpha'])));

echo "\nseeing is not changing\n";
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('entitlements_overrides', '" . $db->real_escape_string((string)json_encode(['bulk_edit_songs' => ['admin']])) . "')");
foreach (['admin_linked_details_preview', 'admin_linked_details_apply', 'admin_linked_details_undo'] as $action) {
    $is("{$action} needs bulk_edit_songs", [403, 'forbidden'], $answer($post($action, $want)));
}
$is('compare still works with edit_songs', 200, $get('&song=AA-1')['status']);

echo "\njoin two groups\n";
$db->query("DELETE FROM tblSongLinks");
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (1, 'AA-1', ''), (1, 'BB-1', ''), (2, 'CC-1', ''), (2, 'DD-1', '')");
$groups = static fn(): int => (int)$one('SELECT COUNT(DISTINCT GroupId) FROM tblSongLinks');
foreach ([['song_ids' => ['AA-1', 'CC-1']], ['song_ids' => ['AA-1', 'CC-1'], 'preview' => 'false']] as $body) {
    $r = $post('admin_song_link_join', $body);
    $is('anything but preview:false only shows the lists', [200, true, ['1' => ['AA-1', 'BB-1'], '2' => ['CC-1', 'DD-1']], 2], [$r['status'], $r['data']['preview'] ?? null, $r['data']['groups'] ?? null, $groups()]);
}
$shownGroups = ['1' => ['AA-1', 'BB-1'], '2' => ['CC-1', 'DD-1']];
$join = ['song_ids' => ['AA-1', 'CC-1'], 'preview' => false];
$is('joining without saying what was shown', [400, 'bad_request'], $answer($post('admin_song_link_join', $join)));
$is('a group that differs from the one shown', [409, 'changed_since_preview'], $answer($post('admin_song_link_join', $join + ['groups' => ['1' => ['AA-1'], '2' => ['CC-1', 'DD-1']]])));
$is('a group number that differs', [409, 'changed_since_preview'], $answer($post('admin_song_link_join', $join + ['groups' => ['1' => ['AA-1', 'BB-1'], '3' => ['CC-1', 'DD-1']]])));
$is('...and nothing was joined', 2, $groups());
$db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = 'DD-1'");
$is('a removed song is marked in the lists', ['DD-1'], $post('admin_song_link_join', ['song_ids' => ['AA-1', 'CC-1']])['data']['removed'] ?? null);
$db->query("UPDATE tblSongs SET IsDeleted = 0 WHERE SongId = 'DD-1'");
$is('...and none when there is none', [], $post('admin_song_link_join', ['song_ids' => ['AA-1', 'CC-1']])['data']['removed'] ?? null);
/* The order within a list does not matter. */
$r = $post('admin_song_link_join', $join + ['groups' => ['2' => ['DD-1', 'CC-1'], '1' => ['BB-1', 'AA-1']]]);
$is('joined', [200, false, 1], [$r['status'], $r['data']['preview'] ?? null, $groups()]);
$is('already one group', [409, 'not_two_groups'], $answer($post('admin_song_link_join', ['song_ids' => ['AA-1', 'CC-1']])));
$is('too few songs', [400, 'bad_request'], $answer($post('admin_song_link_join', ['song_ids' => ['AA-1']])));
$is('a song that is not there', [404, 'not_found'], $answer($post('admin_song_link_join', ['song_ids' => ['AA-1', 'ZZ-9']])));
$db->query("DELETE FROM tblSongLinks WHERE SongId IN ('CC-1', 'DD-1')");
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('AA-2', 2, 'Other', 'AA', 'en')");
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (2, 'AA-2', ''), (2, 'CC-1', '')");
$is('two songs of one songbook are not joined', [422, 'same_songbook'],
    $answer($post('admin_song_link_join', ['song_ids' => ['AA-1', 'AA-2'], 'preview' => false, 'groups' => ['1' => ['AA-1'], '2' => ['AA-2']]])));
/* The page names the songbook without reading the server's sentence, and names each song (step 13). */
$is('...and names the songbook', 'AA', $post('admin_song_link_join', ['song_ids' => ['AA-1', 'AA-2']])['data']['songbook'] ?? null);
$db->query("DELETE FROM tblSongLinks WHERE SongId = 'CC-1'");
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (3, 'CC-1', '')");
$r = $post('admin_song_link_join', ['song_ids' => ['AA-1', 'CC-1']]);
$names = $r['data']['songs'] ?? [];
$row = $db->query("SELECT Title, SongbookAbbr, Number FROM tblSongs WHERE SongId = 'CC-1'")->fetch_assoc();
$is('a preview names every song it lists', [['AA-1', 'BB-1', 'CC-1'], ['title' => $row['Title'], 'songbook' => $row['SongbookAbbr'], 'number' => (int)$row['Number']]],
    [array_keys($names), $names['CC-1'] ?? null]);

echo "\nwhen something breaks\n";
$db->query('ALTER TABLE tblSongAlternativeTitles CHANGE SortOrder zz_sort INT NOT NULL DEFAULT 0');
$r = $get('&song=BB-1');
$is('a failed compare says why in one word', [500, 'server_error'], $answer($r));
$is('...and the log names the song asked about', 'BB-1', $one("SELECT EntityId FROM tblActivityLog WHERE Action = 'api.admin_linked_details' AND Result = 'error' ORDER BY Id DESC LIMIT 1"));
$db->query('ALTER TABLE tblSongAlternativeTitles CHANGE zz_sort SortOrder INT NOT NULL DEFAULT 0');
$db->query("UPDATE tblSongLinks SET GroupId = IF(SongId IN ('AA-1', 'BB-1'), 1, 2) WHERE SongId IN ('AA-1', 'BB-1', 'CC-1', 'DD-1')");
$db->query("DELETE FROM tblSongLinks WHERE SongId NOT IN ('AA-1', 'BB-1')");
$db->query("INSERT INTO tblSongLinks (GroupId, SongId, Note) VALUES (2, 'CC-1', ''), (2, 'DD-1', '')");
$db->query("CREATE TRIGGER zz_fail BEFORE UPDATE ON tblSongLinks FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'zz planted'");
$is('so does a failed join', [500, 'server_error'],
    $answer($post('admin_song_link_join', ['song_ids' => ['AA-1', 'CC-1'], 'preview' => false, 'groups' => ['1' => ['AA-1', 'BB-1'], '2' => ['CC-1', 'DD-1']]])));
$db->query('DROP TRIGGER zz_fail');

echo "\nbefore the database card is run\n";
$db->query('RENAME TABLE tblSongDetailBatches TO zz_batches');
$is('compare says so', [409, 'not_ready'], $answer($get('&song=AA-1')));
$is('so does the list', [409, 'not_ready'], $answer($listing()));
$db->query("UPDATE tblAppSettings SET SettingValue = '{}' WHERE SettingKey = 'entitlements_overrides'");
$is('preview says so', [409, 'not_ready'], $answer($post('admin_linked_details_preview', $want)));
$db->query('RENAME TABLE zz_batches TO tblSongDetailBatches');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
