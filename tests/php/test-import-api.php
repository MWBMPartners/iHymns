<?php

declare(strict_types=1);

/**
 * iHymns — the book import API (#1766 step 4)
 *
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: asks the real api.php to search, add, tick and read a book, with a
 * stand-in for the Internet Archive on this machine, and checks who is let in.
 *
 * DETAILED: real requests to a throw-away server and database. The list of
 * actions is read from api.php, so a new one is checked the day it is added.
 * Without IHYMNS_TEST_DSN it prints SKIP: NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-import-api.php
 */

require_once __DIR__ . '/lib/test_server.php';

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}
$is = static function (string $label, mixed $want, mixed $got): void { chk($label, $got === $want, 'got ' . json_encode($got)); };

$ctx = lh_boot('ihymns_t1766_api');
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$db = $ctx['db'];
$repo = $ctx['repo'];

/* ---- a stand-in for the Archive --------------------------------------- */
$stubDir = sys_get_temp_dir() . '/ihymns-ia-stub-' . getmypid();
mkdir($stubDir);
$xml = '<?xml version="1.0" encoding="UTF-8"?><DjVuXML><BODY><OBJECT width="2400" height="1800"><PARAM name="PAGE" value="mybook_0001.djvu"/><HIDDENTEXT><PAGECOLUMN><REGION><PARAGRAPH>';
foreach ([[80, 700, '101 THE PAPER BOATS.'], [300, 300, '1. the invented kite is rising over the quiet hill tonight'],
    [340, 300, 'and every lantern on the shore is shining for the travellers home'],
    [380, 300, 'so lift your voices while the kettle whistles in the little kitchen']] as [$y, $x, $line]) {
    $xml .= '<LINE>';
    foreach (explode(' ', $line) as $word) {
        $w = strlen($word) * 17;
        $xml .= sprintf('<WORD coords="%d,%d,%d,%d" x-confidence="90">%s</WORD>', $x, $y + 30, $x + $w, $y, $word);
        $x += $w + 14;
    }
    $xml .= '</LINE>';
}
$xml .= '</PARAGRAPH></REGION></PAGECOLUMN></HIDDENTEXT></OBJECT></BODY></DjVuXML>';
file_put_contents("$stubDir/book.xml", $xml);
file_put_contents("$stubDir/router.php", <<<'STUB'
<?php
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$xml = file_get_contents(__DIR__ . '/book.xml');
if ($path === '/advancedsearch.php') {
    echo json_encode(['response' => ['numFound' => 1, 'docs' => [['identifier' => 'mybook', 'title' => 'Invented Hymns', 'collection' => ['americana']]]]]);
} elseif ($path === '/metadata/mybook') {
    echo json_encode(['server' => 'ia1.us.archive.org', 'dir' => '/1/items/mybook',
        'files' => [['name' => 'mybook_djvu.xml', 'size' => (string)strlen($xml), 'md5' => md5($xml)]],
        'metadata' => ['identifier' => 'mybook', 'title' => 'Invented Hymns', 'collection' => ['americana'], 'language' => 'eng', 'date' => '1890', 'imagecount' => '1']]);
} elseif ($path === '/download/mybook/mybook_djvu.xml') {
    if (preg_match('/^bytes=(\d+)-(\d+)$/', $_SERVER['HTTP_RANGE'] ?? '', $m)) {
        http_response_code(206);
        echo substr($xml, (int)$m[1], (int)$m[2] - (int)$m[1] + 1);
    } else {
        echo $xml;
    }
} else {
    http_response_code(404);
}
STUB);
$sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
$port = (int)explode(':', (string)stream_socket_get_name($sock, false))[1];
fclose($sock);
$stub = testServerStart([PHP_BINARY, '-S', "127.0.0.1:{$port}", "$stubDir/router.php"],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $stubDir);
for ($i = 0; $i < 50 && !($c = @fsockopen('127.0.0.1', $port)); $i++) { usleep(100000); }

/* The server keeps its working files beside public_html; leave no new folder behind. */
$made = array_values(array_filter(["$repo/appWeb/uploads/imports/reading", "$repo/appWeb/uploads/imports", "$repo/appWeb/uploads"],
    static fn(string $d): bool => !is_dir($d)));
register_shutdown_function(static function () use ($ctx, $stub, $stubDir, $made): void {
    testServerStop($stub);
    foreach (glob("$stubDir/*") ?: [] as $f) { @unlink($f); }
    @rmdir($stubDir);
    foreach ($made as $d) { @rmdir($d); } /* only empties are removed */
    lh_stop($ctx);
});

$set = $db->prepare('INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES (?, ?) ON DUPLICATE KEY UPDATE SettingValue = VALUES(SettingValue)');
foreach (['ia_base_url' => "http://127.0.0.1:{$port}", 'ia_allow_loopback' => '1'] as $k => $v) {
    $set->bind_param('ss', $k, $v);
    $set->execute();
}
$tokens = [];
foreach ([7001 => 'admin', 7002 => 'editor', 7003 => 'user'] as $uid => $role) {
    $tokens[$role] = bin2hex(random_bytes(32));
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, PasswordHash, Role, IsActive) VALUES ({$uid}, '{$role}', '{$role}', 'x', '{$role}', 1)");
    $db->query("INSERT INTO tblApiTokens (Token, UserId, ExpiresAt) VALUES ('" . hash('sha256', $tokens[$role]) . "', {$uid}, NOW() + INTERVAL 1 DAY)");
}

$get = static fn(string $action, string $query = '', ?string $role = 'admin'): array
    => lh_call($ctx, 'alpha', $action, ['bearer' => $role === null ? null : $tokens[$role], 'query' => $query]);
$post = static fn(string $action, array $body, ?string $role = 'admin'): array
    => lh_call($ctx, 'alpha', $action, ['bearer' => $role === null ? null : $tokens[$role], 'body' => $body]);
/* A browser: the sign-in cookie, and whatever Origin it is given. */
$cookie = static function (string $action, array $body, string $origin) use ($ctx, $tokens): array {
    $ch = curl_init($ctx['servers']['alpha'] . '/api.php?action=' . $action);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_COOKIE => 'ihymns_auth=' . $tokens['admin'],
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Requested-With: XMLHttpRequest', 'Origin: ' . $origin]]);
    $raw = (string)curl_exec($ch);
    return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'data' => (array)json_decode($raw, true), 'raw' => $raw];
};
$answer = static fn(array $r): array => [$r['status'], $r['data']['reason'] ?? ''];

echo "who is let in\n";
preg_match_all("/case '(admin_import_\w+)':/", (string)file_get_contents("$repo/appWeb/public_html/api.php"), $m);
$actions = $m[1];
chk('the actions are found in api.php (' . count($actions) . ')', count($actions) >= 11);
$reads = ['admin_import_search', 'admin_import_look', 'admin_import_sources', 'admin_import_source',
    'admin_import_items', 'admin_import_item', 'admin_import_clear_preview'];
foreach ($actions as $action) {
    $isRead = in_array($action, $reads, true);
    $call = static fn(?string $role): array => $isRead ? $get($action, '', $role) : $post($action, [], $role);
    $is("{$action}: nobody is told to sign in", [401, 'signed_out'], $answer($call(null)));
    $is("{$action}: an ordinary user is refused", [403, 'forbidden'], $answer($call('user')));
    $is("{$action}: an editor is refused", [403, 'forbidden'], $answer($call('editor')));
    $is("{$action}: the other method is refused", 405, ($isRead ? $post($action, []) : $get($action))['status']);
    if (!$isRead) {
        $is("{$action}: a browser from another site is refused", [403, 'csrf'], $answer($cookie($action, [], 'https://elsewhere.test')));
        $is("{$action}: an empty request is refused, not acted on", [422, 'bad_request'], $answer($post($action, [])));
    }
}

echo "\nfind, add, tick and read\n";
$r = $get('admin_import_search', '&q=invented');
$is('search finds the book', [200, 'mybook'], [$r['status'], $r['data']['books'][0]['item'] ?? null]);
$is('look shows it', 200, $get('admin_import_look', '&item=mybook')['status']);
$r = $post('admin_import_source_add', ['item' => 'mybook', 'partLabel' => '']);
$sid = (int)($r['data']['sourceId'] ?? 0);
chk('added', $r['status'] === 200 && $sid > 0, $r['raw']);

/* A songbook for the import starts hidden. */
$r = $post('admin_songbook_create', ['abbreviation' => 'INV', 'name' => 'Invented Hymns', 'is_disabled' => true]);
$bookId = (int)($r['data']['id'] ?? 0);
chk('a hidden songbook is made', $bookId > 0, $r['raw']);
$is('...and it is hidden', 1, (int)$db->query("SELECT IsDisabled FROM tblSongbooks WHERE Id = {$bookId}")->fetch_row()[0]);
$r = $post('admin_songbook_create', ['abbreviation' => 'SHN', 'name' => 'Shown', 'is_disabled' => 'true']);
$is('only an exact true hides it', 0, (int)$db->query("SELECT IsDisabled FROM tblSongbooks WHERE Abbreviation = 'SHN'")->fetch_row()[0]);
$is('the songbook is chosen', 200, $post('admin_import_source_book', ['sourceId' => $sid, 'songbookId' => $bookId])['status']);

$is('reading before the tick is refused', 409, $post('admin_import_read_start', ['sourceId' => $sid, 'clientRef' => '11111111-0000-0000-0000-000000000001'])['status']);
$r = $post('admin_import_check', ['sourceId' => $sid, 'kind' => 'checked', 'ticked' => 'yes']);
chk('a tick that is not exactly true is refused', $r['status'] >= 400, $r['raw']);
$is('the tick', 200, $post('admin_import_check', ['sourceId' => $sid, 'kind' => 'checked', 'ticked' => true])['status']);

/* #2459: this server is the alpha site, so all three must have recorded the switch-on rule. */
$r = $post('admin_import_read_start', ['sourceId' => $sid, 'clientRef' => '11111111-0000-0000-0000-000000000002']);
chk('no reading while a site is behind', $r['status'] === 409 && ($r['data']['reason'] ?? '') === 'sites_not_ready'
    && ($r['data']['sites'] ?? null) === ['alpha', 'beta', 'production'], $r['raw']);
foreach (['alpha', 'beta', 'production'] as $channel) {
    $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('site_ready_import_guard_{$channel}', '2027-01-02 00:00:00')");
}
$r = $post('admin_import_read_start', ['sourceId' => $sid, 'clientRef' => '11111111-0000-0000-0000-000000000002']);
$run = (int)($r['data']['runId'] ?? 0);
chk('reading starts', $run > 0, $r['raw']);
for ($i = 0; $i < 10; $i++) {
    $r = $post('admin_import_read_next', ['runId' => $run]);
    if ($r['status'] !== 200 || ($r['data']['stage'] ?? '') === 'done') { break; }
}
$is('it is read over the network to the end', [200, 'done'], [$r['status'], $r['data']['stage'] ?? $r['raw']]);
$r = $get('admin_import_source', "&id={$sid}");
$is('the book shows its song', [200, 1], [$r['status'], $r['data']['counts']['waiting'] ?? null]);
$is('the screen is given the hidden songbook to choose', true, in_array(['abbr' => 'INV', 'hidden' => true], array_map(
    static fn(array $b): array => ['abbr' => $b['abbr'], 'hidden' => $b['hidden']], $r['data']['songbooks'] ?? []), true));
$is('with no site locked, anyone may read what is accepted', true, $r['data']['wordsVisibleToEveryone'] ?? null);
$db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('content_gating_channels', 'alpha,beta') ON DUPLICATE KEY UPDATE SettingValue = VALUES(SettingValue)");
$is('...still so while one site is open', true, $get('admin_import_source', "&id={$sid}")['data']['wordsVisibleToEveryone'] ?? null);
$db->query("UPDATE tblAppSettings SET SettingValue = 'alpha,beta,production' WHERE SettingKey = 'content_gating_channels'");
$is('...not once all three lock words', false, $get('admin_import_source', "&id={$sid}")['data']['wordsVisibleToEveryone'] ?? null);
chk('no words of the book are sent', !str_contains($r['raw'], 'lantern'), $r['raw']);
$r = $get('admin_import_sources');
$is('it is in the list', [$sid], array_column($r['data']['sources'] ?? [], 'sourceId'));
$r = $get('admin_import_source', "&id={$sid}");
$version = (int)$r['data']['version'];
$is('the language is changed', 200, $post('admin_import_source_update', ['sourceId' => $sid, 'version' => $version, 'partLabel' => 'Vol. 1', 'language' => 'cy'])['status']);
$is('...an old page is told so', 409, $post('admin_import_source_update', ['sourceId' => $sid, 'version' => $version, 'partLabel' => '', 'language' => 'en'])['status']);
$is('stopping a finished read is refused', 409, $post('admin_import_read_stop', ['runId' => $run])['status']);
$is('a book that is not there', 404, $get('admin_import_source', '&id=999999')['status']);

echo "\nthe page picture address\n";
$picture = "$repo/appWeb/uploads/imports/zz-test-" . getmypid();
mkdir($picture, 0750, true);
$img = imagecreatetruecolor(4, 4);
imagejpeg($img, "$picture/p.jpg");
register_shutdown_function(static function () use ($picture): void { @unlink("$picture/p.jpg"); @rmdir($picture); });
$rel = basename($picture) . '/p.jpg';
$sha = str_repeat('a', 64);
$db->query("INSERT INTO tblImportFiles (SourceId, Kind, UploadSha256, Sha256, StoragePath, MimeType, SizeBytes) VALUES ({$sid}, 'page_picture', '{$sha}', '{$sha}', '{$rel}', 'image/jpeg', 1)");
$fileId = (int)$db->insert_id;
$fetch = static function (int $id, ?string $role) use ($ctx, $tokens): array {
    $ch = curl_init($ctx['servers']['alpha'] . '/manage/import-file.php?id=' . $id);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $role === null ? [] : ['Cookie: ihymns_auth=' . $tokens[$role]]]);
    $raw = (string)curl_exec($ch);
    $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), strtolower(substr($raw, 0, $size)), substr($raw, $size)];
};
[$code, , $sent] = $fetch($fileId, null);
$is('signed out: 403 and nothing', [403, ''], [$code, $sent]);
[$code, , $sent] = $fetch($fileId, 'editor');
$is('an editor: 403 and nothing', [403, ''], [$code, $sent]);
[$code, $headers, $sent] = $fetch($fileId, 'admin');
$is('an admin gets the picture', [200, (string)file_get_contents("$picture/p.jpg")], [$code, $sent]);
foreach (['content-type: image/jpeg', 'x-content-type-options: nosniff', "content-security-policy: default-src 'none'; sandbox",
    'cache-control: private, max-age=600', 'content-disposition: inline'] as $want) {
    chk("...with {$want}", str_contains($headers, $want), $headers);
}
[$code, , $sent] = $fetch(999999, 'admin');
$is('no such file: 404 and nothing', [404, ''], [$code, $sent]);
$db->query("UPDATE tblImportFiles SET StoragePath = '../../public_html/index.php' WHERE Id = {$fileId}");
[$code, , $sent] = $fetch($fileId, 'admin');
$is('a path outside the folder: 404 and nothing', [404, ''], [$code, $sent]);

echo "\nreviewing over the API\n";
$r = $get('admin_import_items', "&source={$sid}");
$itemId = (int)($r['data']['items'][0]['itemId'] ?? 0);
chk('the songs are listed', $r['status'] === 200 && $itemId > 0, $r['raw']);
$r = $get('admin_import_item', "&id={$itemId}");
$is('one song is shown', [200, $itemId], [$r['status'], $r['data']['item']['itemId'] ?? null]);
$draft = $r['data']['item']['draft'] ?? [];
$draft['title'] = 'Paper Boats';
$r = $post('admin_import_item_edit', ['itemId' => $itemId, 'version' => 1, 'draft' => $draft]);
$is('it is edited', [200, 2], [$r['status'], $r['data']['version'] ?? null]);
$is('set aside', 200, $post('admin_import_item_set_aside', ['itemId' => $itemId, 'version' => 2])['status']);
$is('opened again', 200, $post('admin_import_item_reopen', ['itemId' => $itemId, 'version' => 3])['status']);
$is('turning down needs a reason', 422, $post('admin_import_item_reject', ['itemId' => $itemId, 'version' => 4])['status']);
$r = $post('admin_import_item_split', ['itemId' => $itemId, 'version' => 4]);
$is('a split must say where', [422, 'bad_request'], $answer($r));
$r = $post('admin_import_item_split', ['itemId' => $itemId, 'version' => 4, 'section' => 0, 'line' => 2]);
$halves = $r['data']['newItemIds'] ?? [];
chk('split into two', $r['status'] === 200 && count($halves) === 2, $r['raw']);
$r = $post('admin_import_item_join', ['itemId' => $halves[0], 'version' => 1, 'otherId' => $halves[1], 'otherVersion' => 1]);
$joined = (int)($r['data']['itemId'] ?? 0);
chk('joined again', $r['status'] === 200 && $joined > 0, $r['raw']);
$r = $post('admin_import_item_split', ['itemId' => $joined, 'version' => 1, 'section' => 1, 'line' => 0]);
$halves = $r['data']['newItemIds'] ?? [];
if (count($halves) !== 2) {
    $r = $post('admin_import_item_split', ['itemId' => $joined, 'version' => 1, 'section' => 0, 'line' => 2]);
    $halves = $r['data']['newItemIds'] ?? [];
}
chk('split again', count($halves) === 2, $r['raw']);

$titled = static function (int $id, string $title) use ($get, $post): int {
    $view = $get('admin_import_item', "&id={$id}")['data']['item'];
    $draft = $view['draft'];
    $draft['title'] = $title;
    return (int)($post('admin_import_item_edit', ['itemId' => $id, 'version' => $view['version'], 'draft' => $draft])['data']['version'] ?? 0);
};
$r = $post('admin_import_item_accept', ['itemId' => $halves[0], 'version' => $titled((int)$halves[0], 'Paper Boats')]);
$songId = (string)($r['data']['songId'] ?? '');
chk('accepted', $r['status'] === 200 && $songId !== '', $r['raw']);

echo "\nproposed corrections over the API\n";
$version = $titled((int)$halves[1], 'Paper Boats');
$r = $post('admin_import_item_correct', ['itemId' => $halves[1], 'version' => $version, 'songId' => $songId]);
$is('the other half is sent as a correction', [200, $songId], [$r['status'], $r['data']['songId'] ?? $r['raw']]);
preg_match_all("/case '(admin_lyrics_queue\w*)':/", (string)file_get_contents("$repo/appWeb/public_html/api.php"), $m);
$is('the three list actions are in api.php', 3, count($m[1]));
foreach ($m[1] as $action) {
    $isRead = $action !== 'admin_lyrics_queue_decide';
    $call = static fn(?string $role): array => $isRead ? $get($action, '', $role) : $post($action, [], $role);
    $is("{$action}: nobody is told to sign in", [401, 'signed_out'], $answer($call(null)));
    $is("{$action}: an editor is refused", [403, 'forbidden'], $answer($call('editor')));
    $is("{$action}: the other method is refused", 405, ($isRead ? $post($action, []) : $get($action))['status']);
}
$is('a browser from another site cannot answer', [403, 'csrf'], $answer($cookie('admin_lyrics_queue_decide', [], 'https://elsewhere.test')));
$r = $get('admin_lyrics_queue');
$queueId = (int)($r['data']['entries'][0]['queueId'] ?? 0);
chk('the entry is listed', $r['status'] === 200 && $queueId > 0, $r['raw']);
$r = $get('admin_lyrics_queue_entry', "&id={$queueId}");
chk('one entry has both sets of words', $r['status'] === 200 && ($r['data']['current'] ?? []) !== [] && ($r['data']['proposed'] ?? []) !== [], $r['raw']);
$sha = (string)($r['data']['proposalSha'] ?? '');
$is('an answer needs the words that were shown', [409, 'changed_elsewhere'],
    $answer($post('admin_lyrics_queue_decide', ['queueId' => $queueId, 'decision' => 'approved'])));
$r = $post('admin_lyrics_queue_decide', ['queueId' => $queueId, 'decision' => 'approved', 'proposalSha' => $sha]);
if ($r['status'] === 409 && ($r['data']['reason'] ?? '') === 'would_drop_details') {
    $r = $post('admin_lyrics_queue_decide', ['queueId' => $queueId, 'decision' => 'approved', 'proposalSha' => $sha, 'confirmDrop' => true]);
}
$is('approved', [200, 'approved'], [$r['status'], $r['data']['decision'] ?? $r['raw']]);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
