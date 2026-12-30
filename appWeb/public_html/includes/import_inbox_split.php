<?php

declare(strict_types=1);

/**
 * iHymns — the book import inbox: splitting one song in two, and joining two (#1766)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the computer sometimes runs two songs together, or cuts one song in two.
 * A person fixes it here. New inbox songs are made, and the old ones are kept,
 * with any editing done to them, marked "replaced".
 *
 * DETAILED: how this works is our reading of the owner's principles (never lose
 * the only good copy; when unsure keep both), not a decision the owner has made.
 *   - Edits are not a reason to refuse: they are carried into the new pieces.
 *   - Machine words never change. Each new piece gets the whole machine text of
 *     what it came from, and `FromItemId` says which item that was.
 *   - A new piece has a DraftJson and a FromItemId, so a later reading of the
 *     book never retires it (importItemsStore()).
 *   - Nothing is accepted: every new piece is `waiting`.
 * Permissions are the caller's job (`import_scanned_books`, D-172).
 *
 * Plan: docs/plans/book-import-inbox-1766.md section 4.7.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_decide.php';

/* The parts of a section that hold one entry for each line. */
const IMPORT_PER_LINE_KEYS  = ['chords', 'notes', 'languages'];
const IMPORT_PIECE_KEY_MAX  = 40;    /* the width of tblImportItems.PieceKey */
const IMPORT_SORT_STEP      = 1000;
const IMPORT_MAX_SECTIONS   = 200;   /* what a draft may hold */
const IMPORT_MAX_ALT_TITLES = 20;

/** ELI5: lines `$from` onwards (or `$length` of them) of a section, with what belongs to each line. */
function _importSliceSection(array $section, int $from, ?int $length): array
{
    $section['lines'] = array_slice(array_values($section['lines']), $from, $length);
    foreach (IMPORT_PER_LINE_KEYS as $key) {
        if (is_array($section[$key] ?? null)) { $section[$key] = array_slice(array_values($section[$key]), $from, $length); }
    }
    return $section;
}

/**
 * ELI5: is this line plainly the heading of a song: all in capitals, and not a
 * "Chorus" heading, a tune or a name? When in doubt it is words.
 *
 * @return array{title:string,printed:?string}|null
 */
function _importPlainHeading(string $line): ?array
{
    $rest = trim($line);
    $printed = null;
    if (preg_match('/^(\d{1,4}[a-z]?)\s*[.)]?\s+(\p{L}.*)$/u', $rest, $m) === 1) { [, $printed, $rest] = $m; }
    if (!_iaRecIsAllCaps($rest) || preg_match('/[,;:]$/u', $rest) === 1 || _importDraftMarker($rest) !== null
        || _importDraftIsTune($rest) || _importDraftIsCredit($rest)) {
        return null;
    }
    return ['title' => $rest, 'printed' => $printed];
}

/**
 * ELI5: the second half of a split. Blank title, number and names, unless its
 * first line is plainly a heading.
 *
 * @param list<array> $sections   its words
 * @param bool        $wholeStart it starts at the start of a section
 * @param int         $lastVerse  the highest verse number left in the first half
 * @return array{draft:array,printed:?string}
 */
function _importSecondPiece(array $sections, string $language, bool $wholeStart, int $lastVerse): array
{
    $sections = array_map(static fn(array $s): array => array_diff_key($s, ['id' => true]), $sections);
    $draft = ['title' => '', 'number' => null, 'language' => $language, 'components' => $sections];
    $first = $sections[0];
    $sectionNumber = $wholeStart && ($first['type'] ?? '') === 'verse' ? (int)($first['number'] ?? 0) : 0;
    /* "12 THE PAPER KITE" was read as verse 12. A verse 1, or the next verse of the first
       half, is a verse and not a song number: its words stay words. */
    if ($sectionNumber === 1 || ($sectionNumber > 1 && $sectionNumber === $lastVerse + 1)) {
        return ['draft' => $draft, 'printed' => null];
    }
    $heading = _importPlainHeading((string)($first['lines'][0] ?? ''));
    if ($heading === null) { return ['draft' => $draft, 'printed' => null]; }

    $printed = $heading['printed'] ?? ($sectionNumber > 1 ? (string)$sectionNumber : null);
    $first = _importSliceSection($first, 1, null);
    if ($sectionNumber > 1) { $first['number'] = 0; }
    $rest = $sections;
    $rest[0] = $first;
    if ($first['lines'] === []) { array_shift($rest); }
    /* A heading with no words under it is left as words. */
    if (importDraftTextKey(['components' => $rest]) === '') { return ['draft' => $draft, 'printed' => null]; }

    $draft['title'] = $heading['title'];
    $draft['number'] = $printed !== null && ctype_digit($printed) && (int)$printed > 0 ? (int)$printed : null;
    $draft['components'] = array_values($rest);
    return ['draft' => $draft, 'printed' => $printed];
}

/**
 * ELI5: move later songs down when there is no room for the new one in book order.
 * SortOrder is not something a person edits, so no Version changes.
 *
 * @return int|null the SortOrder of the song that now comes next, or null at the end
 */
function _importMakeRoom(\mysqli $db, int $sourceId, int $afterSort, int $afterId, int $mustExceed): ?int
{
    $s = $db->prepare("SELECT MIN(`SortOrder`) FROM `tblImportItems` WHERE `SourceId` = ? AND `State` <> 'replaced'
         AND (`SortOrder` > ? OR (`SortOrder` = ? AND `Id` > ?))");
    $s->bind_param('iiii', $sourceId, $afterSort, $afterSort, $afterId);
    $s->execute();
    $next = $s->get_result()->fetch_row()[0];
    $s->close();
    if ($next === null) { return null; }
    if ((int)$next > $mustExceed) { return (int)$next; }
    $step = IMPORT_SORT_STEP;
    $s = $db->prepare('UPDATE `tblImportItems` SET `SortOrder` = `SortOrder` + ?
         WHERE `SourceId` = ? AND (`SortOrder` > ? OR (`SortOrder` = ? AND `Id` > ?))');
    $s->bind_param('iiiii', $step, $sourceId, $afterSort, $afterSort, $afterId);
    $s->execute();
    $s->close();
    return (int)$next + $step;
}

/** ELI5: a name for the new piece that no other piece of that reading has. */
function _importPieceKey(array $from, string $suffix): string
{
    $key = $from['PieceKey'] . $suffix;
    return strlen($key) <= IMPORT_PIECE_KEY_MAX ? $key : 'i' . (int)$from['Id'] . $suffix;
}

/**
 * ELI5: store one new piece made by a person.
 *
 * @param array<string,mixed> $columns the machine's side, and where the piece sits
 */
function _importInsertPiece(\mysqli $db, array $columns, array $draft): int
{
    $title = (string)$draft['title'];
    $titleKey = mb_substr(ihymns_normalize_title($title), 0, IMPORT_TITLE_MAX);
    $number = $draft['number'] === null ? null : (int)$draft['number'];
    $json = json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $s = $db->prepare('INSERT INTO `tblImportItems` (`SourceId`, `RunId`, `PieceKey`, `SortOrder`, `PrintedNumber`, `SongNumber`,
            `PageStart`, `PageEnd`, `MachineTitle`, `MachineFirstLine`, `MachineText`, `MachineJson`, `TitleKey`, `DraftJson`,
            `CheckFlags`, `Confidence`, `FromItemId`, `MetaJson`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CONVERT(? USING utf8mb4), ?, CONVERT(? USING utf8mb4),
            CONVERT(? USING utf8mb4), ?, ?, CONVERT(? USING utf8mb4))');
    $c = $columns;
    $s->bind_param('iisisiiisssssssdis', $c['SourceId'], $c['RunId'], $c['PieceKey'], $c['SortOrder'], $c['PrintedNumber'], $number,
        $c['PageStart'], $c['PageEnd'], $c['MachineTitle'], $c['MachineFirstLine'], $c['MachineText'], $c['MachineJson'], $titleKey,
        $json, $c['CheckFlags'], $c['Confidence'], $c['FromItemId'], $c['MetaJson']);
    $s->execute();
    $id = (int)$db->insert_id;
    $s->close();
    return $id;
}

/** ELI5: run the automatic check on a new piece, now that its neighbours are in place. */
function _importCheckPiece(\mysqli $db, int $id, array $draft): void
{
    $s = $db->prepare('SELECT * FROM `tblImportItems` WHERE `Id` = ?');
    $s->bind_param('i', $id);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    $check = _importRecheck($db, $row, $draft);
    $flags = json_encode($check['flags'], JSON_THROW_ON_ERROR);
    $s = $db->prepare('UPDATE `tblImportItems` SET `CheckResult` = ?, `CheckFlags` = CONVERT(? USING utf8mb4) WHERE `Id` = ?');
    $s->bind_param('ssi', $check['result'], $flags, $id);
    $s->execute();
    $s->close();
}

/** ELI5: the old piece is kept, edits and all, and marked "replaced". */
function _importRetire(\mysqli $db, array $item, string $action, int $userId): void
{
    $id = (int)$item['Id'];
    $s = $db->prepare("UPDATE `tblImportItems` SET `State` = 'replaced', `DecidedBy` = ?, `DecidedAt` = UTC_TIMESTAMP(),
            `Version` = `Version` + 1 WHERE `Id` = ?");
    $s->bind_param('ii', $userId, $id);
    $s->execute();
    $s->close();
    _importEvent($db, $item, $action, 'replaced', $userId, null, null, $item['DraftJson']);
}

/**
 * ELI5: cut one inbox song into two, just before the line the person picked.
 *
 * `$section` and `$line` count from 0 in the song as the person sees it (their
 * edited copy if there is one); `$version` makes sure it is still that song.
 */
function importItemSplit(\mysqli $db, int $itemId, int $version, int $section, int $line, int $userId): array
{
    $answer = _importOnItem($db, $itemId, static function (array $item) use ($db, $itemId, $version, $section, $line, $userId): array {
        if (($no = _importRefuseUnless($item, $version, IMPORT_ITEM_STATES_OPEN)) !== null) { return $no; }
        $sourceId = (int)$item['SourceId'];
        if (!importSourceIsOpen($db, $sourceId)) {
            return importRefusal(409, 'not_checked', 'Nothing can be stored until the book has been checked.');
        }
        $draft = _importItemDraft($item);
        $sections = array_values((array)($draft['components'] ?? []));
        $bad = importRefusal(422, 'bad_split', 'Choose a line with words before it and after it.');
        if ($section < 0 || $line < 0 || !isset($sections[$section]['lines']) || $line >= count($sections[$section]['lines'])) { return $bad; }

        $head = array_slice($sections, 0, $section);
        $tail = array_slice($sections, $section + 1);
        if ($line > 0) {
            $head[] = _importSliceSection($sections[$section], 0, $line);
            /* The id stays with the first half only. */
            array_unshift($tail, array_diff_key(_importSliceSection($sections[$section], $line, null), ['id' => true]));
        } else {
            array_unshift($tail, $sections[$section]);
        }
        if (importDraftTextKey(['components' => $head]) === '' || importDraftTextKey(['components' => $tail]) === '') { return $bad; }

        $first = ['components' => $head] + $draft + ['title' => '', 'number' => null];
        $lastVerse = 0;
        foreach ($head as $s) {
            if (($s['type'] ?? '') === 'verse') { $lastVerse = max($lastVerse, (int)($s['number'] ?? 0)); }
        }
        $second = _importSecondPiece($tail, (string)($draft['language'] ?? 'und'), $line === 0, $lastVerse);

        $sort = (int)$item['SortOrder'];
        $next = _importMakeRoom($db, $sourceId, $sort, $itemId, $sort + 1);
        $secondSort = $next === null ? $sort + intdiv(IMPORT_SORT_STEP, 2) : $sort + intdiv($next - $sort, 2);

        $common = ['SourceId' => $sourceId, 'RunId' => (int)$item['RunId'], 'PageStart' => $item['PageStart'], 'PageEnd' => $item['PageEnd'],
            'MachineText' => $item['MachineText'], 'MachineJson' => $item['MachineJson'], 'CheckFlags' => null,
            'Confidence' => $item['Confidence'], 'FromItemId' => $itemId, 'MetaJson' => null];
        $firstId = _importInsertPiece($db, $common + ['PieceKey' => _importPieceKey($item, '/1'), 'SortOrder' => $sort,
            'PrintedNumber' => $item['PrintedNumber'], 'MachineTitle' => $item['MachineTitle'],
            'MachineFirstLine' => $item['MachineFirstLine']], $first);
        $secondId = _importInsertPiece($db, $common + ['PieceKey' => _importPieceKey($item, '/2'), 'SortOrder' => $secondSort,
            'PrintedNumber' => $second['printed'], 'MachineTitle' => $second['draft']['title'],
            'MachineFirstLine' => mb_substr((string)($second['draft']['components'][0]['lines'][0] ?? ''), 0, 500)], $second['draft']);
        _importRetire($db, $item, 'split', $userId);
        _importCheckPiece($db, $firstId, $first);
        _importCheckPiece($db, $secondId, $second['draft']);
        return importAnswer(200, ['itemId' => $itemId, 'newItemIds' => [$firstId, $secondId]]);
    });
    return _importLogDecision('split', $itemId, $userId, $answer, ['newItemIds' => $answer['body']['newItemIds'] ?? []]);
}

/**
 * ELI5: two songs' edited copies made into one. The earlier one's title and
 * number win; nothing the later one had is dropped without being listed.
 *
 * @param bool $machineTitle the later title is still what the computer read
 * @return array{draft:array,leftOut:list<string>,numberDiffers:bool}
 */
function _importJoinDrafts(array $early, array $late, bool $machineTitle): array
{
    $leftOut = [];
    $earlyTitle = trim((string)($early['title'] ?? ''));
    $lateTitle = trim((string)($late['title'] ?? ''));
    $sections = array_map(static fn(array $s): array => array_diff_key($s, ['id' => true]), array_values((array)($late['components'] ?? [])));

    /* Is the later "title" really a line of the song? */
    $key = ihymns_normalize_title($lateTitle);
    if ($key !== '' && $key !== ihymns_normalize_title($earlyTitle)) {
        $inWords = false;
        foreach ($sections as $s) {
            foreach ($s['lines'] as $l) {
                $inWords = $inWords || str_starts_with(ihymns_normalize_title((string)$l) . ' ', $key . ' ');
            }
        }
        if (!$inWords && $machineTitle && _importDraftIsSung($lateTitle)) {
            /* A line the computer took for a title: back into the words. */
            if ($sections === []) { $sections[] = ['type' => 'verse', 'number' => 0, 'lines' => []]; }
            array_unshift($sections[0]['lines'], $lateTitle);
            foreach (IMPORT_PER_LINE_KEYS as $k) {
                if (is_array($sections[0][$k] ?? null)) { array_unshift($sections[0][$k], null); }
            }
        } elseif (!$inWords && $earlyTitle !== '') {
            $leftOut[] = $lateTitle;
        }
    }

    $language = (string)($early['language'] ?? 'und');
    $lateLanguage = (string)($late['language'] ?? 'und');
    if ($language === 'und') {
        $language = $lateLanguage;
    } elseif ($lateLanguage !== 'und' && $lateLanguage !== $language) {
        $sections = array_map(static fn(array $s): array => $s + ['language' => $lateLanguage], $sections);
    }

    $earlyNumber = $early['number'] ?? null;
    $lateNumber = $late['number'] ?? null;
    $draft = [
        'title'      => $earlyTitle !== '' ? $earlyTitle : $lateTitle,
        'number'     => $earlyNumber ?? $lateNumber,
        'language'   => $language,
        'components' => array_merge(array_values((array)($early['components'] ?? [])), $sections),
    ];

    foreach (IMPORT_DRAFT_CREDIT_ROLES as $role) {
        $names = [];
        foreach (array_merge((array)($early['credits'][$role] ?? []), (array)($late['credits'][$role] ?? [])) as $c) {
            $name = (string)($c['name'] ?? '');
            $names[$name] = ['name' => $name, 'confirmed' => ($c['confirmed'] ?? false) === true || ($names[$name]['confirmed'] ?? false)];
        }
        if ($names !== []) { $draft['credits'][$role] = array_values($names); }
    }
    $tune = $early['tune'] ?? $late['tune'] ?? null;
    if ($tune !== null) { $draft['tune'] = $tune; }
    if (isset($early['tune'], $late['tune']) && $early['tune']['name'] !== $late['tune']['name']) { $leftOut[] = (string)$late['tune']['name']; }
    $alts = array_values(array_unique(array_merge((array)($early['altTitles'] ?? []), (array)($late['altTitles'] ?? []))));
    if ($alts !== []) { $draft['altTitles'] = $alts; }

    return ['draft' => $draft, 'leftOut' => $leftOut, 'numberDiffers' => $earlyNumber !== null && $lateNumber !== null && (int)$earlyNumber !== (int)$lateNumber];
}

/**
 * ELI5: the machine's side of a joined piece: both pieces' words, unchanged.
 *
 * @return array{text:string,json:string}
 */
function _importJoinMachine(array $early, array $late, array $leftOut): array
{
    $a = json_decode((string)$early['MachineJson'], true) ?: [];
    $b = json_decode((string)$late['MachineJson'], true) ?: [];
    /* The two halves of an earlier split hold the same words: once is enough. */
    $same = $early['MachineText'] === $late['MachineText'] && $early['MachineJson'] === $late['MachineJson'];
    if ($same) { $b = []; }
    $list = static fn(string $k): array => array_merge((array)($a[$k] ?? []), (array)($b[$k] ?? []));
    $out = [
        'sections' => $list('sections'),
        'hints'    => ['writers' => array_merge($a['hints']['writers'] ?? [], $b['hints']['writers'] ?? []),
                       'tunes'   => array_merge($a['hints']['tunes'] ?? [], $b['hints']['tunes'] ?? [])],
        'flags'    => array_values(array_unique($list('flags'))),
        'doubtful' => !isset($a['doubtful']) && !isset($b['doubtful']) ? null : $list('doubtful'),
        'leftOut'  => array_merge($list('leftOut'), $leftOut),
    ];
    if ($leftOut !== []) { $out['flags'] = array_values(array_unique([...$out['flags'], 'left_out'])); }
    return [
        'text' => $same ? (string)$early['MachineText'] : $early['MachineText'] . "\n" . $late['MachineText'],
        'json' => json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ];
}

/**
 * ELI5: make one inbox song out of two that sit next to each other in the book.
 * The two ids may be given either way round.
 */
function importItemJoin(\mysqli $db, int $itemId, int $version, int $otherId, int $otherVersion, int $userId): array
{
    $notNext = importRefusal(422, 'not_neighbours', 'Only two songs next to each other in the same book can be joined.');
    $answer = _importOnItem($db, $itemId, static function (array $item) use ($db, $itemId, $version, $otherId, $otherVersion, $userId, $notNext): array {
        $s = $db->prepare('SELECT * FROM `tblImportItems` WHERE `Id` = ? FOR UPDATE');
        $s->bind_param('i', $otherId);
        $s->execute();
        $other = $s->get_result()->fetch_assoc();
        $s->close();
        $sourceId = (int)$item['SourceId'];
        if (!$other || $otherId === $itemId || (int)$other['SourceId'] !== $sourceId) { return $notNext; }
        foreach ([[$item, $version], [$other, $otherVersion]] as [$row, $seen]) {
            if (($no = _importRefuseUnless($row, $seen, IMPORT_ITEM_STATES_OPEN)) !== null) {
                $no['body']['itemId'] = (int)$row['Id'];
                return $no;
            }
        }
        if (!importSourceIsOpen($db, $sourceId)) {
            return importRefusal(409, 'not_checked', 'Nothing can be stored until the book has been checked.');
        }
        $s = $db->prepare("SELECT `Id` FROM `tblImportItems` WHERE `SourceId` = ? AND `State` <> 'replaced' ORDER BY `SortOrder`, `Id` FOR UPDATE");
        $s->bind_param('i', $sourceId);
        $s->execute();
        $order = array_map('intval', array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'Id'));
        $s->close();
        $at = array_search($itemId, $order, true);
        $otherAt = array_search($otherId, $order, true);
        if ($at === false || $otherAt === false || abs($at - $otherAt) !== 1) { return $notNext; }
        [$early, $late] = $at < $otherAt ? [$item, $other] : [$other, $item];

        $lateDraft = _importItemDraft($late);
        $joined = _importJoinDrafts(_importItemDraft($early), $lateDraft, ($lateDraft['title'] ?? '') === $late['MachineTitle']);
        $draft = $joined['draft'];
        if (count($draft['components']) > IMPORT_MAX_SECTIONS || count($draft['altTitles'] ?? []) > IMPORT_MAX_ALT_TITLES) {
            return importRefusal(422, 'too_big', 'Together these two have too many sections or other titles for one song.');
        }
        $machine = _importJoinMachine($early, $late, $joined['leftOut']);

        $sort = (int)$early['SortOrder'];
        _importMakeRoom($db, $sourceId, (int)$late['SortOrder'], (int)$late['Id'], $sort);
        $pages = array_filter([$early['PageStart'], $early['PageEnd'], $late['PageStart'], $late['PageEnd']], static fn($p): bool => $p !== null);
        $newId = _importInsertPiece($db, [
            'SourceId' => $sourceId, 'RunId' => (int)$early['RunId'], 'PieceKey' => _importPieceKey($early, '+'), 'SortOrder' => $sort,
            'PrintedNumber' => $early['PrintedNumber'] ?? $late['PrintedNumber'],
            'PageStart' => $pages === [] ? null : (int)min($pages), 'PageEnd' => $pages === [] ? null : (int)max($pages),
            'MachineTitle' => $early['MachineTitle'] !== '' ? $early['MachineTitle'] : $late['MachineTitle'],
            'MachineFirstLine' => $early['MachineFirstLine'] !== '' ? $early['MachineFirstLine'] : $late['MachineFirstLine'],
            'MachineText' => $machine['text'], 'MachineJson' => $machine['json'],
            'CheckFlags' => $joined['numberDiffers'] ? '["number_differs"]' : null,
            'Confidence' => $early['Confidence'], 'FromItemId' => (int)$early['Id'],
            'MetaJson' => json_encode(['joinedFrom' => [(int)$early['Id'], (int)$late['Id']]], JSON_THROW_ON_ERROR),
        ], $draft);
        _importRetire($db, $early, 'joined', $userId);
        _importRetire($db, $late, 'joined', $userId);
        _importCheckPiece($db, $newId, $draft);
        return importAnswer(200, ['itemId' => $newId, 'joinedFrom' => [(int)$early['Id'], (int)$late['Id']]]);
    });
    return _importLogDecision('join', $itemId, $userId, $answer,
        ['otherItemId' => $otherId, 'newItemId' => $answer['body']['itemId'] ?? null]);
}
