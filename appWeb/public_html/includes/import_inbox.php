<?php

declare(strict_types=1);

/**
 * iHymns — the book import inbox: word lists, readiness and the book check (#1766 step 3b)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: before any words of a scanned book are kept, a person ticks "I have
 * checked" for that book. Every tick, and every time it is taken back, is a new
 * record. Old records are never changed.
 *
 * DETAILED: any book may be imported once ticked (D-186): no year limit and no
 * out-of-copyright test. Whatever year and copyright words are known are kept
 * beside the tick, for staff. Nothing here marks a song public domain.
 *
 * Answers have the shape `['status' => int, 'body' => array]`, a refusal
 * carrying a stable `reason` word in the body, so a page and the API print the
 * same thing and no caller matches on a sentence (rule #35). Permissions are
 * the caller's job (`import_scanned_books`, D-172).
 *
 * Plan: docs/plans/book-import-inbox-1766.md section 4.1.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_relocate.php'; /* songRelocateIsTransactionFatal() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_draft.php';  /* brings the Archive rules: iaAccessRefusal() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'media_language.php';

/* The word lists. Each column that holds one is written only with these (rule #20: never ENUM). */
const IMPORT_SOURCE_KINDS      = ['ia', 'pdf', 'images'];
const IMPORT_SOURCE_STATUSES   = ['open', 'finished', 'archived'];
const IMPORT_CHECK_KINDS       = ['checked', 'withdrawn'];
const IMPORT_EVIDENCE_TYPES    = ['ia_copyright_field', 'publication_year'];
const IMPORT_RUN_ROUTES        = ['archive', 'pdf_text', 'helper_mac', 'helper_windows', 'browser', 'cloud'];
const IMPORT_RUN_STATUSES      = ['queued', 'running', 'finished', 'failed', 'cancelled'];
const IMPORT_FILE_KINDS        = ['page_picture', 'musicxml'];
const IMPORT_STORAGE_BACKENDS  = ['filesystem'];
const IMPORT_CHECK_RESULTS     = ['not_checked', 'clean', 'look'];
const IMPORT_PROPOSED_ACTIONS  = ['new_song', 'correction', 'already_there', 'unsure'];
const IMPORT_ITEM_STATES       = ['waiting', 'set_aside', 'accepted', 'correction_sent', 'corrected', 'already_there', 'rejected', 'replaced'];
/* Pieces passed over when asking whether two inbox songs sit next to each other (joining). */
const IMPORT_JOIN_SKIPS       = ['replaced', 'rejected'];
/* Items in these states have put (or are putting) words into the songbook. */
const IMPORT_ITEM_STATES_SENT  = ['accepted', 'correction_sent', 'corrected'];

/* Seconds an "it is still open" answer may be reused while showing or fetching (never when storing or accepting). */
const IMPORT_OPEN_CHECK_REUSE = 600;
const IMPORT_TABLES = ['tblImportSources', 'tblImportChecks', 'tblImportRuns', 'tblImportFiles', 'tblImportPages',
    'tblImportPageTexts', 'tblImportItems', 'tblImportItemEvents'];

/** @return array{status:int, body:array<string,mixed>} */
function importAnswer(int $status, array $body = []): array
{
    return ['status' => $status, 'body' => $body];
}

/** @return array{status:int, body:array<string,mixed>} */
function importRefusal(int $status, string $reason, string $sentence, array $extra = []): array
{
    return importAnswer($status, $extra + ['error' => $sentence, 'reason' => $reason]);
}

/** ELI5: has the database got all eight tables? Any doubt means no. */
function importInboxReady(\mysqli $db): bool
{
    try {
        $in = "'" . implode("','", IMPORT_TABLES) . "'"; /* constants from this file only */
        $row = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
                            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$in})")->fetch_row();
        return (int)$row[0] === count(IMPORT_TABLES);
    } catch (\Throwable $e) {
        error_log('[import inbox] readiness: ' . $e->getMessage());
        return false;
    }
}

function importNotReady(): array
{
    return importRefusal(409, 'not_migrated', 'Book import needs a database update first.');
}

/** ELI5: run a piece of work all or nothing. Refusals from inside also undo it. */
function importTransaction(\mysqli $db, callable $work): array
{
    $db->begin_transaction();
    try {
        $answer = $work();
        if ($answer['status'] === 200) { $db->commit(); } else { $db->rollback(); }
        return $answer;
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_) { /* the connection is already gone */ }
        throw $e;
    }
}

/** ELI5: fetch one source and hold it until the work is done. Null when there is none. */
function importSourceLock(\mysqli $db, int $sourceId): ?array
{
    $s = $db->prepare('SELECT * FROM `tblImportSources` WHERE `Id` = ? FOR UPDATE');
    $s->bind_param('i', $sourceId);
    $s->execute();
    $row = $s->get_result()->fetch_assoc();
    $s->close();
    return $row ?: null;
}

/**
 * ELI5: the same book or file gives back the same source, never a second one.
 *
 * @param array{kind?:string,sourceKey?:string,partLabel?:string,title?:string,creator?:?string,publisher?:?string,
 *   publishedText?:?string,sourceUrl?:?string,originalFileName?:?string,originalSha256?:?string,pageCount?:?int,
 *   metadata?:?array} $data  `metadata` is needed for kind `ia`: the Archive's own answer, fetched by the server
 *   (iaCachedMetadata()), never one sent by the browser. Borrow-only or unreadable is refused (D-166).
 */
function importSourceCreate(\mysqli $db, array $data, int $userId): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    $kind = (string)($data['kind'] ?? '');
    $key  = trim((string)($data['sourceKey'] ?? ''));
    if (!in_array($kind, IMPORT_SOURCE_KINDS, true) || $key === '' || mb_strlen($key) > 190) {
        return importRefusal(422, 'bad_source', 'The book or file could not be identified.');
    }
    if ($kind === 'ia') {
        $refusal = iaAccessRefusal(is_array($data['metadata'] ?? null) ? $data['metadata'] : []);
        if ($refusal !== null) { return importRefusal(422, 'borrow_only', $refusal); }
    }
    $cut = static fn(string $k, int $n): ?string =>
        trim((string)($data[$k] ?? '')) === '' ? null : mb_substr(trim((string)$data[$k]), 0, $n);
    $part = (string)$cut('partLabel', 100);
    $title = (string)$cut('title', 500);
    $creator = $cut('creator', 500);
    $publisher = $cut('publisher', 500);
    $published = $cut('publishedText', 100);
    $url = $cut('sourceUrl', 1000);
    $file = $cut('originalFileName', 255);
    $sha = $cut('originalSha256', 64);
    $pages = isset($data['pageCount']) && (int)$data['pageCount'] > 0 ? (int)$data['pageCount'] : null;

    /* LAST_INSERT_ID(Id) hands back the existing row's number; nothing on it is changed. */
    $s = $db->prepare('INSERT INTO `tblImportSources` (`Kind`, `SourceKey`, `PartLabel`, `Title`, `Creator`, `Publisher`,
            `PublishedText`, `SourceUrl`, `OriginalFileName`, `OriginalSha256`, `PageCount`, `CreatedBy`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE `Id` = LAST_INSERT_ID(`Id`)');
    $s->bind_param('ssssssssssii', $kind, $key, $part, $title, $creator, $publisher, $published, $url, $file, $sha, $pages, $userId);
    $s->execute();
    $created = $s->affected_rows === 1;
    $id = (int)$db->insert_id;
    $s->close();
    return importAnswer(200, ['sourceId' => $id, 'created' => $created]);
}

/**
 * ELI5: change the volume name or the language of new songs for one source.
 * `$version` is the one the person was looking at.
 *
 * @param array{partLabel?:mixed,language?:mixed} $data  an empty language means "not known"
 */
function importSourceUpdate(\mysqli $db, int $sourceId, int $version, array $data, int $userId): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    $part = is_string($data['partLabel'] ?? null) ? mb_substr(trim($data['partLabel']), 0, 100) : '';
    $language = is_string($data['language'] ?? null) ? trim($data['language']) : '';
    if ($language !== '') {
        $language = mediaLanguageTagForStorage($language);
        if ($language === false) {
            return importRefusal(422, 'bad_language', 'That is not a language code this site knows.');
        }
    }
    $language = $language === '' || $language === 'und' ? null : $language;
    return importTransaction($db, static function () use ($db, $sourceId, $version, $part, $language): array {
        $source = importSourceLock($db, $sourceId);
        if ($source === null) { return importRefusal(404, 'no_source', 'That book is not in the inbox.'); }
        if ((int)$source['Version'] !== $version) {
            return importRefusal(409, 'changed_elsewhere', 'Someone else changed this book. Look at it again.', ['version' => (int)$source['Version']]);
        }
        $s = $db->prepare('UPDATE `tblImportSources` SET `PartLabel` = ?, `Language` = ?, `Version` = `Version` + 1 WHERE `Id` = ?');
        $s->bind_param('ssi', $part, $language, $sourceId);
        $s->execute();
        $s->close();
        return importAnswer(200, ['sourceId' => $sourceId, 'version' => $version + 1]);
    });
}

/** ELI5: say which songbook (meaning the exact edition) a source's songs belong to. */
function importSourceSetTarget(\mysqli $db, int $sourceId, int $songbookId): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    return importTransaction($db, static function () use ($db, $sourceId, $songbookId): array {
        $source = importSourceLock($db, $sourceId);
        if ($source === null) { return importRefusal(404, 'no_source', 'That book is not in the inbox.'); }

        $hasDisabled = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                                    AND TABLE_NAME = 'tblSongbooks' AND COLUMN_NAME = 'IsDisabled'")->fetch_row() !== null;
        $col = $hasDisabled ? '`IsDisabled`' : '0';
        /* @disabled-visible: staff import (#1766) — a hidden book is the normal target of a new import. */
        $s = $db->prepare("SELECT {$col} FROM `tblSongbooks` WHERE `Id` = ? FOR UPDATE");
        $s->bind_param('i', $songbookId);
        $s->execute();
        $book = $s->get_result()->fetch_row();
        $s->close();
        if ($book === null) { return importRefusal(404, 'no_songbook', 'That songbook does not exist.'); }
        $hidden = (int)$book[0] === 1 ? 1 : 0;

        if ((int)($source['TargetSongbookId'] ?? 0) === $songbookId) {
            return importAnswer(200, ['sourceId' => $sourceId, 'holdsBookHidden' => (int)$source['HoldsBookHidden'] === 1]);
        }
        $states = "'" . implode("','", IMPORT_ITEM_STATES_SENT) . "'"; /* constants from this file only */
        $s = $db->prepare("SELECT COUNT(*) FROM `tblImportItems` WHERE `SourceId` = ? AND `State` IN ({$states})");
        $s->bind_param('i', $sourceId);
        $s->execute();
        $used = (int)$s->get_result()->fetch_row()[0];
        $s->close();
        if ($used > 0) {
            return importRefusal(409, 'book_in_use', 'Songs from this source are already in a songbook, so the songbook cannot be changed.');
        }
        $s = $db->prepare('UPDATE `tblImportSources` SET `TargetSongbookId` = ?, `HoldsBookHidden` = ?, `Version` = `Version` + 1 WHERE `Id` = ?');
        $s->bind_param('iii', $songbookId, $hidden, $sourceId);
        $s->execute();
        $s->close();
        return importAnswer(200, ['sourceId' => $sourceId, 'holdsBookHidden' => $hidden === 1]);
    });
}

/**
 * ELI5: write down what is known about a book's age and copyright. It never says
 * no (D-186). No database use.
 *
 * @param array{copyright?:?string,licenseUrl?:?string,date?:?string,year?:mixed} $facts
 * @return array{type:?string,text:?string,year:?int}
 */
function importEvidenceDescribe(array $facts): array
{
    $clean = static fn(string $k): string =>
        is_scalar($facts[$k] ?? null) ? trim((string)$facts[$k]) : '';
    $copyright = $clean('copyright');
    $licence   = $clean('licenseUrl');
    $date      = $clean('date');
    $given     = $clean('year');

    /* A year is kept as a number only when it is plainly one four-digit year. "circa 1890",
       "19--" or a range stay in the words and are never guessed at. */
    $year = null;
    foreach ([$given, $date] as $candidate) {
        if (preg_match('/^\d{4}$/', $candidate) === 1 && (int)$candidate >= 1000) { $year = (int)$candidate; break; }
    }

    $words = [];
    foreach (['copyright' => $copyright, 'licence' => $licence, 'date' => $date, 'year' => $given] as $label => $value) {
        if ($value !== '') { $words[] = "{$label}: {$value}"; }
    }
    $type = ($copyright !== '' || $licence !== '') ? 'ia_copyright_field' : ($year !== null ? 'publication_year' : null);
    return ['type' => $type, 'text' => $words ? mb_substr(implode('; ', $words), 0, 1000) : null, 'year' => $year];
}

/**
 * ELI5: record that a person has checked a book, or has taken that back.
 *
 * @param string $kind 'checked' needs `ticked` === true; 'withdrawn' needs a `reason`.
 * @param array{ticked?:mixed,facts?:array,reason?:string} $data
 */
function importCheckRecord(\mysqli $db, int $sourceId, string $kind, array $data, int $userId): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    if (!in_array($kind, IMPORT_CHECK_KINDS, true)) {
        return importRefusal(422, 'bad_kind', 'That is not a check this site knows.');
    }
    $ticked = ($data['ticked'] ?? false) === true;
    if ($kind === 'checked' && !$ticked) {
        return importRefusal(422, 'tick_required', 'Tick "I have checked" first.');
    }
    $reason = trim((string)($data['reason'] ?? ''));
    if ($kind === 'withdrawn' && $reason === '') {
        return importRefusal(422, 'reason_required', 'Say why the check is being taken back.');
    }

    return importTransaction($db, static function () use ($db, $sourceId, $kind, $data, $userId, $ticked, $reason): array {
        $source = importSourceLock($db, $sourceId);
        if ($source === null) { return importRefusal(404, 'no_source', 'That book is not in the inbox.'); }

        $facts = is_array($data['facts'] ?? null) ? $data['facts'] : [];
        $facts += ['date' => $source['PublishedText']];
        $known = $kind === 'checked' ? importEvidenceDescribe($facts) : ['type' => null, 'text' => null, 'year' => null];
        $tick = $ticked ? 1 : 0;
        $why = $reason === '' ? null : $reason;
        $s = $db->prepare('INSERT INTO `tblImportChecks` (`SourceId`, `Kind`, `EvidenceType`, `EvidenceText`, `PublishedYear`,
                `PersonTicked`, `Reason`, `MadeBy`, `MadeAt`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())');
        $s->bind_param('isssiisi', $sourceId, $kind, $known['type'], $known['text'], $known['year'], $tick, $why, $userId);
        $s->execute();
        $checkId = (int)$db->insert_id;
        $s->close();

        $body = ['sourceId' => $sourceId, 'checkId' => $checkId];
        if ($kind === 'withdrawn') {
            /* Songs already accepted are not touched; a person is told which they are. */
            /* Not "already there": that song was not taken from this book. */
            $taken = "'" . implode("','", IMPORT_ITEM_STATES_SENT) . "'"; /* constants from this file only */
            $s = $db->prepare("SELECT DISTINCT `SongId` FROM `tblImportItems` WHERE `SourceId` = ? AND `SongId` IS NOT NULL AND `State` IN ({$taken}) ORDER BY `SongId`");
            $s->bind_param('i', $sourceId);
            $s->execute();
            $body['songsAlreadyTaken'] = array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'SongId');
            $s->close();
        }
        return importAnswer(200, $body);
    });
}

/**
 * ELI5: may words from this source be stored or accepted? Only when the newest
 * record says it has been checked. No record, or a failed read, means no.
 *
 * Call it INSIDE your own transaction: it holds the source row, so a check
 * cannot be taken back half way through your work.
 */
function importSourceIsOpen(\mysqli $db, int $sourceId): bool
{
    try {
        if (importSourceLock($db, $sourceId) === null) { return false; }
        /* A locking read, so a check taken back by someone else a moment ago is seen. */
        $s = $db->prepare('SELECT `Kind` FROM `tblImportChecks` WHERE `SourceId` = ? ORDER BY `Id` DESC LIMIT 1 FOR UPDATE');
        $s->bind_param('i', $sourceId);
        $s->execute();
        $row = $s->get_result()->fetch_row();
        $s->close();
        return $row !== null && $row[0] === 'checked';
    } catch (\Throwable $e) {
        /* A deadlock has already undone the caller's work: it must hear of it. */
        if (songRelocateIsTransactionFatal($e)) { throw $e; }
        error_log('[import inbox] could not read the book check: ' . $e->getMessage());
        return false;
    }
}

/**
 * ELI5: may this songbook be switched on? Not while an import into it still has
 * songs waiting for a person (#1766 step 3h, plan section 4.9).
 *
 * Every source aimed at the book that holds it hidden, and is not archived, must
 * have: an open book check, a finished reading and none running, and no item
 * unchecked, waiting, or sent as a correction and not yet answered. An item a
 * later reading replaced is not counted: nobody can decide it.
 *
 * Call it INSIDE your own transaction, BEFORE locking the songbook row (the
 * lock order is source, songbook, item). It holds the sources until you finish.
 * With no inbox tables the answer is yes. A failed read throws: the caller must
 * refuse.
 *
 * @return array{status:int, body:array<string,mixed>} 200 with `holding` (how many sources held the
 *         book hidden), or 409 `import_not_finished` with `counts`.
 */
function importInboxBookMayOpen(\mysqli $db, int $songbookId): array
{
    $has = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblImportSources'")->fetch_row() !== null;
    if (!$has) { return importAnswer(200, ['holding' => 0]); }

    $s = $db->prepare('SELECT `Id`, `Status` FROM `tblImportSources`
                        WHERE `TargetSongbookId` = ? AND `HoldsBookHidden` = 1 ORDER BY `Id` FOR UPDATE');
    $s->bind_param('i', $songbookId);
    $s->execute();
    $sources = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();

    $counts = ['waiting' => 0, 'sent' => 0, 'unchecked' => 0, 'notRead' => 0, 'reading' => 0, 'notChecked' => 0];
    foreach ($sources as $source) {
        if ($source['Status'] === 'archived') { continue; }
        $id = (int)$source['Id'];
        if (!importSourceIsOpen($db, $id)) { $counts['notChecked']++; }

        /* Locking reads, so a change someone else has just saved is seen. */
        $s = $db->prepare('SELECT `Status` FROM `tblImportRuns` WHERE `SourceId` = ? FOR UPDATE');
        $s->bind_param('i', $id);
        $s->execute();
        $runs = array_column($s->get_result()->fetch_all(MYSQLI_ASSOC), 'Status');
        $s->close();
        if (!in_array('finished', $runs, true)) { $counts['notRead']++; }
        if (in_array('running', $runs, true)) { $counts['reading']++; }

        $s = $db->prepare("SELECT `State`, `CheckResult` FROM `tblImportItems`
                            WHERE `SourceId` = ? AND `State` <> 'replaced'
                              AND (`State` IN ('waiting', 'correction_sent') OR `CheckResult` = 'not_checked')
                            FOR UPDATE");
        $s->bind_param('i', $id);
        $s->execute();
        foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $item) {
            /* Each item is counted once. */
            if ($item['State'] === 'waiting') { $counts['waiting']++; }
            elseif ($item['State'] === 'correction_sent') { $counts['sent']++; }
            else { $counts['unchecked']++; }
        }
        $s->close();
    }

    if (array_sum($counts) === 0) { return importAnswer(200, ['holding' => count($sources)]); }

    $why = [];
    $n = $counts['waiting'];
    if ($n > 0) { $why[] = $n === 1 ? '1 song still needs a decision' : "{$n} songs still need a decision"; }
    $n = $counts['sent'];
    if ($n > 0) { $why[] = $n === 1 ? '1 correction is waiting for approval' : "{$n} corrections are waiting for approval"; }
    $n = $counts['unchecked'];
    if ($n > 0) { $why[] = $n === 1 ? '1 song has not had the automatic check' : "{$n} songs have not had the automatic check"; }
    if ($counts['reading'] > 0) { $why[] = 'the book is still being read'; }
    elseif ($counts['notRead'] > 0) { $why[] = 'the book has not been read yet'; }
    if ($counts['notChecked'] > 0) { $why[] = 'the "I have checked" tick is missing or was taken back'; }
    return importRefusal(409, 'import_not_finished',
        'This songbook cannot be switched on yet: ' . implode('; ', $why) . '.', ['counts' => $counts]);
}

/** ELI5: the book has been switched on, so later readings must not hide it again. Same transaction as the switch. */
function importInboxBookReleaseHold(\mysqli $db, int $songbookId): void
{
    $s = $db->prepare('UPDATE `tblImportSources` SET `HoldsBookHidden` = 0, `Version` = `Version` + 1
                        WHERE `TargetSongbookId` = ? AND `HoldsBookHidden` = 1');
    $s->bind_param('i', $songbookId);
    $s->execute();
    $s->close();
}
