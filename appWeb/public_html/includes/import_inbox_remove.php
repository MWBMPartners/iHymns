<?php

declare(strict_types=1);

/**
 * iHymns — the book import inbox: removing a withdrawn book's words and pictures (#1766 step 5c)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: once the "I have checked" tick has been taken back, a person can remove what was read
 * from the book: its page words, its page pictures, the songs nobody accepted and the proposed
 * words of its corrections. Songs already in a songbook are not touched.
 *
 * DETAILED: nothing here stores words, so it does not ask whether the book is open; it works ONLY
 * when the newest check is `withdrawn`. The person is shown counts first and sends back their
 * fingerprint, so a book that changed in between is not cleared blind. Database first, in one
 * transaction; picture files after. The files still to remove are written on the source
 * (MetaJson `filesToRemove`) inside that transaction, so one that could not be removed, or a
 * stop half way, is taken up by the next clear.
 *
 * What stays: the source, its checks, runs and pages; a decided item's row, state, song, dates
 * and title; each correction's review-list entry, its answer and its proposed version's row (only
 * the stored proposed words go). musicxml files are not page pictures and are not touched.
 *
 * Plan: docs/plans/book-import-screens-1766.md section 8.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_archive.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_decide.php';

/* Items nobody has decided are removed altogether; every other item keeps its row. */
const IMPORT_CLEAR_REMOVE_STATES = ['waiting', 'set_aside', 'replaced'];

/**
 * ELI5: what a clear would remove, or why it may not happen now. Call inside a transaction.
 *
 * @return array{refusal?:array,source?:array,plan?:array}
 */
function _importClearPlan(\mysqli $db, int $sourceId): array
{
    $source = importSourceLock($db, $sourceId);
    if ($source === null) { return ['refusal' => importRefusal(404, 'no_source', 'That book is not in the inbox.')]; }
    $s = $db->prepare('SELECT `Kind` FROM `tblImportChecks` WHERE `SourceId` = ? ORDER BY `Id` DESC LIMIT 1 FOR UPDATE');
    $s->bind_param('i', $sourceId);
    $s->execute();
    $check = $s->get_result()->fetch_row();
    $s->close();
    if (($check[0] ?? '') !== 'withdrawn') {
        return ['refusal' => importRefusal(409, 'still_checked', 'Take back the "I have checked" tick first.')];
    }

    $rows = static function (string $sql) use ($db, $sourceId): array {
        $s = $db->prepare($sql);
        $s->bind_param('i', $sourceId);
        $s->execute();
        $all = $s->get_result()->fetch_all(MYSQLI_ASSOC);
        $s->close();
        return $all;
    };
    $runs = $rows('SELECT `Id`, `Status` FROM `tblImportRuns` WHERE `SourceId` = ? ORDER BY `Id` FOR UPDATE');
    if (array_intersect(array_column($runs, 'Status'), ['queued', 'running']) !== []) {
        return ['refusal' => importRefusal(409, 'reading', 'The book is still being read. Press Stop first.')];
    }
    $items = $rows('SELECT i.`Id`, i.`State`, i.`Version`, i.`LyricsId`, i.`SongId`,
            (i.`MachineText` <> \'\' OR i.`MachineFirstLine` <> \'\' OR i.`MachineJson` IS NOT NULL OR i.`DraftJson` IS NOT NULL
             OR i.`MetaJson` IS NOT NULL
             OR EXISTS (SELECT 1 FROM `tblImportItemEvents` e WHERE e.`ItemId` = i.`Id` AND e.`BeforeJson` IS NOT NULL)) AS `HasWords`
        FROM `tblImportItems` i WHERE i.`SourceId` = ? ORDER BY i.`Id` FOR UPDATE');
    $remove = [];
    $empty = [];
    $undecided = 0;
    $taken = [];
    foreach ($items as $item) {
        if ($item['State'] === 'correction_sent' && _importCorrectionWaiting($db, $item)) {
            return ['refusal' => importRefusal(409, 'answer_in_queue',
                'A correction from this book is waiting in the review list. Answer it there first.')];
        }
        if (in_array($item['State'], IMPORT_CLEAR_REMOVE_STATES, true)) {
            $remove[] = (int)$item['Id'];
            if ($item['State'] !== 'replaced') { $undecided++; }
            continue;
        }
        if ((int)$item['HasWords'] === 1) { $empty[] = (int)$item['Id']; }
        if ($item['SongId'] !== null && in_array($item['State'], IMPORT_ITEM_STATES_SENT, true)) { $taken[$item['SongId']] = true; }
    }
    $pageTexts = $rows('SELECT t.`Id`, t.`PageId` FROM `tblImportPageTexts` t
        JOIN `tblImportPages` p ON p.`Id` = t.`PageId` WHERE p.`SourceId` = ? ORDER BY t.`Id` FOR UPDATE');
    $files = $rows("SELECT `Id`, `StoragePath`, `SizeBytes` FROM `tblImportFiles`
        WHERE `SourceId` = ? AND `Kind` = 'page_picture' ORDER BY `Id` FOR UPDATE");
    /* The proposed words of this book's corrections. None can still be waiting (refused above). A proposed
       version names the inbox song it came from, so only this book's are found. */
    $corrections = [];
    $tables = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME IN ('tblLyrics', 'tblLyricsSourceDocuments')")->fetch_row();
    if ((int)$tables[0] === 2 && $items !== []) {
        $from = array_map(static fn(array $i): string => IMPORT_CORRECTION_SOURCE . (int)$i['Id'], $items);
        $format = IMPORT_CORRECTION_FORMAT;
        $marks = implode(',', array_fill(0, count($from), '?'));
        /* Found without locking, then each row locked by its id: a locking search would hold every
           stored correction, other books' too (#2561). The items are locked, so this book gains none. */
        $s = $db->prepare("SELECT d.`Id` FROM `tblLyricsSourceDocuments` d JOIN `tblLyrics` ly ON ly.`Id` = d.`LyricsId`
            WHERE d.`Format` = ? AND ly.`Source` IN ({$marks}) ORDER BY d.`Id`");
        $s->bind_param(str_repeat('s', count($from) + 1), $format, ...$from);
        $s->execute();
        $found = array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'Id');
        $s->close();
        $lock = $db->prepare('SELECT `Id`, `LyricsId` FROM `tblLyricsSourceDocuments` WHERE `Id` = ? FOR UPDATE');
        foreach ($found as $documentId) {
            $lock->bind_param('i', $documentId);
            $lock->execute();
            $row = $lock->get_result()->fetch_assoc();
            if ($row !== null) { $corrections[] = $row; }
        }
        $lock->close();
    }
    $meta = json_decode((string)($source['MetaJson'] ?? ''), true) ?: [];
    $left = array_values(array_filter((array)($meta['filesToRemove'] ?? []), 'is_string'));

    $plan = [
        'runIds' => array_map('intval', array_column($runs, 'Id')),
        'remove' => $remove,
        'empty' => $empty,
        'textIds' => array_map('intval', array_column($pageTexts, 'Id')),
        'fileIds' => array_map('intval', array_column($files, 'Id')),
        'documentIds' => array_map('intval', array_column($corrections, 'Id')),
        'paths' => array_values(array_unique([...$left, ...array_column($files, 'StoragePath')])),
        'meta' => $meta,
        'counts' => [
            'pictures' => count($files),
            'pictureBytes' => (int)array_sum(array_column($files, 'SizeBytes')),
            'pagesOfWords' => count(array_unique(array_column($pageTexts, 'PageId'))),
            'undecidedSongs' => $undecided,
            'decidedSongs' => count($empty),
            'filesLeftOver' => count($left),
            'corrections' => count(array_unique(array_column($corrections, 'LyricsId'))),
        ],
        'songsKept' => array_keys($taken),
    ];
    sort($plan['songsKept']);
    $plan['fingerprint'] = hash('sha256', json_encode([$sourceId, $plan['remove'], $plan['empty'], $plan['textIds'],
        $plan['fileIds'], $plan['documentIds'], $plan['paths']], JSON_THROW_ON_ERROR));
    return ['source' => $source, 'plan' => $plan];
}

/** ELI5: the counts shown before anything is removed. Changes nothing. */
function importSourceClearPreview(\mysqli $db, int $sourceId): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    return importTransaction($db, static function () use ($db, $sourceId): array {
        $found = _importClearPlan($db, $sourceId);
        if (isset($found['refusal'])) { return $found['refusal']; }
        $plan = $found['plan'];
        return importAnswer(200, ['sourceId' => $sourceId, 'fingerprint' => $plan['fingerprint'], 'songsKept' => $plan['songsKept']]
            + $plan['counts']);
    });
}

/**
 * ELI5: remove them. `$fingerprint` is the one the person was shown.
 *
 * @param array{root?:string} $options `root` is for tests
 */
function importSourceClear(\mysqli $db, int $sourceId, string $fingerprint, int $userId, array $options = []): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    $done = null;
    $answer = importTransaction($db, static function () use ($db, $sourceId, $fingerprint, &$done): array {
        $found = _importClearPlan($db, $sourceId);
        if (isset($found['refusal'])) { return $found['refusal']; }
        $plan = $found['plan'];
        if (!hash_equals($plan['fingerprint'], $fingerprint)) {
            return importRefusal(409, 'changed_elsewhere', 'This book has changed since you looked. Look again.');
        }
        _importClearRows($db, $sourceId, $plan);
        $done = $plan;
        return importAnswer(200, ['sourceId' => $sourceId, 'songsKept' => $plan['songsKept']] + $plan['counts']);
    });
    if ($answer['status'] !== 200 || $done === null) { return $answer; }

    $root = (string)($options['root'] ?? importFilesRoot());
    $left = _importClearFiles($db, $sourceId, $root, $done['paths']);
    $dir = _importReadingDir($options);
    if ($dir !== null) {
        foreach ($done['runIds'] as $runId) { _importDropWork($dir, $runId); }
    }
    $answer['body']['filesNotRemoved'] = $left;
    logActivity('import.source.clear', 'import_source', (string)$sourceId, $done['counts'] + ['filesNotRemoved' => $left], 'success', $userId);
    return $answer;
}

/** The database part. Ids are this site's own whole numbers, so they are written into the SQL. */
function _importClearRows(\mysqli $db, int $sourceId, array $plan): void
{
    if ($plan['textIds'] !== []) {
        $db->query('DELETE FROM `tblImportPageTexts` WHERE `Id` IN (' . implode(',', $plan['textIds']) . ')');
    }
    if ($plan['fileIds'] !== []) {
        /* The page rows stay; their link to the picture is cleared by the database. */
        $db->query('DELETE FROM `tblImportFiles` WHERE `Id` IN (' . implode(',', $plan['fileIds']) . ')');
    }
    /* One at a time, so only these rows are locked. */
    foreach ($plan['documentIds'] as $documentId) {
        $db->query('DELETE FROM `tblLyricsSourceDocuments` WHERE `Id` = ' . (int)$documentId);
    }
    if ($plan['remove'] !== []) {
        $ids = implode(',', $plan['remove']);
        $db->query("UPDATE `tblImportItems` SET `FromItemId` = NULL WHERE `FromItemId` IN ({$ids})");
        $db->query("DELETE FROM `tblImportItemEvents` WHERE `ItemId` IN ({$ids})");
        $db->query("DELETE FROM `tblImportItems` WHERE `Id` IN ({$ids})");
    }
    if ($plan['empty'] !== []) {
        $ids = implode(',', $plan['empty']);
        $db->query("UPDATE `tblImportItems` SET `MachineText` = '', `MachineFirstLine` = '', `MachineJson` = NULL, `DraftJson` = NULL,
            `MetaJson` = NULL, `Version` = `Version` + 1 WHERE `Id` IN ({$ids})");
        $db->query("UPDATE `tblImportItemEvents` SET `BeforeJson` = NULL WHERE `ItemId` IN ({$ids})");
    }
    _importClearRemember($db, $sourceId, $plan['meta'], $plan['paths']);
}

/** Keep the list of picture files still to remove on the source. */
function _importClearRemember(\mysqli $db, int $sourceId, array $meta, array $paths): void
{
    unset($meta['filesToRemove']);
    if ($paths !== []) { $meta['filesToRemove'] = array_values($paths); }
    $json = $meta === [] ? null : json_encode($meta, JSON_THROW_ON_ERROR);
    $s = $db->prepare('UPDATE `tblImportSources` SET `MetaJson` = CONVERT(? USING utf8mb4), `Version` = `Version` + 1 WHERE `Id` = ?');
    $s->bind_param('si', $json, $sourceId);
    $s->execute();
    $s->close();
}

/** Remove the picture files no row names any more. Gives back how many could not be removed. */
function _importClearFiles(\mysqli $db, int $sourceId, string $root, array $paths): int
{
    $base = realpath($root);
    $left = [];
    $still = $db->prepare('SELECT 1 FROM `tblImportFiles` WHERE `StoragePath` = ? LIMIT 1');
    foreach ($paths as $relative) {
        /* A picture is named after its contents, so another book may hold the same one. */
        $still->bind_param('s', $relative);
        $still->execute();
        if ($still->get_result()->fetch_row() !== null) { continue; }
        if ($base === false) { $left[] = $relative; continue; }
        $path = $base . DIRECTORY_SEPARATOR . $relative;
        if (!file_exists($path)) { continue; }
        $real = realpath($path);
        if ($real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real) || !@unlink($real)) {
            $left[] = $relative;
        }
    }
    $still->close();
    if ($left !== []) { error_log('[import inbox] source ' . $sourceId . ': ' . count($left) . ' picture file(s) could not be removed'); }

    importTransaction($db, static function () use ($db, $sourceId, $left): array {
        $source = importSourceLock($db, $sourceId);
        if ($source !== null) {
            _importClearRemember($db, $sourceId, json_decode((string)($source['MetaJson'] ?? ''), true) ?: [], $left);
        }
        return importAnswer(200, []);
    });
    return count($left);
}
