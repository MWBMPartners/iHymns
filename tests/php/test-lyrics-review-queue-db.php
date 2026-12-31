<?php

declare(strict_types=1);

/**
 * iHymns — proposed corrections and the review list (#1766 step 3g, D-185)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: sending a correction changes nothing; approving changes only the words,
 * keeping chords and notes with their lines; and a site setting decides whether
 * the sender may approve their own. All words here are invented. Without
 * IHYMNS_TEST_DSN this prints SKIP: NOT RUN.
 */

$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');

require __DIR__ . '/fixtures/import_db.php';
require_once $web . '/includes/import_inbox_store.php';
require_once $web . '/includes/import_inbox_decide.php';
require_once $web . '/includes/lyrics_review_queue.php';
require_once $web . '/includes/SongData.php';

$db = importTestDb('queue');
$user = static function (string $name, string $role) use ($db): int {
    $db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('{$name}', '{$name}', 'x', '{$role}')");
    return (int)$db->insert_id;
};
$amy = $user('amy', 'admin');
$editor = $user('ed', 'editor');
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test', 0, 0)");
$book = (int)$db->insert_id;
$count = static fn(string $t, string $where = '1'): int => (int)$db->query("SELECT COUNT(*) FROM {$t} WHERE {$where}")->fetch_row()[0];
$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;
$setting = static function (?string $value) use ($db): void {
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = 'import_correction_approval'");
    if ($value !== null) { $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('import_correction_approval', '{$value}')"); }
};

$src = (int)importSourceCreate($db, ['kind' => 'images', 'sourceKey' => 'invented'], $amy)['body']['sourceId'];
importCheckRecord($db, $src, 'checked', ['ticked' => true], $amy);
importSourceSetTarget($db, $src, $book);
$n = 0;
$item = static function (string $title, int $number) use ($db, $src, $amy, &$n): int {
    $run = (int)importRunStart($db, $src, ['route' => 'archive', 'clientRef' => sprintf('00000000-0000-0000-0000-%012d', ++$n)], $amy)['body']['runId'];
    importItemsStore($db, $run, [['headingNumber' => (string)$number, 'rawTitle' => $title, 'pageGuess' => $n, 'pageEnd' => $n,
        'bodyLines' => ["{$number}. {$title}", "1. the invented {$title} is rising", 'above the sleepy lane']]]);
    return (int)$db->query("SELECT Id FROM tblImportItems WHERE RunId = {$run}")->fetch_row()[0];
};
$row = static fn(int $id): array => $db->query("SELECT * FROM tblImportItems WHERE Id = {$id}")->fetch_assoc();
/* A song already in the book, with a named section, chords, a note and a line language. */
$song = static function (string $id, int $number) use ($db): void {
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$number}, 'Song {$number}', 'TST', 'en')");
    $db->begin_transaction();
    ed2_persistComponents($db, $id, [
        ['type' => 'verse', 'number' => 1, 'label' => 'Invented name', 'lines' => ['first line here', 'second line here'],
            'chords' => [['G'], ['D']], 'notes' => ['soft', null], 'languages' => [null, 'fr']],
        ['type' => 'chorus', 'number' => 0, 'lines' => ['the chorus line']],
    ]);
    $db->commit();
};
$sections = static fn(string $id): array => ed2_currentComponents($db, $id);
/* The draft a person would send: the song's own sections, by id, with new words. */
$draft = static function (string $id, callable $change) use ($sections): array {
    $c = array_map(static fn(array $s): array => ['id' => $s['id'], 'type' => $s['type'], 'number' => $s['number'], 'lines' => $s['lines']], $sections($id));
    return ['title' => 'A title that is not applied', 'components' => array_values($change($c))];
};
$send = static function (string $songId, array $d, int $number, int $by) use ($db, $item): array {
    $i = $item("kite{$number}", $number);
    importItemEdit($db, $i, 1, $d, $by);
    return [$i, importItemSendCorrection($db, $i, 2, $songId, $by)];
};
$publicData = static function (string $id) use ($db): string {
    $s = (new SongData($db))->getSongById($id);
    return (string)json_encode([$s, $db->query("SELECT * FROM tblSongs WHERE SongId = '{$id}'")->fetch_assoc()]);
};
$entry = static fn(int $i): array => $db->query("SELECT q.* FROM tblLyricsReviewQueue q JOIN tblImportItems i ON i.LyricsId = q.LyricsId WHERE i.Id = {$i}")->fetch_assoc();
$sha = static fn(int $q): string => (string)(lyricsQueueGet($db, $q, $amy)['body']['proposalSha'] ?? '');
$decide = static fn(int $q, string $d, int $by, ?string $note = null, array $o = []): array
    => lyricsQueueDecide($db, $q, $d, $note, $by, $o + ['proposalSha' => $sha($q)]);

echo "sending changes nothing\n";
$song('TST-0001', 1);
$before = [$sections('TST-0001'), $publicData('TST-0001')];
/* A line is added above the others, so everything below it moves. */
$added = $draft('TST-0001', static function (array $c): array { array_unshift($c[0]['lines'], 'a brand new line'); return $c; });
[$a, $r] = $send('TST-0001', $added, 1, $amy);
$got = $row($a);
chk('it is sent', $r['status'] === 200 && $got['State'] === 'correction_sent' && $got['SongId'] === 'TST-0001'
    && $got['LyricsId'] !== null && strlen((string)$got['BaseFingerprint']) === 64, json_encode($r));
chk('the song and its public data are the same', [$sections('TST-0001'), $publicData('TST-0001')] === $before);
chk('the proposed version has no lines and is pending', $count('tblLyricLines', "LyricsId = {$got['LyricsId']}") === 0
    && $one("SELECT Status FROM tblLyrics WHERE Id = {$got['LyricsId']}") === 'pending_review'
    && $count('tblImportItemEvents', "ItemId = {$a} AND Action = 'correction_sent'") === 1
    && $count('tblActivityLog', "Action = 'import.item.correction_sent' AND EntityId = '{$a}'") === 1);
chk('sending again says it is already sent', importItemSendCorrection($db, $a, 3, 'TST-0001', $amy)['body']['alreadySent'] === true
    && $count('tblLyricsReviewQueue') === 1);
chk('a sent correction is not reopened here', (importItemReopen($db, $a, 3, $amy)['body']['reason'] ?? '') === 'answer_in_queue');
$q = (int)$entry($a)['Id'];
$list = lyricsQueueList($db, $amy)['body']['entries'];
chk('it is listed with its sender', count($list) === 1 && $list[0]['queueId'] === $q && $list[0]['sentBy']['id'] === $amy
    && $list[0]['mayApprove'] === true && $list[0]['reason'] === null && $list[0]['otherApprovers'] === null, json_encode($list));
chk('an editor may not see or answer it', (lyricsQueueList($db, $editor)['body']['reason'] ?? '') === 'not_allowed'
    && (lyricsQueueGet($db, $q, $editor)['body']['reason'] ?? '') === 'not_allowed'
    && ($decide($q, 'approved', $editor)['body']['reason'] ?? '') === 'not_allowed');
chk('an answer to words not shown is refused', (lyricsQueueDecide($db, $q, 'approved', null, $amy, ['proposalSha' => 'x'])['body']['reason'] ?? '') === 'changed_elsewhere'
    && (lyricsQueueDecide($db, $q, 'approved', null, $amy)['body']['reason'] ?? '') === 'changed_elsewhere');

echo "\napprove\n";
$get = lyricsQueueGet($db, $q, $amy)['body'];
chk('both versions are shown', $get['songChanged'] === false && count($get['proposed'][0]['lines']) === 3 && count($get['current'][0]['lines']) === 2);
$title = $one("SELECT Title FROM tblSongs WHERE SongId = 'TST-0001'");
$r = $decide($q, 'approved', $amy);
$now = $sections('TST-0001');
chk('approved by the sender under the default', $r['status'] === 200, json_encode($r));
chk('chords, note and language stay with their lines', $now[0]['lines'] === ['a brand new line', 'first line here', 'second line here']
    && $now[0]['chords'] === [null, ['G'], ['D']] && $now[0]['notes'] === [null, 'soft', null] && $now[0]['languages'] === [null, null, 'fr']
    && $now[0]['label'] === 'Invented name' && $now[0]['lineIds'][1] === $before[0][0]['lineIds'][0], json_encode($now));
chk('only the words change', $one("SELECT Title FROM tblSongs WHERE SongId = 'TST-0001'") === $title && $now[1]['lines'] === ['the chorus line']);
$got = $row($a);
chk('item, version and entry are closed', $got['State'] === 'corrected' && $one("SELECT Status FROM tblLyrics WHERE Id = {$got['LyricsId']}") === 'archived'
    && (int)$one("SELECT ApprovedBy FROM tblLyrics WHERE Id = {$got['LyricsId']}") === $amy && (int)$entry($a)['ReviewedBy'] === $amy);
chk('sender and approver are both recorded', (int)$one("SELECT SubmittedBy FROM tblLyrics WHERE Id = {$got['LyricsId']}") === $amy
    && str_contains((string)$one("SELECT Details FROM tblActivityLog WHERE Action = 'lyrics.review.approved'"), '"sentBy":' . $amy));
chk('copies from before and after are kept', $count('tblSongRevisions', "SongId = 'TST-0001' AND Action IN ('baseline', 'import-before', 'import-correction')") === 3);
$revisions = $count('tblSongRevisions');
chk('approving twice changes once', $decide($q, 'approved', $amy)['body']['alreadyDecided'] === true && $count('tblSongRevisions') === $revisions
    && ($decide($q, 'rejected', $amy, 'no')['body']['reason'] ?? '') === 'already_decided');

echo "\na moved line and losses\n";
$song('TST-0002', 2);
[$b] = $send('TST-0002', $draft('TST-0002', static function (array $c): array { $c[0]['lines'] = ['second line here', 'first line here']; return $c; }), 2, $amy);
chk('a moved line keeps its own chord', $decide((int)$entry($b)['Id'], 'approved', $amy)['status'] === 200
    && $sections('TST-0002')[0]['chords'] === [['D'], ['G']] && $sections('TST-0002')[0]['notes'] === [null, 'soft']);
$song('TST-0003', 3);
[$c] = $send('TST-0003', $draft('TST-0003', static function (array $c): array { $c[0]['lines'] = ['second line here']; return $c; }), 3, $amy);
$q = (int)$entry($c)['Id'];
$was = $sections('TST-0003');
$r = $decide($q, 'approved', $amy);
chk('a loss needs confirming and nothing is written', ($r['body']['reason'] ?? '') === 'would_drop_details'
    && $r['body']['wouldDrop']['chords'] === 1 && $r['body']['wouldDrop']['lineNotes'] === 1
    && $sections('TST-0003') === $was && $entry($c)['ReviewDecision'] === null && $row($c)['State'] === 'correction_sent', json_encode($r));
chk('confirmed, it goes ahead', $decide($q, 'approved', $amy, null, ['confirmDrop' => true])['status'] === 200
    && $sections('TST-0003')[0]['lines'] === ['second line here']);
$song('TST-0004', 4);
[$d] = $send('TST-0004', $draft('TST-0004', static function (array $c): array { $c[0]['lines'][] = 'x y z'; unset($c[0]['id']); return $c; }), 4, $amy);
chk('a section name nothing points back to counts as a loss', ($decide((int)$entry($d)['Id'], 'approved', $amy)['body']['wouldDrop']['sectionNames'] ?? 0) === 1);

echo "\nrunning orders follow their sections\n";
/* Three sections, a running order by position, and two named running orders. */
$ordered = static function (string $id, int $number) use ($db): void {
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$number}, 'Song {$number}', 'TST', 'en')");
    $db->begin_transaction();
    ed2_persistComponents($db, $id, [
        ['type' => 'verse', 'number' => 1, 'lines' => ['invented verse one']],
        ['type' => 'chorus', 'number' => 0, 'lines' => ['invented chorus']],
        ['type' => 'verse', 'number' => 2, 'lines' => ['invented verse two']],
    ]);
    $db->commit();
    $db->query("UPDATE tblSongs SET ArrangementJson = '[0,1,2,1]' WHERE SongId = '{$id}'");
    $db->query("INSERT INTO tblSongArrangements (SongId, Name, ComponentOrderJson) VALUES ('{$id}', 'Full', '[2,1,0]'), ('{$id}', 'Short', '[0,1]')");
};
$order = static fn(string $id): mixed => json_decode((string)$one("SELECT ArrangementJson FROM tblSongs WHERE SongId = '{$id}'"), true);
$named = static fn(string $id, string $name): mixed => json_decode((string)$one("SELECT ComponentOrderJson FROM tblSongArrangements WHERE SongId = '{$id}' AND Name = '{$name}'"), true);
$approve = static function (string $id, int $number, callable $change, array $o = []) use ($draft, $send, $entry, $decide, $amy): array {
    [$i] = $send($id, $draft($id, $change), $number, $amy);
    return [$i, (int)$entry($i)['Id'], $decide((int)$entry($i)['Id'], 'approved', $amy, null, $o)];
};

$ordered('TST-0020', 20);
[, , $r] = $approve('TST-0020', 20, static function (array $c): array {
    array_splice($c, 1, 0, [['type' => 'bridge', 'number' => 0, 'lines' => ['invented bridge']]]); return $c; });
chk('the answer says the new section is in no running order', ($r['body']['newSectionsNotInRunningOrder'] ?? 0) === 1, json_encode($r));
chk('a section added in the middle: the order still plays the same sections', $r['status'] === 200
    && $order('TST-0020') === [0, 2, 3, 2] && $named('TST-0020', 'Full') === [3, 2, 0] && $named('TST-0020', 'Short') === [0, 2], json_encode([$r, $order('TST-0020')]));

$ordered('TST-0021', 21);
[, , $r] = $approve('TST-0021', 21, static fn(array $c): array => [$c[2], $c[0], $c[1]]);
chk('sections moved: the order follows them', $r['status'] === 200
    && $order('TST-0021') === [1, 2, 0, 2] && $named('TST-0021', 'Full') === [0, 2, 1] && $named('TST-0021', 'Short') === [1, 2], json_encode([$r, $order('TST-0021')]));

$ordered('TST-0022', 22);
[$i, $q, $r] = $approve('TST-0022', 22, static fn(array $c): array => [$c[0], $c[1]]);
chk('a used section removed: confirming is needed and nothing is written', ($r['body']['reason'] ?? '') === 'would_drop_details'
    && ($r['body']['wouldDrop']['runningOrder'] ?? 0) === 1 && ($r['body']['wouldDrop']['namedRunningOrders'] ?? 0) === 1
    && $order('TST-0022') === [0, 1, 2, 1] && $named('TST-0022', 'Full') === [2, 1, 0] && count($sections('TST-0022')) === 3, json_encode($r));
$r = $decide($q, 'approved', $amy, null, ['confirmDrop' => true]);
chk('confirmed: the lost orders are emptied, the other one stays', $r['status'] === 200 && $order('TST-0022') === null
    && $named('TST-0022', 'Full') === [] && $named('TST-0022', 'Short') === [0, 1], json_encode([$r, $order('TST-0022')]));
chk('the earlier named order is noted in the activity log',
    str_contains((string)$one("SELECT Details FROM tblActivityLog WHERE Action = 'lyrics.review.approved' AND EntityId = 'TST-0022'"), '[2,1,0]'));

$ordered('TST-0023', 23);
$db->query("UPDATE tblSongs SET ArrangementJson = '[0,1]' WHERE SongId = 'TST-0023'");
$db->query("DELETE FROM tblSongArrangements WHERE SongId = 'TST-0023'");
[, , $r] = $approve('TST-0023', 23, static fn(array $c): array => [$c[0], $c[1]]);
chk('an unused section removed: the order is kept and nothing is asked about it', !isset($r['body']['wouldDrop']['runningOrder'])
    && $r['status'] === 200 && $order('TST-0023') === [0, 1], json_encode($r));

echo "\na section with no lines is not a section (#1766)\n";
$ordered('TST-0030', 30);
[, $q, $r] = $approve('TST-0030', 30, static function (array $c): array { $c[1]['lines'] = []; return $c; });
chk('chorus emptied but kept: it counts as removed and approval asks', ($r['body']['reason'] ?? '') === 'would_drop_details'
    && ($r['body']['wouldDrop']['runningOrder'] ?? 0) === 1 && $order('TST-0030') === [0, 1, 2, 1] && count($sections('TST-0030')) === 3, json_encode($r));
$r = $decide($q, 'approved', $amy, null, ['confirmDrop' => true]);
chk('confirmed: the section goes and the orders that used it are emptied', $r['status'] === 200 && count($sections('TST-0030')) === 2
    && $order('TST-0030') === null && $named('TST-0030', 'Full') === [] && $named('TST-0030', 'Short') === [], json_encode([$r, $order('TST-0030')]));

$ordered('TST-0031', 31);
[, , $r] = $approve('TST-0031', 31, static function (array $c): array {
    $c[0]['lines'] = ['invented verse one,'];
    array_splice($c, 1, 0, [['type' => 'bridge', 'number' => 0, 'lines' => []]]); return $c; });
chk('an empty section added in the middle is left out and moves nothing', $r['status'] === 200 && count($sections('TST-0031')) === 3
    && $order('TST-0031') === [0, 1, 2, 1] && $named('TST-0031', 'Full') === [2, 1, 0]
    && !isset($r['body']['newSectionsNotInRunningOrder']), json_encode([$r, $order('TST-0031')]));

$ordered('TST-0032', 32);
[, , $r] = $approve('TST-0032', 32, static function (array $c): array { $c[0]['lines'] = []; return $c; });
chk('verse 1 emptied: approval asks', ($r['body']['reason'] ?? '') === 'would_drop_details'
    && ($r['body']['wouldDrop']['runningOrder'] ?? 0) === 1 && ($r['body']['wouldDrop']['namedRunningOrders'] ?? 0) === 2
    && $order('TST-0032') === [0, 1, 2, 1], json_encode($r));

$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('TST-0033', 33, 'Song 33', 'TST', 'en')");
$db->begin_transaction();
ed2_persistComponents($db, 'TST-0033', [
    ['type' => 'verse', 'number' => 1, 'lines' => []],
    ['type' => 'chorus', 'number' => 0, 'lines' => ['invented chorus']],
    ['type' => 'verse', 'number' => 2, 'lines' => ['invented verse two']],
]);
$db->commit();
$db->query("UPDATE tblSongs SET ArrangementJson = '[1,2]' WHERE SongId = 'TST-0033'");
[, , $r] = $approve('TST-0033', 33, static function (array $c): array { $c[1]['lines'] = ['invented chorus,']; unset($c[0]); return $c; });
chk('an empty first section is dropped: the order still plays the same words', $r['status'] === 200
    && count($sections('TST-0033')) === 2 && $order('TST-0033') === [1, 2], json_encode([$r, $order('TST-0033')]));

echo "\na song confirmed public domain (D-198)\n";
$ordered('TST-0024', 24);
$db->query("UPDATE tblSongs SET LyricsPublicDomain = 1, LyricsPdConfirmedAt = UTC_TIMESTAMP(), LyricsPdConfirmedBy = {$amy} WHERE SongId = 'TST-0024'");
[$i] = $send('TST-0024', $draft('TST-0024', static function (array $c): array { $c[0]['lines'][0] = 'invented verse one,'; return $c; }), 24, $amy);
$q = (int)$entry($i)['Id'];
chk('the entry says the words are confirmed', lyricsQueueGet($db, $q, $amy)['body']['pdConfirmed'] === true);
$r = $decide($q, 'approved', $amy);
chk('approving says so too and keeps the stamp', $r['status'] === 200 && $r['body']['pdConfirmed'] === true
    && $one("SELECT LyricsPdConfirmedAt FROM tblSongs WHERE SongId = 'TST-0024'") !== null, json_encode($r));
$ordered('TST-0025', 25);
[$i] = $send('TST-0025', $draft('TST-0025', static function (array $c): array { $c[0]['lines'][0] = 'invented verse one,'; return $c; }), 25, $amy);
chk('an unconfirmed song says no', lyricsQueueGet($db, (int)$entry($i)['Id'], $amy)['body']['pdConfirmed'] === false);

echo "\nrefusals before sending\n";
$song('TST-0005', 5);
$same = $draft('TST-0005', static fn(array $c): array => $c);
[$e, $r] = $send('TST-0005', $same, 5, $amy);
chk('the same words are not sent', ($r['body']['reason'] ?? '') === 'no_change' && $row($e)['State'] === 'waiting' && $count('tblLyricsReviewQueue', "SongId = 'TST-0005'") === 0, json_encode($r));
$bad = $same;
$bad['components'][0]['id'] = 999999;
importItemEdit($db, $e, 2, $bad, $amy);
chk('a section id the song does not have is refused', (importItemSendCorrection($db, $e, 3, 'TST-0005', $amy)['body']['reason'] ?? '') === 'unknown_section');
chk('a song outside the book is refused', (importItemSendCorrection($db, $e, 3, 'NOPE-1', $amy)['body']['reason'] ?? '') === 'no_song');

echo "\nchanged song, refusing, sending again\n";
$change = static function (array $c): array { $c[0]['lines'][0] = 'first line here,'; return $c; };
[$f] = $send('TST-0005', $draft('TST-0005', $change), 6, $amy);
$q = (int)$entry($f)['Id'];
$db->query("UPDATE tblLyricLines SET LineText = 'edited meanwhile' WHERE Id = " . $sections('TST-0005')[1]['lineIds'][0]);
$was = $sections('TST-0005');
chk('a song changed since is refused', ($decide($q, 'approved', $amy)['body']['reason'] ?? '') === 'song_changed' && $sections('TST-0005') === $was
    && lyricsQueueGet($db, $q, $amy)['body']['songChanged'] === true);
chk('later leaves it waiting', $decide($q, 'deferred', $amy)['status'] === 200 && count(array_filter(lyricsQueueList($db, $amy)['body']['entries'],
    static fn(array $x): bool => $x['queueId'] === $q)) === 1 && $row($f)['State'] === 'correction_sent');
chk('refusing needs a note', ($decide($q, 'rejected', $amy)['body']['reason'] ?? '') === 'note_required');
$kept = $row($f)['DraftJson'];
$r = $decide($q, 'rejected', $amy, 'wrong verse');
chk('refused: the item comes back with its draft', $r['status'] === 200 && $row($f)['State'] === 'waiting' && $row($f)['DraftJson'] === $kept
    && $row($f)['SongId'] === null && $count('tblImportItemEvents', "ItemId = {$f} AND Action = 'correction_refused'") === 1
    && $one("SELECT Status FROM tblLyrics WHERE Id = " . $row($f)['LyricsId']) === 'rejected' && $sections('TST-0005') === $was);
$old = $sha($q);
$r = importItemSendCorrection($db, $f, (int)$row($f)['Version'], 'TST-0005', $amy);
chk('sending again reopens the same entry', $r['status'] === 200 && (int)$entry($f)['Id'] === $q && $entry($f)['ReviewDecision'] === null
    && $sha($q) !== $old, json_encode($r));
chk('the earlier proposal can no longer be answered', (lyricsQueueDecide($db, $q, 'approved', null, $amy, ['proposalSha' => $old])['body']['reason'] ?? '') === 'changed_elsewhere');
chk('needs edits also returns the item', $decide($q, 'needs_edits', $amy, 'check line two')['status'] === 200 && $row($f)['State'] === 'waiting');
importItemSendCorrection($db, $f, (int)$row($f)['Version'], 'TST-0005', $amy);
chk('and then it can be approved', ($r = $decide($q, 'approved', $amy))['status'] === 200 && $sections('TST-0005')[0]['lines'][0] === 'first line here,', json_encode($r));

echo "\nwho may approve\n";
$song('TST-0007', 7);
[$g] = $send('TST-0007', $draft('TST-0007', $change), 7, $amy);
$q = (int)$entry($g)['Id'];
$was = $sections('TST-0007');
chk('never set means one administrator', importCorrectionApprovalRule($db) === 'one_admin');
foreach (['second_admin', 'anything else', ''] as $value) {
    $setting($value);
    $r = $decide($q, 'approved', $amy);
    chk("'{$value}': the sender is refused and nothing changes", importCorrectionApprovalRule($db) === 'second_admin' && $r['status'] === 403
        && $r['body']['reason'] === 'own_correction' && $sections('TST-0007') === $was && $entry($g)['ReviewDecision'] === null, json_encode($r));
}
$e1 = lyricsQueueGet($db, $q, $amy)['body'];
chk('with one administrator the entry says why it waits', $e1['mayApprove'] === false && $e1['reason'] === 'own_correction' && $e1['otherApprovers'] === 0);
$closed = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
$closed->close();
$failed = false;
try { $failed = importCorrectionApprovalRule($closed) === 'second_admin'; } catch (\Throwable $x) { /* must answer, not throw */ }
$setting('one_admin');
chk('a read that fails means a second administrator', $failed);
chk('saved as one administrator', importCorrectionApprovalRule($db) === 'one_admin');
$setting('second_admin');
$ben = $user('ben', 'global_admin');
chk('now there is one other who can', lyricsQueueGet($db, $q, $amy)['body']['otherApprovers'] === 1
    && lyricsQueueGet($db, $q, $ben)['body']['mayApprove'] === true);
$db->query("UPDATE tblUsers SET IsActive = 0 WHERE Id = {$ben}");
chk('a switched-off account may not approve', ($decide($q, 'approved', $ben)['body']['reason'] ?? '') === 'not_allowed');
$db->query("UPDATE tblUsers SET IsActive = 1 WHERE Id = {$ben}");
chk('the second administrator approves', ($r = $decide($q, 'approved', $ben))['status'] === 200
    && (int)$one("SELECT ApprovedBy FROM tblLyrics WHERE Id = " . $row($g)['LyricsId']) === $ben, json_encode($r));
$setting(null);

echo "\nsong removed, book check taken back\n";
$song('TST-0008', 8);
[$h] = $send('TST-0008', $draft('TST-0008', $change), 8, $amy);
$q = (int)$entry($h)['Id'];
$db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = 'TST-0008'");
chk('a hidden song is not changed', ($decide($q, 'approved', $amy)['body']['reason'] ?? '') === 'song_gone');
$db->query("UPDATE tblSongs SET IsDeleted = 0 WHERE SongId = 'TST-0008'");
importCheckRecord($db, $src, 'withdrawn', ['reason' => 'mistake'], $amy);
chk('a withdrawn book check stops approval', ($decide($q, 'approved', $amy)['body']['reason'] ?? '') === 'not_checked');
$db->query("DELETE FROM tblSongs WHERE SongId = 'TST-0008'");
importCheckRecord($db, $src, 'checked', ['ticked' => true], $amy);
chk('when the song is removed for good the item can be reopened', importItemReopen($db, $h, (int)$row($h)['Version'], $amy)['status'] === 200
    && $row($h)['State'] === 'waiting', json_encode($row($h)));

echo "\na borrow-only book: no words, whatever the answer (D-166)\n";
$memory = &appSettingMemory();
$memory['ia_base_url'] = 'http://127.0.0.1:1'; $memory['ia_allow_loopback'] = '1'; $memory['ia_slow_down_until'] = '0';
$collection = ['americana'];
$GLOBALS['ia_test_transport'] = static function (string $url, ?string $range = null) use (&$collection): array {
    return ['status' => 200, 'retryAfter' => null, 'bytes' => json_encode(['server' => 'ia1.us.archive.org', 'dir' => '/1/items/invented',
        'files' => [['name' => 'invented_jp2.zip']], 'metadata' => ['identifier' => 'invented', 'title' => 'Inv', 'collection' => $collection]])];
};
$ia = (int)importSourceCreate($db, ['kind' => 'ia', 'sourceKey' => 'invented', 'title' => 'Inv',
    'metadata' => ['metadata' => ['collection' => ['americana']]]], $amy)['body']['sourceId'];
importCheckRecord($db, $ia, 'checked', ['ticked' => true], $amy);
importSourceSetTarget($db, $ia, $book);
$asked = static function (string $title, int $number) use ($db, $ia, $amy, &$n): int {
    $run = (int)importRunStart($db, $ia, ['route' => 'archive', 'clientRef' => sprintf('22222222-0000-0000-0000-%012d', ++$n)], $amy)['body']['runId'];
    importItemsStore($db, $run, [['headingNumber' => (string)$number, 'rawTitle' => $title, 'pageGuess' => $n, 'pageEnd' => $n,
        'bodyLines' => ["{$number}. {$title}", "1. the invented {$title} is rising", 'above the sleepy lane']]]);
    return (int)$db->query("SELECT Id FROM tblImportItems WHERE RunId = {$run}")->fetch_row()[0];
};
$entries = [];
foreach (['pending' => null, 'approved' => 'approved', 'rejected' => 'rejected', 'needs_edits' => 'needs_edits', 'gone' => 'rejected'] as $name => $answer) {
    $number = 40 + count($entries);
    $songId = 'TST-00' . $number;
    $song($songId, $number);
    $i = $asked("lark{$number}", $number);
    $sent = importItemSendCorrection($db, $i, 1, $songId, $amy);
    $id = (int)($entry($i)['Id'] ?? 0);
    if ($answer !== null) { $decide($id, $answer, $amy, 'no', ['confirmDrop' => true]); }
    $entries[$name] = [$id, $i, $sent['status']];
}
$shown = static fn(string $name): array => lyricsQueueGet($db, $entries[$name][0], $amy)['body'];
foreach ($entries as $name => [$id]) {
    chk("open book: the {$name} entry shows its words", is_array($shown($name)['proposed'] ?? null), json_encode($entries[$name]));
}
$collection = ['inlibrary'];
$db->query('DELETE FROM tblIaFetchCache');
foreach (array_keys($entries) as $name) {
    $e = $shown($name);
    chk("borrow-only: the {$name} entry shows none", array_key_exists('proposed', $e) && $e['proposed'] === null
        && str_contains((string)$e['sourceClosed'], 'borrowed'), json_encode($e['proposed'] ?? 'missing'));
}
$collection = ['americana'];
$db->query('DELETE FROM tblIaFetchCache');
$db->query("DELETE FROM tblImportItemEvents WHERE ItemId = {$entries['gone'][1]}");
$db->query("DELETE FROM tblImportItems WHERE Id = {$entries['gone'][1]}");
$e = $shown('gone');
chk('a book that cannot be told: no words', $e['proposed'] === null && is_string($e['sourceClosed']), json_encode($e['proposed']));
unset($GLOBALS['ia_test_transport']);

echo "\nwho may change the setting\n";
$page = (string)file_get_contents($web . '/manage/configuration.php');
$handler = substr($page, (int)strpos($page, "\$action === 'save_import_approval'"), 900);
chk('the page refuses anyone but a Global Admin before saving',
    ($p = strpos($handler, "!== 'global_admin'")) !== false && $p < strpos($handler, '$saveSetting('));
chk('the permission is Admins and Global Admins only, and locked', ENTITLEMENTS['review_lyrics_queue'] === ['admin', 'global_admin']
    && in_array('review_lyrics_queue', ENTITLEMENTS_LOCKED, true));

importTestDone();
