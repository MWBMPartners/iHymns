<?php

declare(strict_types=1);

/**
 * iHymns — the book import inbox: reading what is in it (#1766 step 4)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the list of books in the inbox, and one book's details. Nothing here
 * changes anything, and no words of any book are sent.
 *
 * For staff only: the caller checks `import_scanned_books` (D-172).
 *
 * Plan: docs/plans/book-import-screens-1766.md section 4.5.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_lock_sites.php';

const IMPORT_LIST_MAX = 200;

/** The songbook's columns. A site without the hidden mark has no hidden books. */
function _importBookColumns(\mysqli $db): string
{
    $has = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'tblSongbooks' AND COLUMN_NAME = 'IsDisabled'")->fetch_row() !== null;
    return 'b.`Id` AS `BookId`, b.`Abbreviation`, b.`Name` AS `BookName`, ' . ($has ? 'b.`IsDisabled`' : '0') . ' AS `BookHidden`';
}

function _importBookShape(array $row): ?array
{
    if ($row['BookId'] === null) {
        return null;
    }
    return ['id' => (int)$row['BookId'], 'abbr' => (string)$row['Abbreviation'], 'name' => (string)$row['BookName'],
        'hidden' => (int)$row['BookHidden'] === 1];
}

/** @return array<int,array<string,int>> source id => state => how many */
function _importStateCounts(\mysqli $db, array $sourceIds): array
{
    if ($sourceIds === []) {
        return [];
    }
    $in = implode(',', array_map('intval', $sourceIds));
    $counts = [];
    foreach ($db->query("SELECT `SourceId`, `State`, COUNT(*) FROM `tblImportItems` WHERE `SourceId` IN ({$in})
            GROUP BY `SourceId`, `State`")->fetch_all(MYSQLI_NUM) as [$source, $state, $n]) {
        $counts[(int)$source][(string)$state] = (int)$n;
    }
    return $counts;
}

/** ELI5: the books in the inbox, the most recently changed first. */
function importSourcesList(\mysqli $db): array
{
    if (!importInboxReady($db)) {
        return importNotReady();
    }
    $columns = _importBookColumns($db);
    /* @disabled-visible: staff import (#1766) — a hidden book is the normal target of a new import. */
    $rows = $db->query("SELECT s.`Id`, s.`Title`, s.`PartLabel`, s.`Creator`, s.`UpdatedAt`, {$columns},
            (SELECT c.`Kind` FROM `tblImportChecks` c WHERE c.`SourceId` = s.`Id` ORDER BY c.`Id` DESC LIMIT 1) AS `LastCheck`,
            EXISTS(SELECT 1 FROM `tblImportRuns` r WHERE r.`SourceId` = s.`Id` AND r.`Status` IN ('queued', 'running')) AS `Reading`
        FROM `tblImportSources` s LEFT JOIN `tblSongbooks` b ON b.`Id` = s.`TargetSongbookId`
        ORDER BY s.`UpdatedAt` DESC, s.`Id` DESC LIMIT " . IMPORT_LIST_MAX)->fetch_all(MYSQLI_ASSOC);
    $counts = _importStateCounts($db, array_column($rows, 'Id'));
    $sources = [];
    foreach ($rows as $row) {
        $id = (int)$row['Id'];
        $sources[] = ['sourceId' => $id, 'title' => (string)$row['Title'], 'partLabel' => (string)$row['PartLabel'],
            'creator' => (string)$row['Creator'], 'songbook' => _importBookShape($row), 'checked' => $row['LastCheck'] === 'checked',
            'reading' => (int)$row['Reading'] === 1, 'counts' => (object)($counts[$id] ?? []), 'updatedAt' => (string)$row['UpdatedAt']];
    }
    return importAnswer(200, ['sources' => $sources]);
}

/** ELI5: everything about one book in the inbox. */
function importSourceView(\mysqli $db, int $sourceId): array
{
    if (!importInboxReady($db)) {
        return importNotReady();
    }
    $columns = _importBookColumns($db);
    /* @disabled-visible: staff import (#1766) — a hidden book is the normal target of a new import. */
    $s = $db->prepare("SELECT s.*, {$columns} FROM `tblImportSources` s
        LEFT JOIN `tblSongbooks` b ON b.`Id` = s.`TargetSongbookId` WHERE s.`Id` = ?");
    $s->bind_param('i', $sourceId);
    $s->execute();
    $source = $s->get_result()->fetch_assoc();
    $s->close();
    if (!$source) {
        return importRefusal(404, 'no_source', 'That book is not in the inbox.');
    }

    $s = $db->prepare('SELECT c.`Kind`, c.`EvidenceText`, c.`PublishedYear`, c.`Reason`, c.`MadeAt`, u.`DisplayName` FROM `tblImportChecks` c
        LEFT JOIN `tblUsers` u ON u.`Id` = c.`MadeBy` WHERE c.`SourceId` = ? ORDER BY c.`Id` DESC LIMIT 1');
    $s->bind_param('i', $sourceId);
    $s->execute();
    $check = $s->get_result()->fetch_assoc();
    $s->close();
    if ($check) {
        $check = ['kind' => $check['Kind'], 'madeBy' => $check['DisplayName'], 'madeAt' => $check['MadeAt'],
            'evidenceText' => $check['EvidenceText'], 'publishedYear' => $check['PublishedYear'] === null ? null : (int)$check['PublishedYear'],
            'reason' => $check['Reason']];
    }

    $s = $db->prepare('SELECT r.`Id`, r.`Status`, r.`PagesDone`, r.`CreatedAt`, r.`FinishedAt`, r.`ErrorText`, r.`Splitter`, r.`MetaJson`,
            u.`DisplayName` FROM `tblImportRuns` r LEFT JOIN `tblUsers` u ON u.`Id` = r.`StartedBy`
        WHERE r.`SourceId` = ? ORDER BY r.`Id` DESC LIMIT 50');
    $s->bind_param('i', $sourceId);
    $s->execute();
    $runs = [];
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $run) {
        $meta = json_decode((string)($run['MetaJson'] ?? ''), true);
        $runs[] = ['runId' => (int)$run['Id'], 'status' => $run['Status'], 'pagesDone' => (int)$run['PagesDone'],
            'startedBy' => $run['DisplayName'], 'startedAt' => $run['CreatedAt'], 'finishedAt' => $run['FinishedAt'],
            'errorText' => $run['ErrorText'], 'splitter' => $run['Splitter'],
            'dropped' => is_array($meta) && isset($meta['dropped']) ? $meta['dropped'] : null];
    }
    $s->close();

    $s = $db->prepare("SELECT COUNT(*) FROM `tblImportItems` WHERE `SourceId` = ? AND `State` = 'waiting' AND `CheckResult` = 'look'");
    $s->bind_param('i', $sourceId);
    $s->execute();
    $toCheck = (int)$s->get_result()->fetch_row()[0];
    $s->close();

    /* The books a person may choose between, hidden ones included: an import's book usually is. */
    /* @disabled-visible: staff import (#1766) */
    $books = [];
    foreach ($db->query("SELECT {$columns} FROM `tblSongbooks` b ORDER BY b.`Name`, b.`Id`")->fetch_all(MYSQLI_ASSOC) as $row) {
        $books[] = _importBookShape($row);
    }

    return importAnswer(200, [
        'songbooks' => $books,
        'source'   => ['sourceId' => $sourceId, 'kind' => $source['Kind'], 'item' => $source['Kind'] === 'ia' ? $source['SourceKey'] : null,
            'title' => (string)$source['Title'], 'partLabel' => (string)$source['PartLabel'], 'creator' => $source['Creator'],
            'publisher' => $source['Publisher'], 'published' => $source['PublishedText'], 'url' => $source['SourceUrl'],
            'pages' => $source['PageCount'] === null ? null : (int)$source['PageCount'], 'language' => $source['Language']],
        'songbook' => _importBookShape($source),
        'check'    => $check ?: null,
        'runs'     => $runs,
        'counts'   => (object)(_importStateCounts($db, [$sourceId])[$sourceId] ?? []),
        'toCheck'  => $toCheck,
        'version'  => (int)$source['Version'],
        /* The sites share the songs: unless all of them lock words, anyone may read what is accepted. */
        'wordsVisibleToEveryone' => contentLockSitesNow() !== CONTENT_LOCK_ALL_SITES,
    ]);
}
