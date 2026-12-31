<?php

declare(strict_types=1);

/**
 * iHymns — the book import inbox: reading what is in it (#1766 step 4)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the list of books in the inbox, one book's details, its songs and one
 * song. Nothing here changes anything. The book list and details send no words;
 * the song reads send them only while the book is open (D-166).
 *
 * For staff only: the caller checks `import_scanned_books` (D-172).
 *
 * Plan: docs/plans/book-import-screens-1766.md sections 4.5 and 6.1.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_lock_sites.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_archive.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_decide.php'; /* _importItemDraft() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ia_layout.php';           /* IA_LAYOUT_DOUBT_BELOW */

const IMPORT_LIST_MAX = 200;
const IMPORT_ITEMS_PAGE = 100;
const IMPORT_BOXES_PER_PAGE = 300;
const IMPORT_PAGES_PER_ITEM = 12;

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

/**
 * ELI5: was the book switched on while this import still holds it switched off? Only an older copy
 * of the site, or a change made straight to the database, can do that (#2551).
 */
function _importSwitchedOnEarly(array $row): bool
{
    return (int)($row['HoldsBookHidden'] ?? 0) === 1 && $row['BookId'] !== null && (int)$row['BookHidden'] === 0;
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
        'switchedOnEarly' => _importSwitchedOnEarly($source),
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

/* ---- the songs of one book (step 5) ----------------------------------- */

/** The newest check on a source, only to tell the screen; storing and accepting ask again for themselves. */
function _importLastCheck(\mysqli $db, int $sourceId): ?string
{
    $s = $db->prepare('SELECT `Kind` FROM `tblImportChecks` WHERE `SourceId` = ? ORDER BY `Id` DESC LIMIT 1');
    $s->bind_param('i', $sourceId);
    $s->execute();
    $row = $s->get_result()->fetch_row();
    $s->close();
    return $row === null ? null : (string)$row[0];
}

/**
 * ELI5: the source, if its words may be shown now; otherwise the refusal to send instead.
 *
 * DETAILED: an Archive book is asked about, reusing an answer up to 10 minutes old. A lent book is
 * 409 `source_closed`; no answer keeps its own 429 or 502. No words are read in either case.
 *
 * @return array{refusal:?array, source:array<string,mixed>}
 */
function _importOpenSource(\mysqli $db, int $sourceId): array
{
    $columns = _importBookColumns($db);
    /* @disabled-visible: staff import (#1766) — a hidden book is the normal target of a new import. */
    $s = $db->prepare("SELECT s.`Id`, s.`Kind`, s.`SourceKey`, s.`Title`, s.`Language`, s.`HoldsBookHidden`, {$columns}
        FROM `tblImportSources` s LEFT JOIN `tblSongbooks` b ON b.`Id` = s.`TargetSongbookId` WHERE s.`Id` = ?");
    $s->bind_param('i', $sourceId);
    $s->execute();
    $source = $s->get_result()->fetch_assoc();
    $s->close();
    if (!$source) {
        return ['refusal' => importRefusal(404, 'no_source', 'That book is not in the inbox.'), 'source' => []];
    }
    if ($source['Kind'] === 'ia') {
        $asked = _importArchiveAsk($db, (string)$source['SourceKey'], IMPORT_OPEN_CHECK_REUSE);
        if ($asked['refusal'] !== null) {
            $refusal = $asked['refusal']['body']['reason'] === 'borrow_only'
                ? importRefusal(409, 'source_closed', $asked['refusal']['body']['error']) : $asked['refusal'];
            return ['refusal' => $refusal, 'source' => []];
        }
    }
    return ['refusal' => null, 'source' => $source];
}

/** @return list<string> */
function _importStoredList(mixed $json): array
{
    $list = json_decode((string)($json ?? ''), true);
    return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
}

/**
 * ELI5: the songs read from one book, in book order, 100 at a time.
 *
 * @param array{show?:string,after?:int} $options `show`: waiting (default), look, all, or a state
 */
function importItemsList(\mysqli $db, int $sourceId, array $options = []): array
{
    if (!importInboxReady($db)) {
        return importNotReady();
    }
    $show = (string)($options['show'] ?? '');
    if ($show === '') {
        $show = 'waiting';
    }
    if (!in_array($show, ['look', 'all'], true) && !in_array($show, IMPORT_ITEM_STATES, true)) {
        return importRefusal(422, 'bad_request', 'That is not a list this page knows.');
    }
    $open = _importOpenSource($db, $sourceId);
    if ($open['refusal'] !== null) {
        return $open['refusal'];
    }

    /* $where holds only fixed text and a state name checked against IMPORT_ITEM_STATES above. */
    if ($show === 'all') {
        $where = "`State` <> 'replaced'";
    } elseif ($show === 'look') {
        $where = "`State` = 'waiting' AND `CheckResult` = 'look'";
    } else {
        $where = "`State` = '{$show}'";
    }
    $after = (int)($options['after'] ?? 0);
    $fromSort = 0;
    $fromId = 0;
    if ($after > 0) {
        $s = $db->prepare('SELECT `SortOrder`, `Id` FROM `tblImportItems` WHERE `Id` = ? AND `SourceId` = ?');
        $s->bind_param('ii', $after, $sourceId);
        $s->execute();
        $row = $s->get_result()->fetch_row();
        $s->close();
        if ($row !== null) {
            [$fromSort, $fromId] = [(int)$row[0], (int)$row[1]];
        }
    }
    $limit = IMPORT_ITEMS_PAGE + 1;
    $s = $db->prepare("SELECT `Id`, `Version`, `SongNumber`, `PrintedNumber`, `MachineTitle`, `MachineFirstLine`, `DraftJson`,
            `PageStart`, `PageEnd`, `State`, `CheckResult`, `CheckFlags`, `ProposedAction`, `MatchSongId`, `SongId`
        FROM `tblImportItems` WHERE `SourceId` = ? AND {$where}
          AND (`SortOrder` > ? OR (`SortOrder` = ? AND `Id` > ?)) ORDER BY `SortOrder`, `Id` LIMIT {$limit}");
    $s->bind_param('iiii', $sourceId, $fromSort, $fromSort, $fromId);
    $s->execute();
    $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();
    $next = null;
    if (count($rows) > IMPORT_ITEMS_PAGE) {
        array_pop($rows);
        $next = (int)$rows[count($rows) - 1]['Id'];
    }

    $items = [];
    foreach ($rows as $row) {
        $draft = null;
        if ($row['DraftJson'] !== null) {
            $draft = json_decode((string)$row['DraftJson'], true);
        }
        $title = (string)$row['MachineTitle'];
        $firstLine = (string)$row['MachineFirstLine'];
        $number = $row['SongNumber'] === null ? null : (int)$row['SongNumber'];
        if (is_array($draft)) {
            $title = (string)($draft['title'] ?? '');
            $firstLine = (string)($draft['components'][0]['lines'][0] ?? '');
        }
        $items[] = ['itemId' => (int)$row['Id'], 'version' => (int)$row['Version'], 'number' => $number,
            'printedNumber' => $row['PrintedNumber'], 'title' => $title, 'firstLine' => $firstLine,
            'pageStart' => $row['PageStart'] === null ? null : (int)$row['PageStart'],
            'pageEnd' => $row['PageEnd'] === null ? null : (int)$row['PageEnd'],
            'state' => $row['State'], 'check' => $row['CheckResult'], 'flags' => _importStoredList($row['CheckFlags']),
            'proposed' => $row['ProposedAction'], 'matchSongId' => $row['MatchSongId'], 'songId' => $row['SongId']];
    }
    return importAnswer(200, ['items' => $items, 'next' => $next, 'show' => $show,
        'source' => ['sourceId' => $sourceId, 'title' => (string)$open['source']['Title']],
        'songbook' => _importBookShape($open['source']),
        'switchedOnEarly' => _importSwitchedOnEarly($open['source']),
        'counts' => (object)(_importStateCounts($db, [$sourceId])[$sourceId] ?? [])]);
}

/** The item before or after this one in book order, among the states asked for (`$where`). */
function _importNeighbour(\mysqli $db, array $item, bool $after, string $where = 'any'): ?array
{
    $sourceId = (int)$item['SourceId'];
    $sort = (int)$item['SortOrder'];
    $id = (int)$item['Id'];
    /* Fixed text only. */
    $compare = $after ? '>' : '<';
    $order = $after ? 'ASC' : 'DESC';
    $where = ['any' => "`State` <> 'replaced'", 'waiting' => "`State` = 'waiting'",
        'join' => "`State` NOT IN ('" . implode("','", IMPORT_JOIN_SKIPS) . "')"][$where];
    $s = $db->prepare("SELECT `Id`, `Version`, `State`, `MachineTitle`, `DraftJson` FROM `tblImportItems` WHERE `SourceId` = ? AND {$where}
          AND (`SortOrder` {$compare} ? OR (`SortOrder` = ? AND `Id` {$compare} ?)) ORDER BY `SortOrder` {$order}, `Id` {$order} LIMIT 1");
    $s->bind_param('iiii', $sourceId, $sort, $sort, $id);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    if (!$row) {
        return null;
    }
    $title = (string)$row['MachineTitle'];
    if ($row['DraftJson'] !== null) {
        $title = (string)(json_decode((string)$row['DraftJson'], true)['title'] ?? '');
    }
    return ['itemId' => (int)$row['Id'], 'version' => (int)$row['Version'], 'state' => $row['State'], 'title' => $title];
}

/** ELI5: the song this one may be joined with on that side, or null. The rule of importItemJoin(). */
function _importJoinNeighbour(\mysqli $db, array $item, bool $after): ?array
{
    if (!in_array($item['State'], IMPORT_ITEM_STATES_OPEN, true)) {
        return null;
    }
    $other = _importNeighbour($db, $item, $after, 'join');
    if ($other === null || !in_array($other['state'], IMPORT_ITEM_STATES_OPEN, true)) {
        return null;
    }
    unset($other['state']);
    return $other;
}

/** ELI5: a section as the screen needs it. */
function _importSections(array $components): array
{
    $out = [];
    foreach ($components as $c) {
        $out[] = ['id' => $c['id'] ?? null, 'type' => (string)($c['type'] ?? 'verse'), 'number' => (int)($c['number'] ?? 0),
            'lines' => array_values(array_map('strval', (array)($c['lines'] ?? [])))];
    }
    return $out;
}

/**
 * ELI5: the pages one song is on, with a box round each word the scan was unsure of.
 *
 * DETAILED: boxes are sent only when the reading could say how sure it was (`$unsure`). Positions
 * are ten-thousandths of the page's width and height, so they fit a picture of any size.
 */
function _importItemPages(\mysqli $db, array $item, bool $fromArchive, bool $unsure): array
{
    if ($item['PageStart'] === null) {
        return [];
    }
    $sourceId = (int)$item['SourceId'];
    $from = (int)$item['PageStart'];
    $to = $item['PageEnd'] === null ? $from : (int)$item['PageEnd'];
    $to = min(max($from, $to), $from + IMPORT_PAGES_PER_ITEM - 1);
    $runId = (int)$item['RunId'];
    $s = $db->prepare('SELECT p.`PageNumber`, p.`FileId`, p.`RemoteRef`, t.`WordsJson` FROM `tblImportPages` p
        LEFT JOIN `tblImportPageTexts` t ON t.`PageId` = p.`Id` AND t.`RunId` = ?
        WHERE p.`SourceId` = ? AND p.`PageNumber` BETWEEN ? AND ? ORDER BY p.`PageNumber`');
    $s->bind_param('iiii', $runId, $sourceId, $from, $to);
    $s->execute();
    $pages = [];
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $boxes = [];
        $words = $unsure ? json_decode((string)($row['WordsJson'] ?? ''), true) : null;
        foreach (is_array($words) ? $words : [] as $word) {
            if (count($boxes) >= IMPORT_BOXES_PER_PAGE) {
                break;
            }
            if (is_array($word) && is_numeric($word[5] ?? null) && $word[5] < IA_LAYOUT_DOUBT_BELOW) {
                $boxes[] = ['word' => (string)$word[0], 'left' => (int)$word[1], 'top' => (int)$word[2],
                    'width' => (int)$word[3], 'height' => (int)$word[4]];
            }
        }
        $pages[] = ['page' => (int)$row['PageNumber'], 'fileId' => $row['FileId'] === null ? null : (int)$row['FileId'],
            'canFetch' => $fromArchive && (string)$row['RemoteRef'] !== '', 'boxes' => $boxes];
    }
    $s->close();
    return $pages;
}

/** ELI5: everything the review screen needs about one song. */
function importItemView(\mysqli $db, int $itemId): array
{
    if (!importInboxReady($db)) {
        return importNotReady();
    }
    $noItem = importRefusal(404, 'no_item', 'That song is not in the inbox.');
    /* Only the source first: no words are read until it is known to be open. */
    $s = $db->prepare('SELECT `SourceId` FROM `tblImportItems` WHERE `Id` = ?');
    $s->bind_param('i', $itemId);
    $s->execute();
    $found = $s->get_result()->fetch_row();
    $s->close();
    if ($found === null) {
        return $noItem;
    }
    $open = _importOpenSource($db, (int)$found[0]);
    if ($open['refusal'] !== null) {
        return $open['refusal'];
    }
    $source = $open['source'];

    $s = $db->prepare('SELECT i.*, u.`DisplayName` AS `Decider` FROM `tblImportItems` i
        LEFT JOIN `tblUsers` u ON u.`Id` = i.`DecidedBy` WHERE i.`Id` = ?');
    $s->bind_param('i', $itemId);
    $s->execute();
    $item = $s->get_result()->fetch_assoc();
    $s->close();
    if (!$item) {
        return $noItem;
    }
    $item['SourceLanguage'] = $source['Language'];
    $machine = json_decode((string)$item['MachineJson'], true) ?: [];
    $draft = _importItemDraft($item);
    $draft['components'] = array_values((array)($draft['components'] ?? []));
    $doubtful = null;
    if (is_array($machine['doubtful'] ?? null)) {
        $doubtful = array_values($machine['doubtful']);
    }
    $hints = ['writers' => array_values((array)($machine['hints']['writers'] ?? [])),
        'tunes' => array_values((array)($machine['hints']['tunes'] ?? []))];

    $match = null;
    if ($item['MatchSongId'] !== null) {
        /* @disabled-visible: staff import; the book is usually still hidden.
           @pd-scope-exempt: staff import (import_scanned_books), never shown to readers. */
        $s = $db->prepare('SELECT `SongId`, `Title`, `Number` FROM `tblSongs` s WHERE s.`SongId` = ? AND ' . songVisibleSql($db, 's'));
        $s->bind_param('s', $item['MatchSongId']);
        $s->execute();
        $song = $s->get_result()->fetch_assoc();
        $s->close();
        if ($song) {
            $match = ['songId' => $song['SongId'], 'title' => (string)$song['Title'],
                'number' => $song['Number'] === null ? null : (int)$song['Number'],
                'sections' => _importSections(ed2_currentComponents($db, $song['SongId']))];
        }
    }

    $before = _importNeighbour($db, $item, false);
    $after = _importNeighbour($db, $item, true);
    $nextWaiting = _importNeighbour($db, $item, true, 'waiting');

    return importAnswer(200, [
        'item' => ['itemId' => (int)$item['Id'], 'version' => (int)$item['Version'], 'state' => $item['State'],
            'printedNumber' => $item['PrintedNumber'],
            'pageStart' => $item['PageStart'] === null ? null : (int)$item['PageStart'],
            'pageEnd' => $item['PageEnd'] === null ? null : (int)$item['PageEnd'],
            'machineTitle' => (string)$item['MachineTitle'], 'draft' => $draft, 'edited' => $item['DraftJson'] !== null,
            'hints' => $hints, 'flags' => _importStoredList($item['CheckFlags']),
            'leftOut' => array_values(array_filter((array)($machine['leftOut'] ?? []), 'is_string')),
            'doubtful' => $doubtful, 'note' => $item['DecisionNote'], 'decidedBy' => $item['Decider'],
            'decidedAt' => $item['DecidedAt'], 'songId' => $item['SongId']],
        /* `open` = the book check stands: decisions that store words are allowed. */
        'source' => ['sourceId' => (int)$source['Id'], 'title' => (string)$source['Title'],
            'open' => _importLastCheck($db, (int)$source['Id']) === 'checked'],
        'songbook' => _importBookShape($source),
        'switchedOnEarly' => _importSwitchedOnEarly($source),
        'match' => $match,
        'pages' => _importItemPages($db, $item, $source['Kind'] === 'ia', $doubtful !== null),
        'previous' => $before === null ? null : $before['itemId'],
        'next' => $after === null ? null : $after['itemId'],
        'nextWaiting' => $nextWaiting === null ? null : $nextWaiting['itemId'],
        /* `before` and `after` are what the join buttons may offer; `previous` and `next` are for moving about. */
        'before' => _importJoinNeighbour($db, $item, false),
        'after' => _importJoinNeighbour($db, $item, true),
    ]);
}
