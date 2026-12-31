<?php

declare(strict_types=1);

/**
 * iHymns — removing a withdrawn book's words and pictures (#1766 step 5c)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: an invented book in a throw-away database. One song is accepted, one turned down, one
 * split, one sent as a correction. Then the check is taken back and the book is cleared: each
 * refusal first, then exactly what is left. Nothing leaves this machine. Without IHYMNS_TEST_DSN
 * this prints SKIP: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/import_inbox_api.php';
require_once $web . '/includes/import_inbox_store.php';
require_once $web . '/includes/lyrics_review_queue.php';

$db = importTestDb('clear');
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$count = static fn(string $t, string $where = '1'): int => (int)$db->query("SELECT COUNT(*) FROM {$t} WHERE {$where}")->fetch_row()[0];
$rows = static fn(string $sql): array => $db->query($sql)->fetch_all(MYSQLI_ASSOC);

$root = sys_get_temp_dir() . '/ihymns-clear-' . getmypid();
register_shutdown_function(static function () use ($root): void {
    foreach (glob($root . '/*/*') ?: [] as $f) { @chmod(dirname($f), 0750); @unlink($f); }
    foreach (glob($root . '/*') ?: [] as $d) { @rmdir($d); }
    @rmdir($root);
    foreach (glob($root . '-*.jpg') ?: [] as $f) { @unlink($f); }
});
$picture = static function (int $shade) use ($root): string {
    $img = imagecreatetruecolor(20, 30);
    imagefill($img, 0, 0, imagecolorallocate($img, $shade, $shade, $shade));
    $path = "{$root}-{$shade}.jpg";
    imagejpeg($img, $path);
    return $path;
};

/* ---- two books sharing one picture ------------------------------------ */
$lines = static fn(string $word): array => ["the invented {$word} is rising over the quiet hill tonight",
    'and every lantern on the shore is shining for the travellers home', 'so lift your voices while the kettle whistles',
    "the second half of the {$word} begins beside the garden gate", 'where paper boats are resting by the wall'];
$make = static function (string $key, string $abbr, int $n) use ($db, $uid, $lines): array {
    $src = (int)importSourceCreate($db, ['kind' => 'pdf', 'sourceKey' => $key, 'title' => 'Invented Hymns'], $uid)['body']['sourceId'];
    importCheckRecord($db, $src, 'checked', ['ticked' => true], $uid);
    $db->query("INSERT INTO tblSongbooks (Abbreviation, Name, DisplayOrder, IsDisabled) VALUES ('{$abbr}', 'Invented {$abbr}', 9, 1)");
    importSourceSetTarget($db, $src, (int)$db->insert_id);
    $run = (int)importRunStart($db, $src, ['route' => 'pdf_text', 'clientRef' => sprintf('11111111-0000-0000-0000-%012d', $src)], $uid)['body']['runId'];
    importPageStore($db, $run, [['page' => 1, 'text' => "first page of {$key}"], ['page' => 2, 'text' => "second page of {$key}"]]);
    $pieces = [];
    for ($i = 1; $i <= $n; $i++) {
        $pieces[] = ['rawTitle' => "SONG {$key} WORD{$i}", 'headingNumber' => (string)$i, 'bodyLines' => $lines("{$key}thing{$i}"), 'pageGuess' => 1];
    }
    importItemsStore($db, $run, $pieces);
    $ids = array_map('intval', array_column($db->query("SELECT Id FROM tblImportItems WHERE SourceId = {$src} ORDER BY SortOrder")->fetch_all(MYSQLI_ASSOC), 'Id'));
    return [$src, $run, $ids];
};
[$src, $run, $ids] = $make('alpha', 'INA', 6);
[$other, , $otherIds] = $make('beta', 'INB', 2);
[$accepted, $turnedDown, $toSplit, $aside, $correcting, $waiting] = $ids;

$only = (int)importFileStore($db, $src, $picture(10), $uid, ['pageNumber' => 1, 'root' => $root])['body']['fileId'];
$shared = (int)importFileStore($db, $src, $picture(200), $uid, ['pageNumber' => 2, 'root' => $root])['body']['fileId'];
importFileStore($db, $other, $picture(200), $uid, ['pageNumber' => 1, 'root' => $root]);
$pathOf = static fn(int $id): string => $root . '/' . $db->query("SELECT StoragePath FROM tblImportFiles WHERE Id = {$id}")->fetch_row()[0];
$onlyPath = $pathOf($only);
$sharedPath = $pathOf($shared);

$edit = static function (int $id, string $title) use ($db, $uid): void {
    $draft = importItemView($db, $id)['body']['item']['draft'];
    $draft['title'] = $title;
    $v = (int)$db->query("SELECT Version FROM tblImportItems WHERE Id = {$id}")->fetch_row()[0];
    importItemEdit($db, $id, $v, $draft, $uid);
};
$version = static fn(int $id): int => (int)$db->query("SELECT Version FROM tblImportItems WHERE Id = {$id}")->fetch_row()[0];

$edit($accepted, 'Paper Boats, first try');
$edit($accepted, 'The Paper Boats');
chk('set-up: an earlier draft is kept', $count('tblImportItemEvents', "ItemId = {$accepted} AND BeforeJson IS NOT NULL") === 1);
$a = importItemAccept($db, $accepted, $version($accepted), $uid);
$songId = (string)($a['body']['songId'] ?? '');
chk('set-up: a song is accepted', $a['status'] === 200 && $songId !== '', json_encode($a['body']));
chk('set-up: one is turned down', importItemReject($db, $turnedDown, $version($turnedDown), 'not wanted', $uid)['status'] === 200);
$s = importItemSplit($db, $toSplit, $version($toSplit), 0, 3, $uid);
chk('set-up: one is split', $s['status'] === 200, json_encode($s['body']));
importItemSetAside($db, $aside, $version($aside), $uid, '');
$edit($correcting, 'Corrected Words');
$c = importItemSendCorrection($db, $correcting, $version($correcting), $songId, $uid);
chk('set-up: one is sent as a correction', $c['status'] === 200, json_encode($c['body']));

/* A second correction from this book, turned down, and one that belongs to another source. */
$edit($waiting, 'Turned Down Words');
chk('set-up: another correction is sent', importItemSendCorrection($db, $waiting, $version($waiting), $songId, $uid)['status'] === 200);
$refused = (int)$db->query('SELECT MAX(Id) FROM tblLyricsReviewQueue')->fetch_row()[0];
$sha = (string)(lyricsQueueGet($db, $refused, $uid)['body']['proposalSha'] ?? '');
chk('set-up: it is turned down', lyricsQueueDecide($db, $refused, 'rejected', 'no', $uid, ['proposalSha' => $sha])['status'] === 200);
/* The other book sends one too, against a song of its own. */
$theirs = importItemAccept($db, $otherIds[0], $version($otherIds[0]), $uid);
chk('set-up: the other book has a song', $theirs['status'] === 200, json_encode($theirs['body']));
$sent = importItemSendCorrection($db, $otherIds[1], $version($otherIds[1]), (string)($theirs['body']['songId'] ?? ''), $uid);
chk('set-up: the other book sends a correction', $sent['status'] === 200, json_encode($sent['body']));
$otherLyrics = (int)$db->query("SELECT LyricsId FROM tblImportItems WHERE Id = {$otherIds[1]}")->fetch_row()[0];

$songNow = static fn(): string => json_encode([$rows("SELECT * FROM tblSongs WHERE SongId = '{$songId}'"),
    $rows("SELECT l.* FROM tblLyricLines l JOIN tblSongComponents c ON c.Id = l.ComponentId WHERE c.SongId = '{$songId}' ORDER BY l.Id")]);

echo "refusals\n";
$clear = static fn(string $print) => importSourceClear($db, $src, $print, $uid, ['root' => $root]);
$snapshot = static fn(): string => json_encode([$count('tblImportItems'), $count('tblImportPageTexts'), $count('tblImportFiles'), $count('tblImportItemEvents')]);
$whole = $snapshot();
chk('while still checked there is no preview', importSourceClearPreview($db, $src)['body']['reason'] === 'still_checked');
chk('...and nothing is removed', $clear(str_repeat('0', 64))['body']['reason'] === 'still_checked' && $snapshot() === $whole && is_file($onlyPath));
importCheckRecord($db, $src, 'withdrawn', ['reason' => 'a test'], $uid);
chk('a waiting correction stops it', importSourceClearPreview($db, $src)['body']['reason'] === 'answer_in_queue' && $snapshot() === $whole);
$queueId = (int)$db->query('SELECT MIN(Id) FROM tblLyricsReviewQueue')->fetch_row()[0];
/* Approving needs the check, so it is given back for that and taken away again. */
importCheckRecord($db, $src, 'checked', ['ticked' => true], $uid);
$entry = lyricsQueueGet($db, $queueId, $uid)['body'];
$d = lyricsQueueDecide($db, $queueId, 'approved', null, $uid, ['proposalSha' => (string)($entry['proposalSha'] ?? '')]);
chk('set-up: the correction is answered', $d['status'] === 200, json_encode($d['body']));
importCheckRecord($db, $src, 'withdrawn', ['reason' => 'a test'], $uid);
$before = $songNow();
chk('set-up: the song has the corrected lines', str_contains($before, 'invented alphathing5'), substr($before, 0, 300));

$db->query("UPDATE tblImportRuns SET Status = 'queued' WHERE Id = {$run}");
chk('a reading under way stops it', importSourceClearPreview($db, $src)['body']['reason'] === 'reading');
$db->query("UPDATE tblImportRuns SET Status = 'finished' WHERE Id = {$run}");
chk('no such book', importSourceClearPreview($db, 999999)['body']['reason'] === 'no_source');

$preview = importSourceClearPreview($db, $src)['body'];
chk('the counts', ($preview['pictures'] ?? 0) === 2 && $preview['pictureBytes'] > 0 && $preview['pagesOfWords'] === 2
    && $preview['undecidedSongs'] === 4 && $preview['decidedSongs'] === 3 && $preview['songsKept'] === [$songId]
    && ($preview['corrections'] ?? 0) === 2, json_encode($preview));
$db->query("UPDATE tblImportItems SET Version = Version + 1 WHERE Id = {$waiting}");
$db->query("UPDATE tblImportItems SET State = 'rejected' WHERE Id = {$waiting}");
$whole = $snapshot();
chk('a book changed since the preview is left alone', $clear($preview['fingerprint'])['body']['reason'] === 'changed_elsewhere' && $snapshot() === $whole && is_file($onlyPath));
$db->query("UPDATE tblImportItems SET State = 'waiting' WHERE Id = {$waiting}");

echo "the clear\n";
/* Somebody else is working on the other book's correction: that does not hold this clear up (#2561). */
$holder = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
$holder->begin_transaction();
$holder->query("SELECT Id FROM tblLyricsSourceDocuments WHERE LyricsId = {$otherLyrics} FOR UPDATE");
$holder->query("SELECT Id FROM tblLyrics WHERE Id = {$otherLyrics} FOR UPDATE");
$db->query('SET SESSION innodb_lock_wait_timeout = 1');
$looked = static function (callable $work): array {
    try { return $work(); } catch (\Throwable $e) { return ['status' => 0, 'body' => ['error' => $e->getMessage()]]; }
};
$preview = $looked(static fn(): array => importSourceClearPreview($db, $src));
chk('another book\'s correction is not locked by the look', $preview['status'] === 200, json_encode($preview['body']));
$preview = $preview['body'];
/* A file that will not go: its folder cannot be written to. */
chmod(dirname($onlyPath), 0500);
$done = $looked(static fn(): array => $clear((string)($preview['fingerprint'] ?? '')));
chmod(dirname($onlyPath), 0750);
$holder->rollback();
$holder->close();
chk('it is done', $done['status'] === 200 && $done['body']['pictures'] === 2 && $done['body']['filesNotRemoved'] === 1, json_encode($done['body']));
chk('page words and picture rows are gone; pages, checks and runs stay', $count('tblImportPageTexts', "PageId IN (SELECT Id FROM tblImportPages WHERE SourceId = {$src})") === 0
    && $count('tblImportFiles', "SourceId = {$src}") === 0 && $count('tblImportPages', "SourceId = {$src}") === 2
    && $count('tblImportRuns', "SourceId = {$src}") === 1 && $count('tblImportChecks', "SourceId = {$src}") === 4);
$left = $rows("SELECT * FROM tblImportItems WHERE SourceId = {$src} ORDER BY Id");
chk('only decided songs are left', array_map('intval', array_column($left, 'Id')) === [$accepted, $turnedDown, $correcting], json_encode(array_column($left, 'State', 'Id')));
chk('...with their words emptied', array_unique(array_column($left, 'MachineText')) === [''] && array_unique(array_column($left, 'MachineFirstLine')) === ['']
    && array_filter(array_merge(array_column($left, 'MachineJson'), array_column($left, 'DraftJson'), array_column($left, 'MetaJson'))) === []);
chk('...keeping state, song and date', $left[0]['State'] === 'accepted' && $left[0]['SongId'] === $songId && $left[0]['DecidedAt'] !== null);
chk('...and no earlier drafts', $count('tblImportItemEvents', 'BeforeJson IS NOT NULL') === 0 && $count('tblImportItemEvents', "ItemId = {$accepted}") > 0);
chk('the accepted song is unchanged', $songNow() === $before);
chk('the proposed words of this book\'s corrections are gone', $count('tblLyricsSourceDocuments') === 1
    && $count('tblLyricsSourceDocuments', "LyricsId = {$otherLyrics}") === 1, (string)$count('tblLyricsSourceDocuments'));
chk('...and the record of each answer stays', $count('tblLyricsReviewQueue', "ReviewDecision IN ('approved', 'rejected')") === 2
    && $count('tblLyrics', "Source LIKE 'scan-import:%'") === 3);
foreach ([$queueId, $refused] as $k) {
    $e = lyricsQueueGet($db, $k, $uid)['body'];
    chk("...so entry {$k} shows no words", $e['proposed'] === null && $e['proposalSha'] === null, json_encode($e['proposed']));
}
chk('the other book is untouched', $count('tblImportItems', "SourceId = {$other} AND MachineText <> ''") === 2 && $count('tblImportPageTexts') === 2);
chk('the picture another book holds stays on disk', is_file($sharedPath));
chk('a file that would not go is remembered', is_file($onlyPath));
$again = importSourceClearPreview($db, $src)['body'];
chk('...and the next look says so', $again['filesLeftOver'] >= 1, json_encode($again));
chk('...with nothing else to remove', $again['pictures'] === 0 && $again['undecidedSongs'] === 0 && $again['decidedSongs'] === 0 && $again['pagesOfWords'] === 0 && $again['corrections'] === 0);
$done = $clear($again['fingerprint']);
chk('the next clear removes it', $done['status'] === 200 && $done['body']['filesNotRemoved'] === 0 && !is_file($onlyPath) && is_file($sharedPath), json_encode($done['body']));
chk('and nothing is remembered', importSourceClearPreview($db, $src)['body']['filesLeftOver'] === 0);

echo "afterwards\n";
$r = importItemReopen($db, $turnedDown, $version($turnedDown), $uid);
chk('a song with no words left cannot be reopened', ($r['body']['reason'] ?? '') === 'words_removed', json_encode($r['body']));
chk('through the API names', importApi($db, 'admin_import_clear_preview', ['source' => $src], [], $uid)['status'] === 200
    && importApi($db, 'admin_import_clear', [], ['sourceId' => $src], $uid)['body']['reason'] === 'bad_request');

importTestDone();
