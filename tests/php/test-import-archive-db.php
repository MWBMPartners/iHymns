<?php

declare(strict_types=1);

/**
 * iHymns — finding an Archive book and reading it into the inbox (#1766 step 4)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: an invented three-page book served by a stand-in for the Internet
 * Archive. It is searched for, added, ticked and read in small steps, stopped,
 * carried on, broken on purpose and locked half way. Nothing leaves this
 * machine. Without IHYMNS_TEST_DSN this prints SKIP: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/import_inbox_archive.php';
require_once $web . '/includes/import_inbox_read.php';
require_once $web . '/includes/import_inbox_decide.php';

$db = importTestDb('archive');
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$count = static fn(string $t, string $where = '1'): int => (int)$db->query("SELECT COUNT(*) FROM {$t} WHERE {$where}")->fetch_row()[0];

$memory = &appSettingMemory();
$memory['ia_base_url']              = 'http://127.0.0.1:1'; /* not even a name is looked up */
$memory['ia_allow_loopback']        = '1';
$memory['ia_slow_down_until']       = '0';
$memory['secret_encryption_active'] = '0';

/* ---- an invented book ------------------------------------------------- */
function xmlPage(string $name, array $rows, string $sure = '90'): string
{
    $xml = '<OBJECT width="2400" height="1800"><PARAM name="PAGE" value="' . $name . '.djvu"/><HIDDENTEXT><PAGECOLUMN><REGION><PARAGRAPH>';
    foreach ($rows as [$y, $x, $text]) {
        $xml .= '<LINE>';
        foreach (explode(' ', $text) as $word) {
            $w = mb_strlen($word) * 17;
            $xml .= sprintf('<WORD coords="%d,%d,%d,%d" x-confidence="%s">%s</WORD>', $x, $y + 30, $x + $w, $y, $sure, htmlspecialchars($word, ENT_XML1));
            $x += $w + 14;
        }
        $xml .= '</LINE>';
    }
    return $xml . '</PARAGRAPH></REGION></PAGECOLUMN></HIDDENTEXT></OBJECT>';
}

function song(string $name, int $number, string $title, string $word, string $sure = '90'): string
{
    return xmlPage($name, [
        [80, 700, "{$number} {$title}."],
        [300, 300, "1. the invented {$word} is rising over the quiet hill tonight"],
        [340, 300, 'and every lantern on the shore is shining for the travellers home'],
        [380, 300, 'so lift your voices while the kettle whistles in the little kitchen'],
        [420, 300, 'and nobody is hurrying away from such a very gentle table'],
    ], $sure);
}

$bookXml = static fn(string $sure = '90'): string => '<?xml version="1.0" encoding="UTF-8"?><DjVuXML><BODY>'
    . song('mybook_0001', 101, 'THE PAPER BOATS', 'kite', $sure) . song('mybook_0002', 102, 'THE KETTLE SONG', 'kettle', $sure)
    . song('mybook_0003', 103, 'FOUR WINDOWS OPEN', 'window', $sure) . '</BODY></DjVuXML>';

/* What the stand-in Archive serves. A test changes these. */
$state = ['xml' => $bookXml(), 'md5' => null, 'collection' => ['americana'], 'status' => 200, 'words' => true,
    'text' => "101 THE PAPER BOATS.\n1. plain words about a boat on the water\nand a second line of it here\n\fnext page words\nmore words", 'asked' => []];
$meta = static function () use (&$state): array {
    $files = [['name' => 'mybook_djvu.txt', 'format' => 'DjVuTXT', 'size' => (string)strlen($state['text'])], ['name' => 'mybook_jp2.zip']];
    if ($state['words']) {
        $files[] = ['name' => 'mybook_djvu.xml', 'size' => (string)strlen($state['xml']), 'md5' => $state['md5'] ?? md5($state['xml'])];
    }
    return ['server' => 'ia1.us.archive.org', 'dir' => '/1/items/mybook', 'files' => $files,
        'metadata' => ['identifier' => 'mybook', 'title' => 'Invented Hymns', 'creator' => ['A. Writer', 'B. Writer'],
            'collection' => $state['collection'], 'language' => 'eng', 'date' => '1890', 'imagecount' => '3',
            'ocr' => 'Invented OCR 1.0', 'possible-copyright-status' => 'NOT_IN_COPYRIGHT']];
};
$GLOBALS['ia_test_transport'] = static function (string $url, ?string $range = null) use (&$state, $meta): array {
    $state['asked'][] = $url;
    if ($state['status'] !== 200) { return ['status' => $state['status'], 'bytes' => '', 'retryAfter' => '60']; }
    if (str_contains($url, '/advancedsearch.php')) {
        return ['status' => 200, 'retryAfter' => null, 'bytes' => json_encode(['response' => ['numFound' => 2, 'docs' => [
            ['identifier' => 'mybook', 'title' => 'Invented Hymns', 'collection' => ['americana']],
            ['identifier' => 'lentbook', 'title' => 'Lent Hymns', 'collection' => 'inlibrary', 'creator' => ['X', 'Y']],
        ]]])];
    }
    if (str_contains($url, '/metadata/')) {
        return ['status' => 200, 'bytes' => json_encode($meta()), 'retryAfter' => null];
    }
    $bytes = str_ends_with($url, '.xml') ? $state['xml'] : $state['text'];
    if ($range !== null) {
        [$from, $to] = array_map('intval', explode('-', $range));
        return ['status' => 206, 'bytes' => substr($bytes, $from, $to - $from + 1), 'retryAfter' => null];
    }
    return ['status' => 200, 'bytes' => $bytes, 'retryAfter' => null];
};
$forget = static function () use ($db, &$memory): void {
    $db->query('DELETE FROM tblIaFetchCache');
    $memory['ia_slow_down_until'] = '0';
};

$root = sys_get_temp_dir() . '/ihymns-import-' . getmypid();
register_shutdown_function(static function () use ($root): void {
    foreach (glob($root . '/reading/*') ?: [] as $f) { @unlink($f); }
    @rmdir($root . '/reading');
    @rmdir($root);
});
$opt = ['root' => $root, 'seconds' => 0, 'partBytes' => 1500];
$next = static fn(int $run, array $more = []): array => importReadNext($db, $run, $uid, $more + $opt);
$ref = static fn(int $n): string => sprintf('11111111-0000-0000-0000-%012d', $n);
/* Ask again until done or refused; returns the answers. */
$toEnd = static function (int $run, array $more = []) use ($next): array {
    $seen = [];
    for ($i = 0; $i < 60; $i++) {
        $a = $next($run, $more);
        $seen[] = $a;
        if ($a['status'] !== 200 || $a['body']['stage'] === 'done') { break; }
    }
    return $seen;
};
$stages = static fn(array $seen): array => array_values(array_unique(array_map(static fn(array $a): string => (string)($a['body']['stage'] ?? $a['body']['reason']), $seen)));
$last = static fn(array $seen): array => $seen[count($seen) - 1];

echo "finding a book\n";
$found = importArchiveSearch($db, 'invented (hymns) "OR" x:y', 1);
chk('search lists books and marks a lent one', $found['status'] === 200 && $found['body']['total'] === 2
    && $found['body']['books'][0]['lendingOnly'] === false && $found['body']['books'][1]['lendingOnly'] === true && $found['body']['books'][1]['creator'] === 'X; Y');
chk('only letters and digits of the search reach the query', str_contains(end($state['asked']), rawurlencode('title:(invented hymns OR x y) AND mediatype:texts')));
chk('an empty search is refused', importArchiveSearch($db, '  ', 1)['body']['reason'] === 'bad_request');
$look = importArchiveLook($db, 'https://archive.org/details/mybook/page/n3');
chk('a pasted link gives the book', $look['status'] === 200 && $look['body']['item'] === 'mybook' && $look['body']['language'] === 'en'
    && $look['body']['hasWordPositions'] === true && $look['body']['hasPictures'] === true && $look['body']['pages'] === 3 && $look['body']['sourceId'] === null);
chk('not an Archive link is refused', importArchiveLook($db, 'two words')['body']['reason'] === 'not_an_archive_item');
$state['collection'] = ['inlibrary'];
$forget();
chk('a lent book is refused when looked at', importArchiveLook($db, 'mybook')['body']['reason'] === 'borrow_only');
chk('and cannot be added', importArchiveAdd($db, 'mybook', '', $uid)['body']['reason'] === 'borrow_only' && $count('tblImportSources') === 0);
$state['collection'] = ['americana'];
$forget();

echo "adding and ticking\n";
$added = importArchiveAdd($db, 'mybook', 'Volume 1', $uid);
$src = (int)($added['body']['sourceId'] ?? 0);
chk('added', $added['status'] === 200 && $added['body']['created'] === true && $src > 0);
chk('added again gives the same source', importArchiveAdd($db, 'mybook', 'Other', $uid)['body'] === ['sourceId' => $src, 'created' => false]);
$view = importSourceView($db, $src)['body'];
chk('the source holds the details and the language', $view['source']['title'] === 'Invented Hymns' && $view['source']['language'] === 'en'
    && $view['source']['partLabel'] === 'Volume 1' && $view['source']['pages'] === 3 && $view['check'] === null && $view['wordsVisibleToEveryone'] === true);
chk('a stale version cannot change it', importSourceUpdate($db, $src, 1, ['partLabel' => 'x', 'language' => 'en'], $uid)['body']['reason'] === 'changed_elsewhere');
chk('a bad language is refused', importSourceUpdate($db, $src, $view['version'], ['language' => 'not a language'], $uid)['body']['reason'] === 'bad_language');
chk('reading needs the tick', importReadStart($db, $src, $ref(1), $uid, $opt)['body']['reason'] === 'not_checked');
chk('no tick, no check', importArchiveCheck($db, $src, 'checked', false, '', $uid)['body']['reason'] === 'tick_required' && $count('tblImportChecks') === 0);
chk('ticked', importArchiveCheck($db, $src, 'checked', true, '', $uid)['status'] === 200);
$check = importSourceView($db, $src)['body']['check'];
chk('the year and copyright words come from the Archive', $check['publishedYear'] === 1890 && str_contains($check['evidenceText'], 'NOT_IN_COPYRIGHT') && $check['madeBy'] === 'Curator');

echo "reading it in\n";
$start = importReadStart($db, $src, $ref(1), $uid, $opt);
$run = (int)($start['body']['runId'] ?? 0);
chk('a reading starts, with the Archive\'s scanning program', $start['status'] === 200 && $count('tblImportRuns', "Engine = 'Invented OCR 1.0'") === 1);
chk('the same ref gives the same reading', importReadStart($db, $src, $ref(1), $uid, $opt)['body'] === ['runId' => $run, 'created' => false]);
$second = importReadStart($db, $src, $ref(2), $uid, $opt);
chk('a second reading at once is refused, naming the first', $second['body']['reason'] === 'already_reading' && $second['body']['runId'] === $run);
chk('the list says it is being read', importSourcesList($db)['body']['sources'][0]['reading'] === true);

$a = $next($run);
chk('the file arrives a part at a time', $a['body']['stage'] === 'download' && $a['body']['done'] === 1500 && $a['body']['total'] === strlen($state['xml']));
unlink($root . '/reading/' . $run . '.part');
chk('a vanished working file is fetched again', $next($run)['body']['done'] === 1500);
$state['status'] = 429;
$slow = $next($run);
chk('told to slow down: says so and keeps the reading open', $slow['status'] === 429 && $slow['body']['retryAfter'] > 0 && $count('tblImportRuns', "Status = 'queued'") === 1);
$state['status'] = 200;
$forget();
$other = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
$other->query("SELECT GET_LOCK('ihymns_import_read_{$run}', 0)");
chk('two windows at once: busy', $next($run)['body']['reason'] === 'busy');
$other->close();
$seen = $toEnd($run);
$done = $last($seen)['body'];
chk('download, then pages, then songs', $stages($seen) === ['download', 'pages', 'done'], implode(',', $stages($seen)));
chk('three songs are in the inbox', $done['items'] === 3 && $count('tblImportItems', "SourceId = {$src}") === 3, json_encode($done));
chk('three pages with picture names and sureness', $count('tblImportPages', "SourceId = {$src} AND RemoteRef = 'mybook_jp2.zip/mybook_jp2/mybook_000" . "1.jp2'") === 1
    && $count('tblImportPages', "SourceId = {$src}") === 3 && $count('tblImportPageTexts', 'Confidence = 0.900') === 3);
chk('the run records the splitter and what was dropped', $count('tblImportRuns', "Id = {$run} AND Splitter = 'layout-2' AND JSON_EXTRACT(MetaJson, '$.dropped') IS NOT NULL") === 1);
chk('the working file is gone', (glob($root . '/reading/' . $run . '.*') ?: []) === []);
chk('asked again, still done', $next($run)['body']['stage'] === 'done');
$view = importSourceView($db, $src)['body'];
chk('the view counts the songs', $view['counts']->waiting === 3 && $view['runs'][0]['dropped'] !== null);
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, DisplayOrder, IsDisabled) VALUES ('IMP', 'Invented', 9, 1)");
importSourceSetTarget($db, $src, (int)$db->insert_id);
$item = $db->query("SELECT Id, Version FROM tblImportItems WHERE SourceId = {$src} ORDER BY SortOrder LIMIT 1")->fetch_assoc();
$accepted = importItemAccept($db, (int)$item['Id'], (int)$item['Version'], $uid);
chk('an unedited song is accepted in the source\'s language', $accepted['status'] === 200
    && $count('tblSongs', "SongbookAbbr = 'IMP' AND Language = 'en'") === 1, json_encode($accepted['body']));

echo "what can go wrong\n";
$db->query("UPDATE tblImportItems SET State = 'rejected' WHERE SourceId = {$src}");
$start = static function (int $n) use ($db, $src, $uid, $opt, $ref): int {
    return (int)(importReadStart($db, $src, $ref($n), $uid, $opt)['body']['runId'] ?? 0);
};
$state['md5'] = str_repeat('0', 32);
$forget();
$run = $start(3);
$seen = $toEnd($run, ['partBytes' => 100000]);
chk('a damaged download starts again once, then says so', $seen[0]['body']['done'] === 0 && $last($seen)['body']['reason'] === 'damaged_download', json_encode($stages($seen)));
chk('and ends the reading, so it is not fetched for ever', $count('tblImportRuns', "Id = {$run} AND Status = 'failed'") === 1
    && (glob($root . '/reading/' . $run . '.*') ?: []) === []);
/* The retry marker cannot be written (a folder stands where it goes): one try, and it says so (#2551). */
$forget();
$run = $start(31);
@mkdir($root . '/reading/' . $run . '.retry', 0750, true);
$seen = $toEnd($run, ['partBytes' => 100000]);
$why = (string)($last($seen)['body']['error'] ?? '');
chk('with no retry marker it ends after one damaged download', count($seen) === 1 && $last($seen)['body']['reason'] === 'damaged_download', json_encode($stages($seen)));
chk('...and does not say it arrived twice', str_contains($why, 'arrived damaged') && !str_contains($why, 'twice'), $why);
@rmdir($root . '/reading/' . $run . '.retry');
$fetched = count($state['asked']);
chk('asked again, nothing more is fetched', $next($run)['body']['reason'] === 'run_closed' && count($state['asked']) === $fetched);
$state['md5'] = null;
$forget();

$run = $start(9);
$next($run, ['partBytes' => 100000]); /* the word file has arrived */
$state['collection'] = ['inlibrary']; /* the saved "it is open" answer is left in place on purpose */
$a = $next($run);
chk('a book lent before the pages are kept: no words are stored', ($a['body']['reason'] ?? '') === 'borrow_only'
    && $count('tblImportPageTexts', "RunId = {$run}") === 0 && $count('tblImportRuns', "Id = {$run} AND Status = 'failed'") === 1
    && (glob($root . '/reading/' . $run . '.*') ?: []) === [], json_encode($a['body']));
$state['collection'] = ['americana'];
$forget();

$run = $start(4);
$next($run, ['partBytes' => 100000]);
chk('pages are stored', $next($run)['body']['stage'] === 'pages');
$state['collection'] = ['inlibrary']; /* the saved "it is open" answer is left in place on purpose */
$items = $count('tblImportItems');
$a = $next($run);
chk('a book lent between pages and songs: refused, nothing more stored', $a['body']['reason'] === 'borrow_only'
    && $count('tblImportItems') === $items && $count('tblImportRuns', "Id = {$run} AND Status = 'failed'") === 1 && (glob($root . '/reading/' . $run . '.*') ?: []) === []);
$state['collection'] = ['americana'];
$forget();

$state['xml'] = $bookXml('20');
$forget();
$run = $start(5);
$toEnd($run, ['partBytes' => 100000]);
chk('old-style sureness figures are stored as not given', $count('tblImportPageTexts', "RunId = {$run} AND Confidence IS NULL AND WordsJson LIKE '%,null]%'") === 3);
chk('and no song is flagged as doubtful for them', $count('tblImportItems', "RunId = {$run} AND JSON_CONTAINS(CheckFlags, '\"many_doubtful_words\"')") === 0);

$state['words'] = false;
$forget();
$run = $start(6);
$seen = $toEnd($run);
chk('no word file: pages from the text, then songs', $stages($seen) === ['pages', 'done'] && $count('tblImportPageTexts', "RunId = {$run} AND WordsJson IS NULL") === 2
    && $count('tblImportRuns', "Id = {$run} AND Splitter = 'text-3'") === 1, json_encode($stages($seen)));
$state['text'] = str_replace("\f", "\n", $state['text']);
$forget();
$run = $start(7);
$seen = $toEnd($run);
chk('text without page breaks goes straight to songs', $stages($seen) === ['done'] && $count('tblImportPageTexts', "RunId = {$run}") === 0, json_encode($stages($seen)));

$run = $start(8);
chk('a withdrawn check stops the reading', importArchiveCheck($db, $src, 'withdrawn', false, 'mistake', $uid)['status'] === 200
    && $next($run)['body']['reason'] === 'not_checked');
chk('and it can still be stopped', importReadStop($db, $run, $uid, $opt)['status'] === 200);
chk('a finished reading cannot be stopped', importReadStop($db, (int)$db->query("SELECT Id FROM tblImportRuns WHERE Status = 'finished' LIMIT 1")->fetch_row()[0], $uid, $opt)['body']['reason'] === 'run_closed');

importTestDone();
