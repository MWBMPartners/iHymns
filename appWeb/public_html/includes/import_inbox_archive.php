<?php

declare(strict_types=1);

/**
 * iHymns — the book import inbox: finding an Internet Archive book and reading it in (#1766 step 4)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: search the Archive, add one book to the inbox, tick that it has been
 * checked, then read it in. Reading is done in small steps that the browser
 * asks for one after another, so a slow day at the Archive cannot lose the lot
 * and closing the page loses nothing.
 *
 * DETAILED: a book the Archive only lends, or has locked, is refused at every
 * step (D-166): when looked at, added, ticked, and before anything more is
 * fetched or stored. Fetching may use an answer about the book up to 10 minutes
 * old; ticking, starting and storing (pages or songs) always ask live. Nothing here
 * writes a song or a public-domain mark. Permissions are the caller's job
 * (`import_scanned_books`, D-172).
 *
 * Plan: docs/plans/book-import-screens-1766.md section 4.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_store.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_files.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ia_client.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ia_layout.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ia_reconcile.php';        /* iaRecSegmentOcr() and the splitter names */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'identifier_normalize.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'media_language.php';

const IMPORT_STEP_SECONDS     = 10;    /* how long one step works before answering */
const IMPORT_WORK_FILE_HOURS  = 24;    /* a half-read book's file is removed after this */
const IMPORT_DAMAGED_LIMIT    = 2;     /* damaged downloads of one file before the reading ends */

/** A value from the Archive: one thing, or a list of things, as one line of text. */
function _importArchiveText(mixed $value): string
{
    if (is_array($value)) {
        return implode('; ', array_filter(array_map('_importArchiveText', $value), 'strlen'));
    }
    if (is_scalar($value)) {
        return trim((string)$value);
    }
    return '';
}

/** ELI5: the Archive gave no answer: say whether it asked us to wait. */
function _importArchiveSilent(): array
{
    $wait = iaSlowDownSecondsLeft();
    if ($wait > 0) {
        return importRefusal(429, 'slow_down', 'The Internet Archive asked us to slow down. Try again later.', ['retryAfter' => $wait]);
    }
    return importRefusal(502, 'archive_unreachable', 'The Internet Archive did not answer. Try again.');
}

/**
 * ELI5: what the Archive says about this book now, or why it may not be used.
 *
 * @param ?int $reuse seconds an earlier answer may be reused; null asks live
 * @return array{refusal:?array, metadata:array<string,mixed>}
 */
function _importArchiveAsk(\mysqli $db, string $identifier, ?int $reuse = null): array
{
    $metadata = iaCachedMetadata($db, $identifier, $reuse === null, $reuse);
    if ($metadata === null) {
        return ['refusal' => _importArchiveSilent(), 'metadata' => []];
    }
    $why = iaAccessRefusal($metadata);
    return ['refusal' => $why === null ? null : importRefusal(422, 'borrow_only', $why), 'metadata' => $metadata];
}

/** ELI5: the details of a book that a person is shown. */
function _importArchiveDetails(string $identifier, array $metadata): array
{
    $about = is_array($metadata['metadata'] ?? null) ? $metadata['metadata'] : [];
    $pictures = false;
    foreach ((array)($metadata['files'] ?? []) as $file) {
        $pictures = $pictures || str_ends_with((string)(is_array($file) ? ($file['name'] ?? '') : ''), '_jp2.zip');
    }
    $language = _importArchiveText($about['language'] ?? null);
    $pages = (int)_importArchiveText($about['imagecount'] ?? null);
    return [
        'item'             => $identifier,
        'title'            => _importArchiveText($about['title'] ?? null),
        'creator'          => _importArchiveText($about['creator'] ?? null),
        'publisher'        => _importArchiveText($about['publisher'] ?? null),
        'date'             => _importArchiveText($about['date'] ?? null),
        'pages'            => $pages > 0 ? $pages : null,
        'copyright'        => _importArchiveText([$about['possible-copyright-status'] ?? null, $about['rights'] ?? null]),
        'licenseUrl'       => _importArchiveText($about['licenseurl'] ?? null),
        'language'         => $language === '' ? null : mediaLanguageReadExternal($language)['tag'],
        'hasWordPositions' => iaPickWordBoxFile($identifier, $metadata) !== null,
        'hasPictures'      => $pictures,
    ];
}

/** Archive item => the source that already holds it. */
function _importArchiveSources(\mysqli $db, array $items): array
{
    if ($items === [] || !importInboxReady($db)) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($items), '?'));
    $s = $db->prepare("SELECT `SourceKey`, `Id` FROM `tblImportSources` WHERE `Kind` = 'ia' AND `SourceKey` IN ({$marks})");
    $s->bind_param(str_repeat('s', count($items)), ...$items);
    $s->execute();
    $found = [];
    foreach ($s->get_result()->fetch_all(MYSQLI_NUM) as [$key, $id]) {
        $found[(string)$key] = (int)$id;
    }
    $s->close();
    return $found;
}

/** ELI5: search the Archive's book titles. */
function importArchiveSearch(\mysqli $db, string $words, int $page): array
{
    $words = trim($words);
    if ($words === '' || mb_strlen($words) > 200) {
        return importRefusal(422, 'bad_request', 'Type part of the book\'s title.');
    }
    $page = max(1, $page);
    $found = iaSearchTexts($words, $page);
    if ($found === null) {
        return _importArchiveSilent();
    }
    $rows = [];
    foreach ($found['books'] as $book) {
        $item = _importArchiveText($book['identifier'] ?? null);
        if (!iaIdentifierValid($item)) {
            continue;
        }
        $collections = array_map('strtolower', array_map('_importArchiveText', (array)($book['collection'] ?? [])));
        $pages = (int)_importArchiveText($book['imagecount'] ?? null);
        $rows[] = [
            'item'        => $item,
            'title'       => _importArchiveText($book['title'] ?? null),
            'creator'     => _importArchiveText($book['creator'] ?? null),
            'publisher'   => _importArchiveText($book['publisher'] ?? null),
            'date'        => _importArchiveText($book['date'] ?? null),
            'pages'       => $pages > 0 ? $pages : null,
            'lendingOnly' => array_intersect($collections, IA_LENDING_HINT_COLLECTIONS) !== [],
        ];
    }
    $sources = _importArchiveSources($db, array_column($rows, 'item'));
    foreach ($rows as $i => $row) {
        $rows[$i]['sourceId'] = $sources[$row['item']] ?? null;
    }
    return importAnswer(200, ['total' => $found['total'], 'page' => $page, 'books' => $rows]);
}

/** ELI5: look at one book, from a pasted link or ID. */
function importArchiveLook(\mysqli $db, string $linkOrId): array
{
    $item = ihymns_canonical_ia_identifier($linkOrId);
    if ($item === null || $item === '') {
        return importRefusal(422, 'not_an_archive_item', 'That is not an Internet Archive link or ID.');
    }
    $asked = _importArchiveAsk($db, $item);
    if ($asked['refusal'] !== null) {
        return $asked['refusal'];
    }
    $details = _importArchiveDetails($item, $asked['metadata']);
    $details['sourceId'] = _importArchiveSources($db, [$item])[$item] ?? null;
    return importAnswer(200, $details);
}

/** ELI5: put a book in the inbox. The same book gives back the same source. */
function importArchiveAdd(\mysqli $db, string $linkOrId, string $partLabel, int $userId): array
{
    if (!importInboxReady($db)) {
        return importNotReady();
    }
    $item = ihymns_canonical_ia_identifier($linkOrId);
    if ($item === null || $item === '') {
        return importRefusal(422, 'not_an_archive_item', 'That is not an Internet Archive link or ID.');
    }
    $asked = _importArchiveAsk($db, $item);
    if ($asked['refusal'] !== null) {
        return $asked['refusal'];
    }
    $details = _importArchiveDetails($item, $asked['metadata']);
    $answer = importSourceCreate($db, [
        'kind'          => 'ia',
        'sourceKey'     => $item,
        'metadata'      => $asked['metadata'],
        'partLabel'     => $partLabel,
        'title'         => $details['title'],
        'creator'       => $details['creator'],
        'publisher'     => $details['publisher'],
        'publishedText' => $details['date'],
        'sourceUrl'     => 'https://archive.org/details/' . $item,
        'pageCount'     => $details['pages'],
    ], $userId);
    if ($answer['status'] === 200 && $answer['body']['created']) {
        if ($details['language'] !== null) {
            importSourceUpdate($db, (int)$answer['body']['sourceId'], 1,
                ['partLabel' => $partLabel, 'language' => $details['language']], $userId);
        }
        logActivity('import.source.add', 'import_source', (string)$answer['body']['sourceId'], ['item' => $item], 'success', $userId);
    }
    return $answer;
}

/** @return array{Kind:string,SourceKey:string}|null */
function _importArchiveSourceRow(\mysqli $db, int $sourceId): ?array
{
    $s = $db->prepare('SELECT `Kind`, `SourceKey` FROM `tblImportSources` WHERE `Id` = ?');
    $s->bind_param('i', $sourceId);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row ?: null;
}

/**
 * ELI5: record the "I have checked" tick (or take it back), with what the
 * Archive says about the year and copyright, fetched by this site.
 */
function importArchiveCheck(\mysqli $db, int $sourceId, string $kind, bool $ticked, string $reason, int $userId): array
{
    if (!importInboxReady($db)) {
        return importNotReady();
    }
    $data = ['ticked' => $ticked, 'reason' => $reason];
    /* Taking a check back asks nobody: it must work when the Archive cannot be reached. */
    if ($kind === 'checked' && $ticked) {
        $source = _importArchiveSourceRow($db, $sourceId);
        if ($source !== null && $source['Kind'] === 'ia') {
            $asked = _importArchiveAsk($db, $source['SourceKey']);
            if ($asked['refusal'] !== null) {
                return $asked['refusal'];
            }
            $details = _importArchiveDetails($source['SourceKey'], $asked['metadata']);
            $data['facts'] = ['copyright' => $details['copyright'], 'licenseUrl' => $details['licenseUrl'], 'date' => $details['date']];
        }
    }
    $answer = importCheckRecord($db, $sourceId, $kind, $data, $userId);
    if ($answer['status'] === 200) {
        logActivity('import.source.' . $kind, 'import_source', (string)$sourceId, ['checkId' => $answer['body']['checkId']], 'success', $userId);
    }
    return $answer;
}

/**
 * ELI5: get the picture of one page, keeping a copy so it is fetched once.
 *
 * @param array{root?:string} $options `root` is for tests
 */
function importPagePicture(\mysqli $db, int $sourceId, int $page, int $userId, array $options = []): array
{
    if (!importInboxReady($db)) {
        return importNotReady();
    }
    $none = importRefusal(404, 'no_picture', 'There is no picture of that page.');
    $source = _importArchiveSourceRow($db, $sourceId);
    if ($source === null) {
        return importRefusal(404, 'no_source', 'That book is not in the inbox.');
    }
    if ($source['Kind'] !== 'ia') {
        return $none;
    }
    $asked = _importArchiveAsk($db, $source['SourceKey'], IMPORT_OPEN_CHECK_REUSE);
    if ($asked['refusal'] !== null) {
        if ($asked['refusal']['body']['reason'] === 'borrow_only') {
            return importRefusal(409, 'source_closed', $asked['refusal']['body']['error']);
        }
        return $asked['refusal'];
    }
    $s = $db->prepare('SELECT p.`RemoteRef`, f.`Id` AS `FileId`, f.`StoragePath` FROM `tblImportPages` p
        LEFT JOIN `tblImportFiles` f ON f.`Id` = p.`FileId` WHERE p.`SourceId` = ? AND p.`PageNumber` = ?');
    $s->bind_param('ii', $sourceId, $page);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    if (!$row) {
        return $none;
    }
    $root = (string)($options['root'] ?? importFilesRoot());
    if ($row['FileId'] !== null && is_file($root . DIRECTORY_SEPARATOR . $row['StoragePath'])) {
        return importAnswer(200, ['fileId' => (int)$row['FileId']]);
    }
    if ((string)$row['RemoteRef'] === '') {
        return $none;
    }
    /* Asked before downloading; importFileStore() asks again, holding the source. */
    if (!importSourceIsOpen($db, $sourceId)) {
        return importRefusal(409, 'not_checked', 'Nothing can be stored until the book has been checked.');
    }
    $bytes = iaFetchPagePicture($source['SourceKey'], $asked['metadata'], (string)$row['RemoteRef']);
    if ($bytes === null) {
        return _importArchiveSilent();
    }
    $temporary = (string)tempnam(sys_get_temp_dir(), 'ihymns_page_');
    try {
        if ($temporary === '' || file_put_contents($temporary, $bytes) !== strlen($bytes)) {
            return importRefusal(507, 'storage_full', 'The site could not save the picture. It may be out of disk space.');
        }
        $kept = importFileStore($db, $sourceId, $temporary, $userId, ['pageNumber' => $page, 'root' => $root]);
    } finally {
        if ($temporary !== '') {
            @unlink($temporary);
        }
    }
    return $kept['status'] === 200 ? importAnswer(200, ['fileId' => $kept['body']['fileId']]) : $kept;
}

/* ---- reading a book, a step at a time --------------------------------- */

/** The folder for a half-read book's working files, outside the public folder. */
function _importReadingDir(array $options): ?string
{
    $root = (string)($options['root'] ?? importFilesRoot());
    $dir = $root . DIRECTORY_SEPARATOR . 'reading';
    if (!is_dir($root) && !@mkdir($root, 0750, true) && !is_dir($root)) {
        return null;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
        return null;
    }
    return $dir;
}

/** Remove one reading's working files. */
function _importDropWork(string $dir, int $runId): void
{
    foreach (['part', 'xml', 'bad', 'retry'] as $ending) {
        $file = $dir . DIRECTORY_SEPARATOR . $runId . '.' . $ending;
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

/** ELI5: start reading a checked book. Asking twice with the same `clientRef` starts one reading. */
function importReadStart(\mysqli $db, int $sourceId, string $clientRef, int $userId, array $options = []): array
{
    if (!importInboxReady($db)) {
        return importNotReady();
    }
    $source = _importArchiveSourceRow($db, $sourceId);
    if ($source === null) {
        return importRefusal(404, 'no_source', 'That book is not in the inbox.');
    }
    if ($source['Kind'] !== 'ia') {
        return importRefusal(422, 'bad_source', 'Only Internet Archive books can be read this way.');
    }
    $asked = _importArchiveAsk($db, $source['SourceKey']);
    if ($asked['refusal'] !== null) {
        return $asked['refusal'];
    }
    $dir = _importReadingDir($options);
    if ($dir !== null) {
        foreach ((array)glob($dir . DIRECTORY_SEPARATOR . '*') as $old) {
            if (is_file($old) && filemtime($old) < time() - IMPORT_WORK_FILE_HOURS * 3600) {
                @unlink($old);
            }
        }
    }
    $answer = importRunStart($db, $sourceId, [
        'route'      => 'archive',
        'clientRef'  => $clientRef,
        'engine'     => _importArchiveText($asked['metadata']['metadata']['ocr'] ?? null),
        'oneAtATime' => true,
    ], $userId);
    if ($answer['status'] === 200 && $answer['body']['created']) {
        logActivity('import.run.start', 'import_run', (string)$answer['body']['runId'], ['sourceId' => $sourceId], 'success', $userId);
    }
    return $answer;
}

function _importReadRun(\mysqli $db, int $runId): ?array
{
    $s = $db->prepare('SELECT r.`Id`, r.`SourceId`, r.`Route`, r.`Status`, r.`ErrorText`, s.`SourceKey`
        FROM `tblImportRuns` r JOIN `tblImportSources` s ON s.`Id` = r.`SourceId` WHERE r.`Id` = ?');
    $s->bind_param('i', $runId);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row ?: null;
}

function _importProgress(int $runId, string $stage, int $done, int $total, array $more = []): array
{
    return importAnswer(200, $more + ['runId' => $runId, 'stage' => $stage, 'done' => $done, 'total' => $total]);
}

/**
 * ELI5: do the next piece of a reading, for about ten seconds, and say how far
 * it has got. Ask again until `stage` is `done`.
 *
 * DETAILED stages: `download` (the word-position file, in parts), `pages`
 * (20 at a time), `songs` (the whole book is split and stored in one go).
 *
 * @param array{root?:string,seconds?:int,partBytes?:int} $options for tests
 */
function importReadNext(\mysqli $db, int $runId, int $userId, array $options = []): array
{
    if (!importInboxReady($db)) {
        return importNotReady();
    }
    $run = _importReadRun($db, $runId);
    if ($run === null || $run['Route'] !== 'archive') {
        return importRefusal(404, 'no_run', 'That reading of the book does not exist.');
    }
    /* Two tabs on one reading would fetch and store the same things at once. */
    $lock = 'ihymns_import_read_' . $runId;
    $s = $db->prepare('SELECT GET_LOCK(?, 0)');
    $s->bind_param('s', $lock);
    $s->execute();
    $got = (int)$s->get_result()->fetch_row()[0] === 1;
    $s->close();
    if (!$got) {
        return importRefusal(409, 'busy', 'This book is being read in another window.');
    }
    try {
        return _importReadStep($db, $runId, $userId, $options);
    } finally {
        $s = $db->prepare('SELECT RELEASE_LOCK(?)');
        $s->bind_param('s', $lock);
        $s->execute();
        $s->get_result();
        $s->close();
    }
}

function _importReadStep(\mysqli $db, int $runId, int $userId, array $options): array
{
    $run = _importReadRun($db, $runId);
    if ($run === null) {
        return importRefusal(404, 'no_run', 'That reading of the book does not exist.');
    }
    $sourceId = (int)$run['SourceId'];
    if ($run['Status'] === 'finished') {
        $n = (int)$db->query('SELECT COUNT(*) FROM `tblImportItems` WHERE `FromItemId` IS NULL AND `RunId` = ' . $runId)->fetch_row()[0];
        return _importProgress($runId, 'done', $n, $n, ['items' => $n, 'replaced' => 0, 'notReadAgain' => 0]);
    }
    if ($run['Status'] !== 'queued' && $run['Status'] !== 'running') {
        return importRefusal(409, 'run_closed', 'That reading has already ended.');
    }
    if (!importSourceIsOpen($db, $sourceId)) {
        return _importNotChecked();
    }
    $dir = _importReadingDir($options);
    if ($dir === null) {
        return importRefusal(507, 'storage_full', 'The site could not make a working folder.');
    }
    $item = (string)$run['SourceKey'];
    $asked = _importArchiveAsk($db, $item, IMPORT_OPEN_CHECK_REUSE);
    if ($asked['refusal'] !== null) {
        return _importReadRefused($db, $runId, $dir, $asked['refusal'], $userId);
    }
    $metadata = $asked['metadata'];
    $seconds = (int)($options['seconds'] ?? IMPORT_STEP_SECONDS);

    $picked = iaPickWordBoxFile($item, $metadata);
    if ($picked !== null && $picked['size'] < 1) {
        $picked = null;
    }
    $base = $dir . DIRECTORY_SEPARATOR . $runId;
    $xml = null;
    if ($picked !== null && !is_file($base . '.bad')) {
        $xml = $base . '.xml';
        if (!is_file($xml)) {
            return _importReadDownload($db, $item, $metadata, $picked, $base, $runId, $userId, $seconds, (int)($options['partBytes'] ?? IA_PART_BYTES));
        }
    }

    /* How many pages, and are the "how sure" figures a percentage? */
    $total = 0;
    $figures = 0;
    $low = 0;
    if ($xml !== null) {
        try {
            foreach (iaLayoutPages($xml) as $page) {
                $total++;
                foreach ($page['words'] as $word) {
                    if ($word[5] !== null) {
                        $figures++;
                        if ($word[5] < IA_LAYOUT_DOUBT_BELOW) {
                            $low++;
                        }
                    }
                }
            }
        } catch (\RuntimeException $e) {
            /* A damaged file: use the plain text, as the splitter would. */
            rename($xml, $base . '.bad');
            $xml = null;
            $total = 0;
        }
    }
    $text = null;
    if ($xml === null) {
        $read = iaCachedFulltext($db, $item, false, $metadata);
        if ($read === null) {
            if (_iaPickFulltextFile($item, $metadata) !== null) {
                return _importArchiveSilent();
            }
            importRunEnd($db, $runId, 'failed', 'The Archive has no text for this book.', $userId);
            return importRefusal(422, 'no_text', 'The Internet Archive has no text for this book.');
        }
        $text = $read['text'];
        /* Page breaks are form feeds; a text without them cannot be tied to pages. */
        $total = str_contains($text, "\f") ? substr_count($text, "\f") + 1 : 0;
    }

    $s = $db->prepare('SELECT p.`PageNumber` FROM `tblImportPageTexts` t JOIN `tblImportPages` p ON p.`Id` = t.`PageId` WHERE t.`RunId` = ?');
    $s->bind_param('i', $runId);
    $s->execute();
    $stored = array_flip(array_map('intval', array_column($s->get_result()->fetch_all(MYSQLI_NUM), 0)));
    $s->close();

    if (count($stored) < $total) {
        /* Words are about to be kept: ask live, as the songs step does. */
        $asked = _importArchiveAsk($db, $item);
        if ($asked['refusal'] !== null) {
            return _importReadRefused($db, $runId, $dir, $asked['refusal'], $userId);
        }
        return _importReadPages($db, $runId, $asked['metadata'], $xml, $text, $stored, $total, $low * 2 <= $figures, $seconds);
    }
    return _importReadSongs($db, $runId, $sourceId, $item, $xml, $text, $dir, $userId);
}

/** The book may no longer be taken: end the reading and throw the working file away. */
function _importReadRefused(\mysqli $db, int $runId, string $dir, array $refusal, int $userId): array
{
    if ($refusal['body']['reason'] === 'borrow_only') {
        importRunEnd($db, $runId, 'failed', (string)$refusal['body']['error'], $userId);
        _importDropWork($dir, $runId);
    }
    return $refusal;
}

/** ELI5: fetch more of the word-position file. */
function _importReadDownload(\mysqli $db, string $item, array $metadata, array $picked, string $base, int $runId, int $userId,
    int $seconds, int $partBytes): array
{
    $part = $base . '.part';
    $size = $picked['size'];
    $sizeNow = static function () use ($part): int {
        clearstatcache(true, $part);
        return is_file($part) ? (int)filesize($part) : 0;
    };
    $have = $sizeNow();
    if ($have > $size) {
        @unlink($part);
        $have = 0;
    }
    $until = microtime(true) + $seconds;
    $got = false;
    while ($have < $size) {
        $bytes = iaFetchPart($item, $metadata, $picked, $have, min($partBytes, $size - $have));
        if ($bytes === null) {
            if (!$got) {
                return _importArchiveSilent();
            }
            break;
        }
        if (@file_put_contents($part, $bytes, FILE_APPEND) !== strlen($bytes)) {
            @unlink($part);
            return importRefusal(507, 'storage_full', 'The site could not save the file. It may be out of disk space.');
        }
        $have += strlen($bytes);
        $got = true;
        if (microtime(true) >= $until) {
            break;
        }
    }
    if ($have === $size) {
        if ($picked['md5'] !== null && md5_file($part) !== $picked['md5']) {
            @unlink($part);
            $damaged = (int)@file_get_contents($base . '.retry') + 1;
            /* The reading ends: left open, the page would fetch the whole file again and again. It also
               ends when the count cannot be written, so it says twice only when it was twice. */
            if ($damaged >= IMPORT_DAMAGED_LIMIT || @file_put_contents($base . '.retry', (string)$damaged) === false) {
                $why = 'The file from the Internet Archive arrived damaged' . ($damaged >= IMPORT_DAMAGED_LIMIT ? ' twice' : '')
                    . '. Try reading the book again later.';
                importRunEnd($db, $runId, 'failed', $why, $userId);
                _importDropWork(dirname($base), $runId);
                return importRefusal(502, 'damaged_download', $why);
            }
            return _importProgress($runId, 'download', 0, $size);
        }
        rename($part, $base . '.xml');
    }
    return _importProgress($runId, 'download', $have, $size);
}

/** The book's pages, from the word positions when we have them, else from the text. */
function _importReadSource(?string $xml, ?string $text): \Generator
{
    if ($xml !== null) {
        yield from iaLayoutPages($xml);
        return;
    }
    foreach (explode("\f", (string)$text) as $i => $pageText) {
        yield ['page' => $i + 1, 'name' => '', 'text' => $pageText, 'words' => null];
    }
}

/** ELI5: keep the next pages, 20 at a time. */
function _importReadPages(\mysqli $db, int $runId, array $metadata, ?string $xml, ?string $text, array $stored, int $total,
    bool $sureUsable, int $seconds): array
{
    $names = [];
    foreach ((array)($metadata['files'] ?? []) as $file) {
        if (is_array($file)) {
            $names[(string)($file['name'] ?? '')] = true;
        }
    }
    $until = microtime(true) + $seconds;
    $done = count($stored);
    $batch = [];
    $refused = null;
    $send = static function () use ($db, $runId, &$batch, &$done, &$refused): void {
        $answer = importPageStore($db, $runId, $batch);
        if ($answer['status'] !== 200) {
            $refused = $answer;
        } else {
            $done += count($batch);
        }
        $batch = [];
    };
    foreach (_importReadSource($xml, $text) as $page) {
        if (isset($stored[$page['page']])) {
            continue;
        }
        $words = $page['words'];
        $confidence = null;
        if ($words !== null) {
            $sum = 0;
            $count = 0;
            foreach ($words as $i => $word) {
                if (!$sureUsable) {
                    $words[$i][5] = null;
                } elseif ($word[5] !== null) {
                    $sum += $word[5];
                    $count++;
                }
            }
            if ($count > 0) {
                $confidence = round($sum / $count / 100, 3);
            }
        }
        /* The picture of word page X_0050.djvu is X_jp2.zip/X_jp2/X_0050.jp2 (measured). */
        $remote = '';
        if (preg_match('/^(.+)_(\d+)\.djvu$/', (string)$page['name'], $m) === 1 && isset($names[$m[1] . '_jp2.zip'])) {
            $remote = $m[1] . '_jp2.zip/' . $m[1] . '_jp2/' . $m[1] . '_' . $m[2] . '.jp2';
        }
        $batch[] = ['page' => $page['page'], 'text' => $page['text'], 'words' => $words, 'confidence' => $confidence, 'remoteRef' => $remote];
        if (count($batch) === IMPORT_PAGES_PER_CALL) {
            $send();
            if ($refused !== null || microtime(true) >= $until) {
                break;
            }
        }
    }
    if ($refused === null && $batch !== []) {
        $send();
    }
    return $refused ?? _importProgress($runId, 'pages', $done, $total);
}

/** ELI5: every page is stored: cut the book into songs and put them in the inbox. */
function _importReadSongs(\mysqli $db, int $runId, int $sourceId, string $item, ?string $xml, ?string $text, string $dir, int $userId): array
{
    $asked = _importArchiveAsk($db, $item); /* live: nothing is stored from a book just locked */
    if ($asked['refusal'] !== null) {
        return _importReadRefused($db, $runId, $dir, $asked['refusal'], $userId);
    }
    $metadata = $asked['metadata'];
    if (function_exists('set_time_limit')) {
        @set_time_limit(300);
    }
    $size = $xml !== null ? (int)filesize($xml) : strlen((string)$text);
    if (!phpEnsureMemoryFor(3 * $size + 32 * 1024 * 1024)) {
        importRunEnd($db, $runId, 'failed', 'The book is too large for this site to process.', $userId);
        _importDropWork($dir, $runId);
        return importRefusal(413, 'too_large_here', 'This book is too large for this site to process.');
    }
    $dropped = null;
    $pieces = [];
    $splitter = IA_LAYOUT_SPLITTER;
    if ($xml !== null) {
        $pieces = iaLayoutSegment((string)file_get_contents($xml), $dropped);
    }
    if ($pieces === []) {
        if ($text === null) {
            $read = iaCachedFulltext($db, $item, false, $metadata);
            if ($read === null && _iaPickFulltextFile($item, $metadata) !== null) {
                return _importArchiveSilent();
            }
            $text = $read === null ? null : $read['text'];
        }
        if ($text !== null) {
            $pieces = iaRecSegmentOcr($text, [], $dropped);
            $splitter = IA_REC_TEXT_SPLITTER;
        }
    }
    $answer = importItemsStore($db, $runId, $pieces, ['dropped' => $dropped, 'splitter' => $splitter]);
    if ($answer['status'] !== 200) {
        return $answer;
    }
    _importDropWork($dir, $runId);
    $body = $answer['body'];
    logActivity('import.run.finished', 'import_run', (string)$runId, ['sourceId' => $sourceId, 'items' => $body['items']], 'success', $userId);
    return _importProgress($runId, 'done', (int)$body['items'], (int)$body['items'], [
        'items' => (int)$body['items'], 'replaced' => (int)($body['replaced'] ?? 0), 'notReadAgain' => (int)($body['notReadAgain'] ?? 0),
    ]);
}

/** ELI5: give up on a reading. Pages already stored stay. */
function importReadStop(\mysqli $db, int $runId, int $userId, array $options = []): array
{
    $answer = importRunEnd($db, $runId, 'cancelled', 'Stopped by a person.', $userId);
    if ($answer['status'] === 200) {
        $dir = _importReadingDir($options);
        if ($dir !== null) {
            _importDropWork($dir, $runId);
        }
        logActivity('import.run.stop', 'import_run', (string)$runId, [], 'success', $userId);
    }
    return $answer;
}
