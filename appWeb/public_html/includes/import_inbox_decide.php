<?php

declare(strict_types=1);

/**
 * iHymns — the book import inbox: what a person decides about a song (#1766 step 3f)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the only way a song leaves the inbox. A person accepts it as a new
 * song, turns it down, puts it aside, says we have it already, or changes their
 * mind. Nothing is ever accepted by itself.
 *
 * DETAILED: every function takes the item, the `Version` the person was looking
 * at and their user id, and writes one event row and one activity-log line (ids
 * only, never words). Rows are held in one order everywhere: source, songbook,
 * item, then songs. Permissions are the caller's job (`import_scanned_books`,
 * D-172). Split and join are in import_inbox_split.php; corrections to existing
 * songs are not built yet.
 *
 * Plan: docs/plans/book-import-inbox-1766.md section 4.7.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_draft.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_create.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_alt_titles.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';  /* songVisibleSql() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ia_client.php';        /* iaMayShowSaved() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'songbook_count.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'media_language.php';

/* A decision can still be made about an item in one of these states. */
const IMPORT_ITEM_STATES_OPEN       = ['waiting', 'set_aside'];
const IMPORT_ITEM_STATES_REOPENABLE = ['set_aside', 'rejected', 'already_there'];
const IMPORT_NOTE_MAX               = 2000;
/* The widths of the columns these end up in: tblSongs.Title, the six credit tables' Name, tblTunes.Name. */
const IMPORT_TITLE_MAX              = 500;
const IMPORT_CREDIT_NAME_MAX        = 255;
const IMPORT_TUNE_NAME_MAX          = 120;

/**
 * Run one decision: all or nothing, with the source, its songbook and the item held.
 *
 * @param callable(array $item, ?string $abbr):array $work
 * @return array{status:int, body:array<string,mixed>}
 */
function _importOnItem(\mysqli $db, int $itemId, callable $work): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    $noItem = importRefusal(404, 'no_item', 'That song is not in the inbox.');
    /* An item never moves to another source, so this may be read before holding anything. */
    $s = $db->prepare('SELECT `SourceId` FROM `tblImportItems` WHERE `Id` = ?');
    $s->bind_param('i', $itemId);
    $s->execute();
    $row = $s->get_result()->fetch_row();
    $s->close();
    if ($row === null) { return $noItem; }
    $sourceId = (int)$row[0];

    return importTransaction($db, static function () use ($db, $itemId, $sourceId, $work, $noItem): array {
        $source = importSourceLock($db, $sourceId);
        if ($source === null) { return $noItem; }
        $abbr = null;
        if ($source['TargetSongbookId'] !== null) {
            $bookId = (int)$source['TargetSongbookId'];
            /* @disabled-visible: staff import (#1766) — a hidden book is the normal target of a new import. */
            $s = $db->prepare('SELECT `Abbreviation` FROM `tblSongbooks` WHERE `Id` = ? FOR UPDATE');
            $s->bind_param('i', $bookId);
            $s->execute();
            $book = $s->get_result()->fetch_row();
            $s->close();
            $abbr = $book === null ? null : (string)$book[0];
        }
        $s = $db->prepare('SELECT * FROM `tblImportItems` WHERE `Id` = ? FOR UPDATE');
        $s->bind_param('i', $itemId);
        $s->execute();
        $item = $s->get_result()->fetch_assoc();
        $s->close();
        return $item ? $work($item, $abbr) : $noItem;
    });
}

/** ELI5: may this item still be decided, and is it the one the person was looking at? Null means yes. */
function _importRefuseUnless(array $item, int $version, array $states): ?array
{
    if (!in_array($item['State'], $states, true)) {
        return importRefusal(409, 'already_decided', 'That song has already been dealt with.', ['state' => $item['State']]);
    }
    if ((int)$item['Version'] !== $version) {
        return importRefusal(409, 'changed_elsewhere', 'Someone else changed this song. Look at it again.', ['version' => (int)$item['Version']]);
    }
    return null;
}

function _importEvent(\mysqli $db, array $item, string $action, string $toState, ?int $userId, ?string $note = null,
    ?string $songId = null, ?string $beforeJson = null): void
{
    $id = (int)$item['Id'];
    $from = (string)$item['State'];
    $s = $db->prepare('INSERT INTO `tblImportItemEvents` (`ItemId`, `Action`, `FromState`, `ToState`, `BeforeJson`, `SongIdText`, `Note`, `MadeBy`, `MadeAt`)
        VALUES (?, ?, ?, ?, CONVERT(? USING utf8mb4), ?, ?, ?, UTC_TIMESTAMP())');
    $s->bind_param('issssssi', $id, $action, $from, $toState, $beforeJson, $songId, $note, $userId);
    $s->execute();
    $s->close();
}

/** One activity-log line, after the work is saved. Ids only, never words. */
function _importLogDecision(string $action, int $itemId, int $userId, array $answer, array $details = []): array
{
    if ($answer['status'] === 200) {
        logActivity('import.item.' . $action, 'import_item', (string)$itemId, $details, 'success', $userId);
    }
    return $answer;
}

/** ELI5: the song as it stands: the person's edited copy, or else what the machine read. */
function _importItemDraft(array $item): array
{
    if ($item['DraftJson'] !== null) { return json_decode((string)$item['DraftJson'], true) ?: []; }
    $machine = json_decode((string)$item['MachineJson'], true) ?: [];
    return [
        'title'      => (string)$item['MachineTitle'],
        'number'     => $item['SongNumber'] === null ? null : (int)$item['SongNumber'],
        'language'   => 'und',
        'components' => $machine['sections'] ?? [],
    ];
}

/**
 * ELI5: keep only the parts of an edited song we know about. Null when it cannot be read.
 *
 * @return array<string,mixed>|null
 */
function _importCleanDraft(array $draft): ?array
{
    $text = static fn($v): bool => is_string($v) && mb_check_encoding($v, 'UTF-8');
    $title = $draft['title'] ?? '';
    $language = $draft['language'] ?? 'und';
    $sections = $draft['components'] ?? [];
    if (!$text($title) || !$text($language) || !is_array($sections) || count($sections) > 200) { return null; }
    $language = mediaLanguageTagForStorage(trim($language) === '' ? 'und' : $language);
    if ($language === false) { return null; }
    $components = [];
    foreach ($sections as $section) {
        if (!is_array($section) || !is_array($section['lines'] ?? null) || !$text($section['type'] ?? null)) { return null; }
        if (count(array_filter($section['lines'], $text)) !== count($section['lines'])) { return null; }
        $section['lines'] = array_values($section['lines']);
        $components[] = array_intersect_key($section, array_flip(IMPORT_DRAFT_SECTION_KEYS));
    }
    $name = static fn($c): ?array => is_array($c) && $text($c['name'] ?? null) && trim($c['name']) !== ''
        ? ['name' => trim($c['name']), 'confirmed' => ($c['confirmed'] ?? false) === true] : null;
    $clean = ['title' => trim($title), 'number' => $draft['number'] ?? null, 'language' => $language ?? 'und', 'components' => $components];
    foreach (IMPORT_DRAFT_CREDIT_ROLES as $role) {
        $list = array_values(array_filter(array_map($name, (array)($draft['credits'][$role] ?? []))));
        if ($list !== []) { $clean['credits'][$role] = $list; }
    }
    $tune = $name($draft['tune'] ?? null);
    if ($tune !== null) { $clean['tune'] = $tune; }
    $alts = $draft['altTitles'] ?? [];
    if (!is_array($alts) || count(array_filter($alts, static fn($a): bool => $text($a) && mb_strlen($a) <= 255)) !== count($alts)) { return null; }
    if ($alts !== []) { $clean['altTitles'] = array_values($alts); }
    return $clean;
}

/** ELI5: is anything too long to be saved whole? Refused here, never cut short. */
function _importTooLong(array $draft): ?array
{
    if (mb_strlen((string)($draft['title'] ?? '')) > IMPORT_TITLE_MAX) {
        return importRefusal(422, 'title_too_long', 'The title is longer than ' . IMPORT_TITLE_MAX . ' characters.');
    }
    foreach ((array)($draft['credits'] ?? []) as $list) {
        foreach ((array)$list as $credit) {
            if (mb_strlen((string)($credit['name'] ?? '')) > IMPORT_CREDIT_NAME_MAX) {
                return importRefusal(422, 'name_too_long', 'A name is longer than ' . IMPORT_CREDIT_NAME_MAX . ' characters.');
            }
        }
    }
    if (mb_strlen((string)($draft['tune']['name'] ?? '')) > IMPORT_TUNE_NAME_MAX) {
        return importRefusal(422, 'name_too_long', 'The tune name is longer than ' . IMPORT_TUNE_NAME_MAX . ' characters.');
    }
    return null;
}

/**
 * The automatic check, run again on the song as it stands. It only raises flags.
 *
 * @return array{result:string,flags:list<string>}
 */
function _importRecheck(\mysqli $db, array $item, array $draft): array
{
    $sourceId = (int)$item['SourceId'];
    $s = $db->prepare("SELECT `Id`, `SongNumber`, `TitleKey`, `MachineTitle`, `MachineJson`, `DraftJson` FROM `tblImportItems`
         WHERE `SourceId` = ? AND `State` NOT IN ('replaced', 'rejected') ORDER BY `SortOrder`, `Id`");
    $s->bind_param('i', $sourceId);
    $s->execute();
    $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();
    $numberOf = static fn(?array $r): ?array => $r === null ? null : ['number' => $r['SongNumber'] === null ? null : (int)$r['SongNumber']];
    $at = array_search((int)$item['Id'], array_map('intval', array_column($rows, 'Id')), true);
    $others = [];
    foreach ($rows as $i => $r) {
        if ($i === $at) { continue; }
        $others[] = $numberOf($r) + ['titleKey' => (string)$r['TitleKey'], 'textKey' => importDraftTextKey(_importItemDraft($r))];
    }
    $machine = json_decode((string)$item['MachineJson'], true) ?: [];
    $stored = json_decode((string)($item['CheckFlags'] ?? ''), true) ?: [];
    return importItemCheck($draft + [
        'printedNumber' => $item['PrintedNumber'],
        'doubtful'      => $machine['doubtful'] ?? null,
        'flags'         => array_merge($machine['flags'] ?? [], array_intersect($stored, ['not_read_again', 'number_differs', 'sections_unsure'])),
    ], [
        'previous' => $at === false ? null : $numberOf($rows[$at - 1] ?? null),
        'next'     => $at === false ? null : $numberOf($rows[$at + 1] ?? null),
        'others'   => $others,
    ], $item['MatchSongId'] === null ? null : ['songId' => $item['MatchSongId'], 'flags' => array_intersect($stored, IMPORT_MATCH_FLAGS)]);
}

/** ELI5: save a person's edited copy. The machine's words are never touched. */
function importItemEdit(\mysqli $db, int $itemId, int $version, array $draft, int $userId): array
{
    $bad = importRefusal(422, 'bad_draft', 'The edited song could not be read.');
    $clean = _importCleanDraft($draft);
    if ($clean === null) { return $bad; }
    if (($no = _importTooLong($clean)) !== null) { return $no; }
    /* The number and other titles are judged by the same rules as a new song. */
    $checked = importDraftNormalise($clean, 'X');
    if (!$checked['ok']) { return importRefusal((int)$checked['status'], (string)$checked['reason'], (string)$checked['error']); }
    $clean['number'] = $checked['number'];
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE);
    if ($json === false) { return $bad; }

    $answer = _importOnItem($db, $itemId, static function (array $item) use ($db, $version, $userId, $clean, $json): array {
        if (($no = _importRefuseUnless($item, $version, IMPORT_ITEM_STATES_OPEN)) !== null) { return $no; }
        if (!importSourceIsOpen($db, (int)$item['SourceId'])) {
            return importRefusal(409, 'not_checked', 'Nothing can be stored until the book has been checked.');
        }
        $titleKey = mb_substr(ihymns_normalize_title($clean['title']), 0, 500);
        $number = $clean['number'];
        $check = _importRecheck($db, ['TitleKey' => $titleKey] + $item, $clean);
        $flags = json_encode($check['flags'], JSON_THROW_ON_ERROR);
        $id = (int)$item['Id'];
        $s = $db->prepare('UPDATE `tblImportItems` SET `DraftJson` = CONVERT(? USING utf8mb4), `TitleKey` = ?, `SongNumber` = ?,
                `CheckResult` = ?, `CheckFlags` = CONVERT(? USING utf8mb4), `Version` = `Version` + 1 WHERE `Id` = ?');
        $s->bind_param('ssissi', $json, $titleKey, $number, $check['result'], $flags, $id);
        $s->execute();
        $s->close();
        _importEvent($db, $item, 'edited', (string)$item['State'], $userId, null, null, $item['DraftJson']);
        return importAnswer(200, ['itemId' => $id, 'version' => $version + 1, 'check' => $check]);
    });
    return _importLogDecision('edit', $itemId, $userId, $answer);
}

/**
 * ELI5: make this a new song. The song, its history copy and the inbox item are
 * saved together, or nothing is.
 *
 * @param bool $confirmDifferent the person says a song with the same title in that book is a different one
 */
function importItemAccept(\mysqli $db, int $itemId, int $version, int $userId, bool $confirmDifferent = false): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    /* An Archive book is asked about again. It uses the network, so before anything is held (D-166). */
    $s = $db->prepare("SELECT s.`SourceKey` FROM `tblImportItems` i JOIN `tblImportSources` s ON s.`Id` = i.`SourceId`
         WHERE i.`Id` = ? AND s.`Kind` = 'ia' AND i.`State` <> 'accepted'");
    $s->bind_param('i', $itemId);
    $s->execute();
    $ia = $s->get_result()->fetch_row();
    $s->close();
    if ($ia !== null && ($refusal = iaMayShowSaved($db, (string)$ia[0])) !== null) {
        return importRefusal(409, 'source_closed', $refusal);
    }

    $answer = _importOnItem($db, $itemId, static function (array $item, ?string $abbr) use ($db, $version, $userId, $confirmDifferent): array {
        $id = (int)$item['Id'];
        if ($item['State'] === 'accepted') {
            return importAnswer(200, ['itemId' => $id, 'songId' => $item['SongId'], 'alreadyAccepted' => true]);
        }
        if (($no = _importRefuseUnless($item, $version, IMPORT_ITEM_STATES_OPEN)) !== null) { return $no; }
        if (!importSourceIsOpen($db, (int)$item['SourceId'])) {
            return importRefusal(409, 'not_checked', 'Nothing can be accepted until the book has been checked.');
        }
        if ($abbr === null) { return importRefusal(409, 'no_songbook', 'Choose the songbook first.'); }
        $draft = _importItemDraft($item);
        /* Checked here: songDraftNormalise() would call a blank title "New Song". */
        if (trim((string)($draft['title'] ?? '')) === '') { return importRefusal(422, 'no_title', 'Give the song a title first.'); }
        if (importDraftTextKey($draft) === '') { return importRefusal(422, 'no_words', 'The song has no words.'); }

        $check = null;
        if ($item['CheckResult'] === 'not_checked') { $check = _importRecheck($db, $item, $draft); }

        $title = ihymns_normalize_title((string)$draft['title']);
        if (!$confirmDifferent && $title !== '') {
            /* @deleted-visible: a hidden (soft-deleted) song with this title still counts (plan 4.7).
               @disabled-visible: staff import; the book is usually still hidden. */
            $s = $db->prepare('SELECT `SongId`, `Title` FROM `tblSongs` WHERE `SongbookAbbr` = ? ORDER BY `SongId`');
            $s->bind_param('s', $abbr);
            $s->execute();
            $songs = $s->get_result();
            while ($song = $songs->fetch_assoc()) {
                if (ihymns_normalize_title((string)$song['Title']) === $title) {
                    $s->close();
                    return importRefusal(409, 'same_title', 'That songbook already has a song with this title.', ['existingSongId' => $song['SongId']]);
                }
            }
            $s->close();
        }

        $new = importDraftNormalise($draft, $abbr);
        if (!$new['ok']) { return importRefusal((int)$new['status'], (string)$new['reason'], (string)$new['error']); }
        /* The editor's save would answer this the same way; without it this would be a server error. */
        if ($new['altTitles'] !== [] && !songAltTitlesTableExists($db)) {
            return importRefusal(409, 'not_migrated', 'This site needs a database update before other titles can be saved.');
        }
        /* A new song has no earlier sections to point back to. */
        $new['snapshot']['components'] = array_map(static fn(array $c): array => array_diff_key($c, ['id' => true]),
            $new['snapshot']['components'] ?? []);
        $made = songCreateFromDraft($db, $new, $userId, ['strictRevision' => true, 'numberedId' => true]);
        if (!$made['ok']) {
            return importRefusal((int)$made['status'], (string)$made['reason'], (string)$made['error'],
                array_intersect_key($made, ['existingSongId' => true]));
        }
        $songId = (string)$made['songId'];

        if ($check !== null) {
            $flags = json_encode($check['flags'], JSON_THROW_ON_ERROR);
            $s = $db->prepare('UPDATE `tblImportItems` SET `CheckResult` = ?, `CheckFlags` = CONVERT(? USING utf8mb4) WHERE `Id` = ?');
            $s->bind_param('ssi', $check['result'], $flags, $id);
            $s->execute();
            $s->close();
        }
        $s = $db->prepare("UPDATE `tblImportItems` SET `State` = 'accepted', `SongId` = ?, `DecidedBy` = ?, `DecidedAt` = UTC_TIMESTAMP(),
                `Version` = `Version` + 1 WHERE `Id` = ?");
        $s->bind_param('sii', $songId, $userId, $id);
        $s->execute();
        $s->close();
        _importEvent($db, $item, 'accepted', 'accepted', $userId, null, $songId);
        return importAnswer(200, ['itemId' => $id, 'songId' => $songId, 'alreadyAccepted' => false, 'songbook' => $abbr]);
    });

    if ($answer['status'] !== 200 || $answer['body']['alreadyAccepted']) { return $answer; }
    songCreateAfterCommit($db, (string)$answer['body']['songId']);   /* #1862 — the public-domain year hint */
    /* Saved already: a failed recount puts itself right later and must not undo anything. */
    try { songbookRecomputeSongCount($db, (string)$answer['body']['songbook']); }
    catch (\Throwable $e) { error_log('[import inbox] song count: ' . $e->getMessage()); }
    return _importLogDecision('accept', $itemId, $userId, $answer, ['songId' => $answer['body']['songId']]);
}

/** The shared part of the decisions that write no words: change the state and record it. */
function _importMove(\mysqli $db, int $itemId, int $version, array $from, string $to, string $action, int $userId,
    ?string $note, ?string $songId = null): array
{
    return _importOnItem($db, $itemId, static function (array $item, ?string $abbr) use ($db, $version, $from, $to, $action, $userId, $note, $songId): array {
        /* A sent correction is answered in the review queue, not here. */
        if ($to === 'waiting' && $item['State'] === 'correction_sent') {
            return importRefusal(409, 'answer_in_queue', 'This correction is waiting in the review list. Answer it there first.');
        }
        if (($no = _importRefuseUnless($item, $version, $from)) !== null) { return $no; }
        if ($songId !== null) {
            if ($abbr === null) { return importRefusal(409, 'no_songbook', 'Choose the songbook first.'); }
            /* @disabled-visible: staff import; the book is usually still hidden.
               @pd-scope-exempt: staff import (import_scanned_books), never shown to readers. */
            $s = $db->prepare('SELECT `SongId` FROM `tblSongs` s WHERE s.`SongId` = ? AND s.`SongbookAbbr` = ? AND ' . songVisibleSql($db, 's') . ' FOR UPDATE');
            $s->bind_param('ss', $songId, $abbr);
            $s->execute();
            $found = $s->get_result()->fetch_row();
            $s->close();
            if ($found === null) { return importRefusal(422, 'no_song', 'That song is not in this songbook.'); }
        }
        $id = (int)$item['Id'];
        /* The song a person names ("already there") goes in SongId, so `MatchSongId` stays the
           machine's own match and reopening gives that back. None of the states moved from here
           has a SongId of its own, so every other move writes blank. */
        $by = $to === 'waiting' ? null : $userId;
        $why = $to === 'waiting' ? null : $note;
        $s = $db->prepare('UPDATE `tblImportItems` SET `State` = ?, `SongId` = ?, `DecidedBy` = ?, `DecidedAt` = IF(? IS NULL, NULL, UTC_TIMESTAMP()),
                `DecisionNote` = ?, `Version` = `Version` + 1 WHERE `Id` = ?');
        $s->bind_param('ssiisi', $to, $songId, $by, $by, $why, $id);
        $s->execute();
        $s->close();
        _importEvent($db, $item, $action, $to, $userId, $note, $songId);
        return importAnswer(200, ['itemId' => $id, 'state' => $to, 'version' => $version + 1]);
    });
}

function _importNote(?string $note): ?string
{
    $note = trim((string)$note);
    return $note === '' ? null : mb_substr(mb_scrub($note, 'UTF-8'), 0, IMPORT_NOTE_MAX);
}

/** ELI5: "this one should not be imported". A reason is needed. */
function importItemReject(\mysqli $db, int $itemId, int $version, string $note, int $userId): array
{
    $note = _importNote($note);
    if ($note === null) { return importRefusal(422, 'note_required', 'Say why this song is turned down.'); }
    return _importLogDecision('reject', $itemId, $userId,
        _importMove($db, $itemId, $version, IMPORT_ITEM_STATES_OPEN, 'rejected', 'rejected', $userId, $note));
}

/** ELI5: "not now". The song stays in the inbox and out of the book. */
function importItemSetAside(\mysqli $db, int $itemId, int $version, int $userId, ?string $note = null): array
{
    return _importLogDecision('set_aside', $itemId, $userId,
        _importMove($db, $itemId, $version, ['waiting'], 'set_aside', 'set_aside', $userId, _importNote($note)));
}

/** ELI5: "we have this one". The existing song is not changed. */
function importItemAlreadyThere(\mysqli $db, int $itemId, int $version, string $songId, int $userId): array
{
    return _importLogDecision('already_there', $itemId, $userId,
        _importMove($db, $itemId, $version, IMPORT_ITEM_STATES_OPEN, 'already_there', 'already_there', $userId, null, $songId),
        ['songId' => $songId]);
}

/** ELI5: take back "set aside", "turned down" or "already there". */
function importItemReopen(\mysqli $db, int $itemId, int $version, int $userId): array
{
    return _importLogDecision('reopen', $itemId, $userId,
        _importMove($db, $itemId, $version, IMPORT_ITEM_STATES_REOPENABLE, 'waiting', 'reopened', $userId, null));
}
