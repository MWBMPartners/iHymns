<?php

declare(strict_types=1);

/**
 * iHymns — the review screen's reads and page pictures (#1766 step 5a)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: an invented book in a throw-away database, with a stand-in for the Internet Archive. The
 * list of songs and one song are read; a picture is fetched once and kept; a book that becomes
 * lending-only gives no words and no picture; and a songbook switched on too early stops accepting.
 * Nothing leaves this machine. Without IHYMNS_TEST_DSN this prints SKIP: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/import_inbox_read.php';
require_once $web . '/includes/import_inbox_store.php';

$db = importTestDb('read');
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$count = static fn(string $t, string $where = '1'): int => (int)$db->query("SELECT COUNT(*) FROM {$t} WHERE {$where}")->fetch_row()[0];

$memory = &appSettingMemory();
$memory['ia_base_url']              = 'http://127.0.0.1:1';
$memory['ia_allow_loopback']        = '1';
$memory['ia_slow_down_until']       = '0';
$memory['secret_encryption_active'] = '0';

$picture = (static function (): string {
    $img = imagecreatetruecolor(20, 30);
    ob_start();
    imagejpeg($img);
    return (string)ob_get_clean();
})();
$state = ['collection' => ['americana'], 'asked' => [], 'picture' => $picture];
$GLOBALS['ia_test_transport'] = static function (string $url, ?string $range = null) use (&$state): array {
    $state['asked'][] = $url;
    if (str_contains($url, '/metadata/')) {
        return ['status' => 200, 'retryAfter' => null, 'bytes' => json_encode(['server' => 'ia1.us.archive.org', 'dir' => '/1/items/mybook',
            'files' => [['name' => 'mybook_jp2.zip']],
            'metadata' => ['identifier' => 'mybook', 'title' => 'Invented Hymns', 'collection' => $state['collection']]])];
    }
    return ['status' => $state['picture'] === null ? 500 : 200, 'retryAfter' => null, 'bytes' => (string)$state['picture']];
};
$forget = static function () use ($db): void { $db->query('DELETE FROM tblIaFetchCache'); };
$pictureAsks = static function () use (&$state): array {
    return array_values(array_filter($state['asked'], static fn(string $u): bool => str_contains($u, 'BookReaderImages')));
};

/* ---- the book, stored as a reading would store it --------------------- */
$src = (int)importSourceCreate($db, ['kind' => 'ia', 'sourceKey' => 'mybook', 'title' => 'Invented Hymns',
    'metadata' => ['metadata' => ['collection' => ['americana']]]], $uid)['body']['sourceId'];
importCheckRecord($db, $src, 'checked', ['ticked' => true], $uid);
importSourceUpdate($db, $src, 1, ['language' => 'cy'], $uid);
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, DisplayOrder, IsDisabled) VALUES ('INV', 'Invented', 9, 1)");
$book = (int)$db->insert_id;
importSourceSetTarget($db, $src, $book);
$run = (int)importRunStart($db, $src, ['route' => 'archive', 'clientRef' => '11111111-0000-0000-0000-000000000001'], $uid)['body']['runId'];
importPageStore($db, $run, [
    ['page' => 1, 'text' => 'first', 'remoteRef' => 'mybook_jp2.zip/mybook_jp2/mybook_0001.jp2',
        'words' => [['kite', 100, 200, 300, 40, 12], ['quiet', 500, 200, 300, 40, 95], ['odd', 1, 2, 3, 4, null]]],
    ['page' => 2, 'text' => 'second'],
]);
$lines = static fn(string $word): array => ["the invented {$word} is rising over the quiet hill tonight",
    'and every lantern on the shore is shining for the travellers home', 'so lift your voices while the kettle whistles'];
$pieces = [
    ['rawTitle' => 'THE PAPER BOATS', 'headingNumber' => '1', 'bodyLines' => $lines('kite'), 'pageGuess' => 1, 'pageEnd' => 2, 'doubtful' => ['kite']],
    ['rawTitle' => 'THE KETTLE SONG', 'headingNumber' => '2', 'bodyLines' => $lines('kettle'), 'pageGuess' => 2],
];
for ($i = 3; $i <= 103; $i++) {
    $pieces[] = ['rawTitle' => "SONG NUMBER WORD{$i}", 'headingNumber' => (string)$i, 'bodyLines' => $lines("thing{$i}"), 'pageGuess' => 2];
}
$stored = importItemsStore($db, $run, $pieces);
chk('the book is stored', $stored['status'] === 200 && $stored['body']['items'] === 103, json_encode($stored['body']));

echo "the list\n";
$list = importItemsList($db, $src);
$first = $list['body']['items'][0] ?? [];
chk('waiting songs, in book order, 100 at a time', $list['status'] === 200 && count($list['body']['items']) === 100
    && $first['number'] === 1 && $list['body']['next'] !== null && $list['body']['counts']->waiting === 103, json_encode($first));
chk('...with title, first line and pages', str_contains(strtolower($first['title']), 'paper boats') && str_contains($first['firstLine'], 'invented kite')
    && $first['pageStart'] === 1 && $first['pageEnd'] === 2);
$rest = importItemsList($db, $src, ['after' => $list['body']['next']]);
chk('the next hundred follows on', array_column($rest['body']['items'], 'number') === [101, 102, 103] && $rest['body']['next'] === null);
chk('a list that does not exist is refused', importItemsList($db, $src, ['show' => "x' OR 1"])['body']['reason'] === 'bad_request');
chk('a state name is a list', importItemsList($db, $src, ['show' => 'accepted'])['body']['items'] === []);
chk('no such book', importItemsList($db, 999999)['body']['reason'] === 'no_source');

echo "one song\n";
$id = (int)$first['itemId'];
$second = (int)$list['body']['items'][1]['itemId'];
$view = importItemView($db, $id)['body'];
chk('an unedited song is in the source\'s language', $view['item']['draft']['language'] === 'cy' && $view['item']['edited'] === false
    && count($view['item']['draft']['components']) >= 1);
chk('its pages, with a box only round the unsure word', array_column($view['pages'], 'page') === [1, 2]
    && $view['pages'][0]['canFetch'] === true && $view['pages'][1]['canFetch'] === false
    && array_column($view['pages'][0]['boxes'], 'word') === ['kite'] && $view['pages'][0]['boxes'][0]['left'] === 100, json_encode($view['pages']));
chk('neighbours for moving and joining', $view['previous'] === null && $view['before'] === null && $view['next'] === $second
    && $view['after']['itemId'] === $second && $view['nextWaiting'] === $second);
chk('the book check stands and nothing is switched on early', $view['source']['open'] === true && $view['switchedOnEarly'] === false);
chk('no such song', importItemView($db, 999999)['body']['reason'] === 'no_item');
$draft = $view['item']['draft'];
$draft['title'] = 'Paper Boats';
importItemEdit($db, $id, 1, $draft, $uid);
$view = importItemView($db, $id)['body'];
chk('an edited song shows the edit and keeps what was read', $view['item']['draft']['title'] === 'Paper Boats' && $view['item']['edited'] === true
    && str_contains(strtolower($view['item']['machineTitle']), 'paper boats'));
chk('...and the list shows the edited title', importItemsList($db, $src)['body']['items'][0]['title'] === 'Paper Boats');

echo "pictures\n";
$root = sys_get_temp_dir() . '/ihymns-read-' . getmypid();
register_shutdown_function(static function () use ($root): void {
    foreach (glob($root . '/*/*') ?: [] as $f) { @unlink($f); }
    foreach (glob($root . '/*') ?: [] as $d) { @rmdir($d); }
    @rmdir($root);
});
$got = importPagePicture($db, $src, 1, $uid, ['root' => $root]);
$fileId = (int)($got['body']['fileId'] ?? 0);
chk('a picture is fetched and kept', $got['status'] === 200 && $fileId > 0 && count($pictureAsks()) === 1, json_encode($got['body']));
chk('...asking for that page, at half size', str_contains($pictureAsks()[0] ?? '', 'zip=/1/items/mybook/mybook_jp2.zip&file=mybook_jp2/mybook_0001.jp2&id=mybook&scale=2&rotate=0'));
chk('a second time it is not fetched again', importPagePicture($db, $src, 1, $uid, ['root' => $root])['body']['fileId'] === $fileId && count($pictureAsks()) === 1);
/* #2457: pictures are not in the database backup, so a lost one must mend itself. */
$row = static fn(): string => json_encode($db->query("SELECT f.Id, f.StoragePath, f.Sha256, p.FileId FROM tblImportFiles f JOIN tblImportPages p ON p.FileId = f.Id")->fetch_all(MYSQLI_ASSOC));
$before = $row();
$kept = $root . '/' . $db->query("SELECT StoragePath FROM tblImportFiles WHERE Id = {$fileId}")->fetch_row()[0];
chk('the picture is on disk, and can be lost', is_file($kept) && unlink($kept));
$again = importPagePicture($db, $src, 1, $uid, ['root' => $root]);
chk('a lost picture is fetched again', $again['status'] === 200 && is_file($kept) && count($pictureAsks()) === 2, json_encode($again['body']));
chk('...into the same row, and no other is made', ($again['body']['fileId'] ?? 0) === $fileId && $row() === $before, $row());
chk('a page with no picture', importPagePicture($db, $src, 2, $uid, ['root' => $root])['body']['reason'] === 'no_picture');
chk('a page that is not there', importPagePicture($db, $src, 50, $uid, ['root' => $root])['body']['reason'] === 'no_picture');
$served = importFileServeRow($db, $fileId, $root);
chk('the stored picture may be shown', $served !== null && $served['mime'] === 'image/jpeg' && $served['size'] > 0);
$path = (string)$db->query("SELECT StoragePath FROM tblImportFiles WHERE Id = {$fileId}")->fetch_row()[0];
file_put_contents($root . '-outside.jpg', $picture);
$db->query("UPDATE tblImportFiles SET StoragePath = '../" . basename($root) . "-outside.jpg' WHERE Id = {$fileId}");
chk('a path outside the folder is not shown', importFileServeRow($db, $fileId, $root) === null);
unlink($root . '-outside.jpg');
$db->query("UPDATE tblImportFiles SET StoragePath = '{$path}', MimeType = 'text/html' WHERE Id = {$fileId}");
chk('nothing but a picture type is shown', importFileServeRow($db, $fileId, $root) === null);
$db->query("UPDATE tblImportFiles SET MimeType = 'image/jpeg' WHERE Id = {$fileId}");

echo "a songbook switched on too early\n";
$db->query("UPDATE tblSongbooks SET IsDisabled = 0 WHERE Id = {$book}");
$a = importItemAccept($db, $second, 1, $uid);
chk('accepting is refused and no song is made', $a['status'] === 409 && $a['body']['reason'] === 'book_switched_on'
    && $count('tblSongs', "SongbookAbbr = 'INV'") === 0, json_encode($a['body']));
chk('the screens are told', importItemView($db, $second)['body']['switchedOnEarly'] === true
    && importItemsList($db, $src)['body']['switchedOnEarly'] === true && importSourceView($db, $src)['body']['switchedOnEarly'] === true);
$db->query("UPDATE tblSongbooks SET IsDisabled = 1 WHERE Id = {$book}");
$a = importItemAccept($db, $second, 1, $uid);
chk('switched off again, it is accepted', $a['status'] === 200, json_encode($a['body']));

echo "a book that is now only lent\n";
$state['collection'] = ['inlibrary'];
$forget();
$asked = count($pictureAsks());
foreach (['list' => importItemsList($db, $src), 'song' => importItemView($db, $id),
    'picture' => importPagePicture($db, $src, 1, $uid, ['root' => $root])] as $what => $answer) {
    chk("the {$what} is closed", $answer['status'] === 409 && $answer['body']['reason'] === 'source_closed', json_encode($answer['body']));
    chk("...and sends no words", !str_contains(json_encode($answer['body']), 'lantern'));
}
chk('the stored picture is not shown', importFileServeRow($db, $fileId, $root) === null);
chk('and nothing more was fetched', count($pictureAsks()) === $asked);

importTestDone();
