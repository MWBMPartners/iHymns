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
 * D-172). Split and join are in import_inbox_split.php. A correction to a song
 * we already have is only SENT here; it changes nothing until it is approved in
 * the review list (lyrics_review_queue.php).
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
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_editor_core.php';  /* ed2_currentComponents() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_sync.php';  /* lyricLinesCarrySectionExtras() */

/* A decision can still be made about an item in one of these states. */
const IMPORT_ITEM_STATES_OPEN       = ['waiting', 'set_aside'];
const IMPORT_ITEM_STATES_REOPENABLE = ['set_aside', 'rejected', 'already_there'];
const IMPORT_NOTE_MAX               = 2000;
/* The widths of the columns these end up in: tblSongs.Title, the six credit tables' Name, tblTunes.Name. */
const IMPORT_TITLE_MAX              = 500;
const IMPORT_CREDIT_NAME_MAX        = 255;
const IMPORT_TUNE_NAME_MAX          = 120;
/* How a proposed correction is kept in tblLyricsSourceDocuments, and its version's `Source` in tblLyrics
   (one per inbox item, so it never clashes with the song's own version). */
const IMPORT_CORRECTION_FORMAT      = 'import-draft-json';
const IMPORT_CORRECTION_SOURCE      = 'scan-import:';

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
        $switchedOnEarly = false;
        if ($source['TargetSongbookId'] !== null) {
            $bookId = (int)$source['TargetSongbookId'];
            $hidden = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'tblSongbooks' AND COLUMN_NAME = 'IsDisabled'")->fetch_row() !== null ? '`IsDisabled`' : '1';
            /* @disabled-visible: staff import (#1766) — a hidden book is the normal target of a new import. */
            $s = $db->prepare("SELECT `Abbreviation`, {$hidden} FROM `tblSongbooks` WHERE `Id` = ? FOR UPDATE");
            $s->bind_param('i', $bookId);
            $s->execute();
            $book = $s->get_result()->fetch_row();
            $s->close();
            $abbr = $book === null ? null : (string)$book[0];
            $switchedOnEarly = $book !== null && (int)$source['HoldsBookHidden'] === 1 && (int)$book[1] === 0;
        }
        $s = $db->prepare('SELECT * FROM `tblImportItems` WHERE `Id` = ? FOR UPDATE');
        $s->bind_param('i', $itemId);
        $s->execute();
        $item = $s->get_result()->fetch_assoc();
        $s->close();
        /* The language new songs of this source are in, for an item nobody has edited. */
        if ($item) {
            $item['SourceLanguage'] = $source['Language'];
            $item['SwitchedOnEarly'] = $switchedOnEarly;
        }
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
        'language'   => (string)($item['SourceLanguage'] ?? '') === '' ? 'und' : (string)$item['SourceLanguage'],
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
        /* The import still holds this book switched off, yet it is on: an older copy of the site did
           that (#2551). Accepting now would put a song on the site before the book was finished. */
        if ($item['SwitchedOnEarly']) {
            return importRefusal(409, 'book_switched_on', 'This songbook was switched on before the import was finished, '
                . 'so a song accepted now would be on the site at once. Switch the songbook off, then accept.');
        }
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
        /* A sent correction is answered in the review queue, not here. When its entry has gone (the song
           was removed or merged, which removes the entry too) there is nothing to answer, so it reopens. */
        if ($to === 'waiting' && $item['State'] === 'correction_sent') {
            if (_importCorrectionWaiting($db, $item)) {
                return importRefusal(409, 'answer_in_queue', 'This correction is waiting in the review list. Answer it there first.');
            }
            $from = [...$from, 'correction_sent'];
        }
        if (($no = _importRefuseUnless($item, $version, $from)) !== null) { return $no; }
        /* A withdrawn book can have its words removed (import_inbox_remove.php): nothing is left to decide. */
        if ($to === 'waiting' && (string)($item['MachineText'] ?? '') === '' && ($item['DraftJson'] ?? null) === null) {
            return importRefusal(409, 'words_removed', 'The words of this song were removed from the inbox. Read the book again.');
        }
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

/** ELI5: is this item's correction still in the review list? */
function _importCorrectionWaiting(\mysqli $db, array $item): bool
{
    if ($item['LyricsId'] === null) { return false; }
    $lyricsId = (int)$item['LyricsId'];
    $s = $db->prepare('SELECT 1 FROM `tblLyricsReviewQueue` WHERE `LyricsId` = ? FOR UPDATE');
    $s->bind_param('i', $lyricsId);
    $s->execute();
    $found = $s->get_result()->fetch_row() !== null;
    $s->close();
    return $found;
}

/** ELI5: has the database got what a correction needs? Line-by-line storage is needed to keep chords and notes in place. */
function importCorrectionsReady(\mysqli $db): bool
{
    try {
        $row = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()
                            AND TABLE_NAME IN ('tblLyrics', 'tblLyricsReviewQueue', 'tblLyricsSourceDocuments')")->fetch_row();
        return (int)$row[0] === 3 && importInboxReady($db) && lyricLinesSyncReady($db);
    } catch (\Throwable $e) {
        error_log('[import inbox] correction readiness: ' . $e->getMessage());
        return false;
    }
}

/** ELI5: one short mark for a song's sections as they are now, to notice later that they changed. */
function importSongFingerprint(array $components): string
{
    return hash('sha256', json_encode($components, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

/** A list of per-line cells, padded to the number of lines. Null when nothing is in it. */
function _importCells(mixed $cells, int $lines): ?array
{
    $out = [];
    for ($i = 0; $i < $lines; $i++) {
        $v = is_array($cells) ? ($cells[$i] ?? null) : null;
        $out[] = ($v === '' || $v === []) ? null : $v;
    }
    return array_filter($out, static fn($v): bool => $v !== null) === [] ? null : $out;
}

/**
 * ELI5: what the song's sections would be if the correction were approved.
 *
 * Each draft section says, by id, which of the song's sections it came from; that section's name, Work link
 * and language go with it (rule #51: by identity, never by place). Chords, notes and line languages are sent
 * only when the edited copy has them: leaving them out keeps them with their lines.
 *
 * @param list<array<string,mixed>> $current ed2_currentComponents()
 * @param list<array<string,mixed>> $sections the draft's sections, already checked
 * @return array{components:list<array<string,mixed>>,changed:bool}|array{refusal:array}
 */
function _importProposal(array $current, array $sections): array
{
    $bad = static fn(string $reason, string $sentence, array $more = []): array => ['refusal' => importRefusal(422, $reason, $sentence, $more)];
    $byId = array_column($current, null, 'id');
    $used = [];
    $out = [];
    foreach ($sections as $index => $section) {
        $lines = array_values(array_map('strval', (array)($section['lines'] ?? [])));
        $row = ['type' => mb_substr(trim((string)($section['type'] ?? '')), 0, 20) ?: 'verse',
            'number' => max(0, (int)($section['number'] ?? 0)), 'lines' => $lines];
        $was = null;
        if (($section['id'] ?? null) !== null) {
            $id = $section['id'];
            if (!is_int($id) || !isset($byId[$id])) { return $bad('unknown_section', 'The edited song names a section this song does not have.', ['section' => $index]); }
            if (isset($used[$id])) { return $bad('repeated_section', 'Two sections say they are the same section of the song.', ['section' => $index]); }
            $used[$id] = true;
            $was = $byId[$id];
            /* Kept in the stored proposal, so approving can move a running order with its sections. */
            $row['id'] = $id;
        }
        $row['label'] = $was['label'] ?? null;
        $row['sourceWorkId'] = $was['sourceWorkId'] ?? null;
        $language = trim((string)($section['language'] ?? ''));
        $row['language'] = $language !== '' ? $language : ($was['language'] ?? null);
        foreach (['chords', 'notes', 'languages'] as $key) {
            if (!is_array($section[$key] ?? null)) { continue; }
            $cells = $section[$key];
            $fits = array_is_list($cells) && count($cells) <= count($lines) && count(array_filter($cells,
                static fn($v): bool => $v === null || is_string($v) || ($key === 'chords' && is_array($v)))) === count($cells);
            if (!$fits) { return $bad('bad_draft', 'The edited song could not be read.'); }
            $row[$key] = $cells;
        }
        $out[] = $row;
    }

    /* A line's own language follows its words. */
    $carried = lyricLinesCarrySectionExtras($current, $out);
    foreach ($out as $i => $row) {
        if (!isset($row['languages']) && $carried[$i]['languages'] !== null) { $out[$i]['languages'] = $carried[$i]['languages']; }
    }

    $view = static function (array $c, array $keys): array {
        $n = count($c['lines']);
        $v = [(string)$c['type'], (int)$c['number'], array_values($c['lines'])];
        foreach ($keys as $key) {
            $v[] = $key === 'language' ? (string)($c['language'] ?? '') : _importCells($c[$key] ?? null, $n);
        }
        return $v;
    };
    $changed = count($out) !== count($current);
    foreach ($out as $i => $row) {
        if ($changed) { break; }
        /* Only what the edited copy actually says is compared. */
        $said = array_values(array_filter(['chords', 'notes'], static fn(string $k): bool => isset($row[$k])));
        if (is_array($sections[$i]['languages'] ?? null)) { $said[] = 'languages'; }
        if (trim((string)($sections[$i]['language'] ?? '')) !== '') { $said[] = 'language'; }
        $changed = $view($row, $said) !== $view($current[$i], $said);
    }
    return ['components' => $out, 'changed' => $changed];
}

/**
 * ELI5: "the song we have should say this instead". The song is not touched: the
 * proposed words wait in the review list until an administrator approves them.
 */
function importItemSendCorrection(\mysqli $db, int $itemId, int $version, string $songId, int $userId): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    if (!importCorrectionsReady($db)) {
        return importRefusal(409, 'not_migrated', 'This site needs a database update before corrections can be sent.');
    }
    /* An Archive book is asked about again. It uses the network, so before anything is held (D-166). */
    $s = $db->prepare("SELECT s.`SourceKey` FROM `tblImportItems` i JOIN `tblImportSources` s ON s.`Id` = i.`SourceId`
         WHERE i.`Id` = ? AND s.`Kind` = 'ia'");
    $s->bind_param('i', $itemId);
    $s->execute();
    $ia = $s->get_result()->fetch_row();
    $s->close();
    if ($ia !== null && ($refusal = iaMayShowSaved($db, (string)$ia[0])) !== null) {
        return importRefusal(409, 'source_closed', $refusal);
    }

    $answer = _importOnItem($db, $itemId, static function (array $item, ?string $abbr) use ($db, $version, $songId, $userId): array {
        $id = (int)$item['Id'];
        if ($item['State'] === 'correction_sent' && $item['SongId'] === $songId) {
            return importAnswer(200, ['itemId' => $id, 'songId' => $songId, 'alreadySent' => true]);
        }
        if (($no = _importRefuseUnless($item, $version, IMPORT_ITEM_STATES_OPEN)) !== null) { return $no; }
        if (!importSourceIsOpen($db, (int)$item['SourceId'])) {
            return importRefusal(409, 'not_checked', 'Nothing can be sent until the book has been checked.');
        }
        if ($abbr === null) { return importRefusal(409, 'no_songbook', 'Choose the songbook first.'); }
        $draft = _importItemDraft($item);
        if (trim((string)($draft['title'] ?? '')) === '') { return importRefusal(422, 'no_title', 'Give the song a title first.'); }
        if (importDraftTextKey($draft) === '') { return importRefusal(422, 'no_words', 'The song has no words.'); }

        /* Held BEFORE anything is read, so the words read below are today's. */
        /* @disabled-visible: staff import; the book is usually still hidden.
           @pd-scope-exempt: staff import (import_scanned_books), never shown to readers. */
        $s = $db->prepare('SELECT `SongId` FROM `tblSongs` s WHERE s.`SongId` = ? AND s.`SongbookAbbr` = ? AND ' . songVisibleSql($db, 's') . ' FOR UPDATE');
        $s->bind_param('ss', $songId, $abbr);
        $s->execute();
        $found = $s->get_result()->fetch_row();
        $s->close();
        if ($found === null) { return importRefusal(422, 'no_song', 'That song is not in this songbook.'); }

        /* The same language and number rules as a new song; public-domain keys are removed. */
        $checked = importDraftNormalise($draft, $abbr);
        if (!$checked['ok']) { return importRefusal((int)$checked['status'], (string)$checked['reason'], (string)$checked['error']); }
        $current = ed2_currentComponents($db, $songId);
        $proposal = _importProposal($current, $checked['snapshot']['components'] ?? []);
        if (isset($proposal['refusal'])) { return $proposal['refusal']; }
        if (!$proposal['changed']) {
            /* Not 200, so nothing is written; the person is offered "already there". */
            return importRefusal(409, 'no_change', 'The song already has these words. Mark it as already there instead.',
                ['existingSongId' => $songId]);
        }
        if ($item['CheckResult'] === 'not_checked') {
            $check = _importRecheck($db, $item, $draft);
            $flags = json_encode($check['flags'], JSON_THROW_ON_ERROR);
            $s = $db->prepare('UPDATE `tblImportItems` SET `CheckResult` = ?, `CheckFlags` = CONVERT(? USING utf8mb4) WHERE `Id` = ?');
            $s->bind_param('ssi', $check['result'], $flags, $id);
            $s->execute();
            $s->close();
        }

        /* The proposed version. No tblLyricLines are written, so no reader can show it by mistake. */
        $from = IMPORT_CORRECTION_SOURCE . $id;
        $s = $db->prepare("INSERT INTO `tblLyrics` (`SongId`, `Source`, `IsPrimary`, `Status`, `SubmittedBy`)
            VALUES (?, ?, 0, 'pending_review', ?)
            ON DUPLICATE KEY UPDATE `Id` = LAST_INSERT_ID(`Id`), `Status` = 'pending_review', `SubmittedBy` = VALUES(`SubmittedBy`),
                `ApprovedBy` = NULL, `ApprovedAt` = NULL");
        $s->bind_param('ssi', $songId, $from, $userId);
        $s->execute();
        $lyricsId = (int)$db->insert_id;
        $s->close();

        /* The item's version makes every sending its own document, so the newest row is the one waiting. */
        $payload = json_encode(['itemId' => $id, 'version' => $version, 'songId' => $songId, 'components' => $proposal['components']],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $sha = hash('sha256', $payload);
        $format = IMPORT_CORRECTION_FORMAT;
        $s = $db->prepare('INSERT INTO `tblLyricsSourceDocuments` (`LyricsId`, `Format`, `Source`, `RawPayload`, `Sha256`) VALUES (?, ?, ?, ?, ?)');
        $s->bind_param('issss', $lyricsId, $format, $from, $payload, $sha);
        $s->execute();
        $s->close();

        /* One entry per proposed version: sending again after an answer opens the same entry again. */
        $s = $db->prepare("INSERT INTO `tblLyricsReviewQueue` (`LyricsId`, `SongId`, `Source`, `QueuedReason`) VALUES (?, ?, ?, 'manual_review')
            ON DUPLICATE KEY UPDATE `ReviewDecision` = NULL, `ReviewedBy` = NULL, `ReviewedAt` = NULL, `ReviewNote` = NULL");
        $s->bind_param('iss', $lyricsId, $songId, $from);
        $s->execute();
        $s->close();

        $base = importSongFingerprint($current);
        $s = $db->prepare("UPDATE `tblImportItems` SET `State` = 'correction_sent', `SongId` = ?, `LyricsId` = ?, `BaseFingerprint` = ?,
                `DecidedBy` = ?, `DecidedAt` = UTC_TIMESTAMP(), `DecisionNote` = NULL, `Version` = `Version` + 1 WHERE `Id` = ?");
        $s->bind_param('sisii', $songId, $lyricsId, $base, $userId, $id);
        $s->execute();
        $s->close();
        _importEvent($db, $item, 'correction_sent', 'correction_sent', $userId, null, $songId);
        return importAnswer(200, ['itemId' => $id, 'songId' => $songId, 'version' => $version + 1, 'alreadySent' => false]);
    });

    if ($answer['status'] !== 200 || $answer['body']['alreadySent']) { return $answer; }
    return _importLogDecision('correction_sent', $itemId, $userId, $answer, ['songId' => $songId, 'sentBy' => $userId]);
}
