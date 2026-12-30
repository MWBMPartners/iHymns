<?php

declare(strict_types=1);

/**
 * iHymns — the lyrics review list: proposed corrections waiting for an administrator (#1766 step 3g)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a correction to a song we already have waits here. The song changes only
 * when an administrator approves it. A site setting says whether that may be the
 * person who sent it (D-185).
 *
 * DETAILED: the first code to use tblLyricsReviewQueue. The only entries so far
 * are corrections sent by book import (importItemSendCorrection()). Unlike the
 * inbox functions, the permission is checked HERE (`review_lyrics_queue`,
 * System Admins and Global Admins only, D-172), because who is asking also
 * decides what they may do; a page and the API therefore cannot differ.
 * Rows are held in one order: source, songbook, inbox item, queue entry,
 * proposed version, song.
 *
 * Plan: docs/plans/book-import-inbox-1766.md section 4.8.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'entitlements.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';   /* getAppSettingStrict() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_relocate.php'; /* songRelocateIsTransactionFatal() */
/* The inbox and song-saving code is loaded only by the functions that need it (_lyricsQueueLoad()), so the
   Configuration page can read the setting without it. */

function _lyricsQueueLoad(): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox_decide.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'arrangement.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_confirm.php';
}

const LYRICS_QUEUE_DECISIONS = ['approved', 'rejected', 'needs_edits', 'deferred'];
/* "Deferred" leaves an entry waiting; the other three answer it. */
const LYRICS_QUEUE_PENDING_SQL = "(q.`ReviewDecision` IS NULL OR q.`ReviewDecision` = 'deferred')";
const IMPORT_APPROVAL_SETTING_KEY = 'import_correction_approval';
const IMPORT_APPROVAL_RULES       = ['one_admin', 'second_admin'];

/**
 * ELI5: may the person who sent a correction approve it themselves?
 *
 * `one_admin` (yes) when the setting has never been saved. A failed read or any
 * other stored value means `second_admin`, the stricter rule (D-185).
 */
function importCorrectionApprovalRule(\mysqli $db): string
{
    try {
        $value = getAppSettingStrict(IMPORT_APPROVAL_SETTING_KEY, 'one_admin', $db);
        return $value === 'one_admin' ? 'one_admin' : 'second_admin';
    } catch (\Throwable $e) {
        if (songRelocateIsTransactionFatal($e)) { throw $e; }
        error_log('[lyrics review] could not read who may approve: ' . $e->getMessage());
        return 'second_admin';
    }
}

/** ELI5: is this an active person allowed to review? */
function _lyricsQueueReviewer(\mysqli $db, int $userId): bool
{
    $s = $db->prepare('SELECT `Role` FROM `tblUsers` WHERE `Id` = ? AND `IsActive` = 1');
    $s->bind_param('i', $userId);
    $s->execute();
    $row = $s->get_result()->fetch_row();
    $s->close();
    return $row !== null && userHasEntitlement('review_lyrics_queue', (string)$row[0]);
}

function _lyricsQueueNotAllowed(): array
{
    return importRefusal(403, 'not_allowed', 'Only Admins and Global Admins may use the review list.');
}

/** ELI5: why this person may not approve this entry, or null when they may. */
function _lyricsQueueWhyNot(string $rule, ?int $senderId, int $userId): ?string
{
    if ($rule !== 'second_admin') { return null; }
    /* With no record of the sender, nobody can be shown to be a second person. */
    if ($senderId === null) { return 'sender_unknown'; }
    return $senderId === $userId ? 'own_correction' : null;
}

/**
 * ELI5: add to an entry who sent it, whether this person may approve it, and if
 * not why; under "a second administrator" also how many others could.
 */
function _lyricsQueueDescribe(\mysqli $db, array $row, int $userId, string $rule): array
{
    $senderId = $row['SubmittedBy'] === null ? null : (int)$row['SubmittedBy'];
    $others = null;
    if ($rule === 'second_admin') {
        $roles = ENTITLEMENTS['review_lyrics_queue']; /* locked, so this is the list in force */
        $marks = implode(',', array_fill(0, count($roles), '?'));
        $values = [...$roles, $senderId ?? 0];
        $s = $db->prepare("SELECT COUNT(*) FROM `tblUsers` WHERE `IsActive` = 1 AND `Role` IN ({$marks}) AND `Id` <> ?");
        $s->bind_param(str_repeat('s', count($roles)) . 'i', ...$values);
        $s->execute();
        $others = (int)$s->get_result()->fetch_row()[0];
        $s->close();
    }
    $why = _lyricsQueueWhyNot($rule, $senderId, $userId);
    return [
        'queueId'        => (int)$row['Id'],
        'songId'         => (string)$row['SongId'],
        'songTitle'      => (string)$row['Title'],
        'itemId'         => $row['ItemId'] === null ? null : (int)$row['ItemId'],
        'priority'       => (int)$row['Priority'],
        'decision'       => $row['ReviewDecision'],
        'note'           => $row['ReviewNote'],
        'sentBy'         => $senderId === null ? null : ['id' => $senderId, 'name' => (string)$row['SenderName']],
        'sentAt'         => (string)$row['SentAt'],
        'mayApprove'     => $why === null,
        'reason'         => $why,
        'rule'           => $rule,
        'otherApprovers' => $others,
    ];
}

/** @return list<array<string,mixed>> the entries matching a WHERE clause made only of constants and `?` */
function _lyricsQueueRows(\mysqli $db, string $where, string $types = '', array $values = []): array
{
    /* @disabled-visible: staff review; the book may still be hidden.
       @deleted-visible: a waiting entry for a removed song must still be seen and answered.
       @pd-scope-exempt: staff review (review_lyrics_queue), never shown to readers.
       @lyrics-version-exempt: joins the queue entry's own lyrics record (the proposal), not the song's main version. */
    $s = $db->prepare("SELECT q.`Id`, q.`LyricsId`, q.`SongId`, q.`Priority`, q.`ReviewDecision`, q.`ReviewNote`, s.`Title`,
            ly.`SubmittedBy`, u.`DisplayName` AS `SenderName`, i.`Id` AS `ItemId`, COALESCE(i.`DecidedAt`, q.`CreatedAt`) AS `SentAt`
        FROM `tblLyricsReviewQueue` q
        JOIN `tblLyrics` ly ON ly.`Id` = q.`LyricsId`
        JOIN `tblSongs` s ON s.`SongId` = q.`SongId`
        LEFT JOIN `tblUsers` u ON u.`Id` = ly.`SubmittedBy`
        LEFT JOIN `tblImportItems` i ON i.`LyricsId` = q.`LyricsId` AND i.`State` = 'correction_sent'
        WHERE {$where} ORDER BY q.`Priority` DESC, q.`CreatedAt`, q.`Id`");
    if ($types !== '') { $s->bind_param($types, ...$values); }
    $s->execute();
    $rows = $s->get_result()->fetch_all(MYSQLI_ASSOC);
    $s->close();
    return $rows;
}

/** The newest proposed version of an entry, or null. @return array{sha:string, components:list<array<string,mixed>>}|null */
function _lyricsQueueProposal(\mysqli $db, int $lyricsId): ?array
{
    $format = IMPORT_CORRECTION_FORMAT;
    $s = $db->prepare('SELECT `RawPayload`, `Sha256` FROM `tblLyricsSourceDocuments` WHERE `LyricsId` = ? AND `Format` = ? ORDER BY `Id` DESC LIMIT 1');
    $s->bind_param('is', $lyricsId, $format);
    $s->execute();
    $row = $s->get_result()->fetch_row();
    $s->close();
    $doc = $row === null ? null : json_decode((string)$row[0], true);
    return is_array($doc['components'] ?? null) ? ['sha' => (string)$row[1], 'components' => $doc['components']] : null;
}

/** ELI5: has a person confirmed these words as out of copyright? Null when the site cannot say. (D-198) */
function _lyricsQueuePdConfirmed(\mysqli $db, string $songId): ?bool
{
    $status = pdConfirmStatus($db, $songId, false);
    return $status['ready'] ? $status['lyrics']['confirmed'] : null;
}

/**
 * ELI5: a running order says "play section 0, then 2". When approving moves the
 * sections, the numbers have to move with them.
 *
 * Each old position is turned into the section's id, and the id into its new
 * position (rule #51: by identity, never by place). A section the order uses
 * that the correction no longer has leaves nothing to point at, so that order
 * is emptied and the caller asks before going ahead. A new section is in no
 * running order.
 *
 * @param list<array<string,mixed>> $current the song's sections now
 * @param list<array<string,mixed>> $proposed the sections that will replace them
 * @return array{main:?array{order:?string,lost:bool}, named:array<int,array{order:string,lost:bool,was:string}>}
 */
function _lyricsQueueRunningOrders(\mysqli $db, string $songId, array $current, array $proposed): array
{
    $plan = ['main' => null, 'named' => []];
    $oldIds = array_column($current, 'id');
    $newAt = [];
    foreach (array_values($proposed) as $position => $section) {
        if (isset($section['id'])) { $newAt[(int)$section['id']] = $position; }
    }
    /* The same sections in the same places, or more added after them: every number still fits. */
    $unmoved = true;
    foreach ($oldIds as $position => $id) {
        if (($newAt[$id] ?? null) !== $position) { $unmoved = false; break; }
    }
    if ($unmoved) { return $plan; }

    /* Null when the order cannot be carried over. */
    $move = static function (mixed $json) use ($oldIds, $newAt): ?array {
        $order = json_decode((string)$json, true);
        if (!is_array($order)) { return null; }
        $out = [];
        foreach ($order as $position) {
            $id = is_int($position) ? ($oldIds[$position] ?? null) : null;
            if ($id === null || !isset($newAt[$id])) { return null; }
            $out[] = $newAt[$id];
        }
        return $out;
    };
    /* What to write for one stored order, or null to leave it alone. */
    $change = static function (mixed $json) use ($move): ?array {
        if ($json === null || $json === '' || json_decode((string)$json, true) === []) { return null; }
        $moved = $move($json);
        if ($moved === null) { return ['order' => null, 'lost' => true]; }
        return $moved === json_decode((string)$json, true) ? null : ['order' => json_encode($moved), 'lost' => false];
    };

    if (arrangementColumnExists($db)) {
        /* @disabled-visible: staff review; the book may still be hidden.
           @deleted-visible: the caller has already refused a removed song.
           @pd-scope-exempt: staff review (review_lyrics_queue), never shown to readers. */
        $s = $db->prepare('SELECT `ArrangementJson` FROM `tblSongs` WHERE `SongId` = ?');
        $s->bind_param('s', $songId);
        $s->execute();
        $plan['main'] = $change($s->get_result()->fetch_row()[0] ?? null);
        $s->close();
    }
    $table = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongArrangements'")->fetch_row();
    if ($table !== null) {
        $s = $db->prepare('SELECT `Id`, `ComponentOrderJson` FROM `tblSongArrangements` WHERE `SongId` = ? FOR UPDATE');
        $s->bind_param('s', $songId);
        $s->execute();
        foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $new = $change($row['ComponentOrderJson']);
            if ($new === null) { continue; }
            /* The column cannot be empty, and deleting the row would lose its name and key: an empty list. */
            $plan['named'][(int)$row['Id']] = ['order' => $new['order'] ?? '[]', 'lost' => $new['lost'], 'was' => (string)$row['ComponentOrderJson']];
        }
        $s->close();
    }
    return $plan;
}

/** ELI5: write what _lyricsQueueRunningOrders() worked out. */
function _lyricsQueueWriteRunningOrders(\mysqli $db, string $songId, array $plan): void
{
    if ($plan['main'] !== null) {
        $order = $plan['main']['order'];
        $s = $db->prepare('UPDATE `tblSongs` SET `ArrangementJson` = ? WHERE `SongId` = ?');
        $s->bind_param('ss', $order, $songId);
        $s->execute();
        $s->close();
    }
    foreach ($plan['named'] as $id => $row) {
        $order = $row['order'];
        $s = $db->prepare('UPDATE `tblSongArrangements` SET `ComponentOrderJson` = CONVERT(? USING utf8mb4) WHERE `Id` = ?');
        $s->bind_param('si', $order, $id);
        $s->execute();
        $s->close();
    }
}

/** ELI5: what is waiting. No words are returned. */
function lyricsQueueList(\mysqli $db, int $userId): array
{
    _lyricsQueueLoad();
    if (!importCorrectionsReady($db)) { return importNotReady(); }
    if (!_lyricsQueueReviewer($db, $userId)) { return _lyricsQueueNotAllowed(); }
    $rule = importCorrectionApprovalRule($db);
    $entries = array_map(static fn(array $row): array => _lyricsQueueDescribe($db, $row, $userId, $rule),
        _lyricsQueueRows($db, LYRICS_QUEUE_PENDING_SQL));
    return importAnswer(200, ['entries' => $entries]);
}

/**
 * ELI5: one entry, with the song's words now and the proposed words.
 *
 * `proposalSha` names the proposal shown; lyricsQueueDecide() needs it back, so
 * nobody answers words they have not seen.
 */
function lyricsQueueGet(\mysqli $db, int $queueId, int $userId): array
{
    _lyricsQueueLoad();
    if (!importCorrectionsReady($db)) { return importNotReady(); }
    if (!_lyricsQueueReviewer($db, $userId)) { return _lyricsQueueNotAllowed(); }
    $row = _lyricsQueueRows($db, 'q.`Id` = ?', 'i', [$queueId])[0] ?? null;
    if ($row === null) { return importRefusal(404, 'no_entry', 'That entry is not in the review list.'); }
    $body = _lyricsQueueDescribe($db, $row, $userId, importCorrectionApprovalRule($db));
    $proposal = _lyricsQueueProposal($db, (int)$row['LyricsId']);
    $body['proposalSha'] = $proposal['sha'] ?? null;
    $body['proposed'] = $proposal['components'] ?? null;
    $body['current'] = ed2_currentComponents($db, (string)$row['SongId']);
    $body['songChanged'] = null;
    $body['sourceClosed'] = null;
    /* So a screen can warn before approving: the stamp stays (D-198). */
    $body['pdConfirmed'] = _lyricsQueuePdConfirmed($db, (string)$row['SongId']);
    if ($body['itemId'] !== null) {
        $itemId = $body['itemId'];
        $s = $db->prepare('SELECT i.`BaseFingerprint`, src.`Kind`, src.`SourceKey` FROM `tblImportItems` i
            JOIN `tblImportSources` src ON src.`Id` = i.`SourceId` WHERE i.`Id` = ?');
        $s->bind_param('i', $itemId);
        $s->execute();
        $item = $s->get_result()->fetch_assoc();
        $s->close();
        $body['songChanged'] = $item['BaseFingerprint'] !== importSongFingerprint($body['current']);
        /* A book that can now only be borrowed is not shown (D-166). */
        if ($item['Kind'] === 'ia' && ($refusal = iaMayShowSaved($db, (string)$item['SourceKey'])) !== null) {
            $body['sourceClosed'] = $refusal;
            $body['proposed'] = null;
        }
    }
    return importAnswer(200, $body);
}

/** How much is attached to a song's sections and lines, to notice a loss. */
function _lyricsQueueAttached(array $components): array
{
    $n = ['chords' => 0, 'lineNotes' => 0, 'languages' => 0, 'sectionNames' => 0];
    $cells = static fn($list): int => count(array_filter((array)$list, static fn($v): bool => $v !== null && $v !== '' && $v !== []));
    foreach ($components as $c) {
        $n['chords'] += $cells($c['chords'] ?? null);
        $n['lineNotes'] += $cells($c['notes'] ?? null);
        $n['languages'] += $cells($c['languages'] ?? null) + $cells([$c['language'] ?? null]);
        $n['sectionNames'] += $cells([$c['label'] ?? null, $c['sourceWorkId'] ?? null]);
    }
    return $n;
}

/**
 * ELI5: answer an entry: approve (the song's words change), refuse, ask for
 * edits, or leave it for later.
 *
 * @param string $decision one of LYRICS_QUEUE_DECISIONS
 * @param ?string $note needed for `rejected` and `needs_edits`
 * @param array{proposalSha?:string,confirmDrop?:bool} $opts `proposalSha` from lyricsQueueGet() is always needed;
 *   `confirmDrop` says the person accepts that the attached details listed by `would_drop_details` will go.
 *   Approving, and that refusal, also answer `pdConfirmed` (D-198).
 */
function lyricsQueueDecide(\mysqli $db, int $queueId, string $decision, ?string $note, int $userId, array $opts = []): array
{
    _lyricsQueueLoad();
    if (!importCorrectionsReady($db)) { return importNotReady(); }
    if (!_lyricsQueueReviewer($db, $userId)) { return _lyricsQueueNotAllowed(); }
    if (!in_array($decision, LYRICS_QUEUE_DECISIONS, true)) {
        return importRefusal(422, 'bad_decision', 'That is not an answer this list knows.');
    }
    $note = _importNote($note);
    if ($note === null && ($decision === 'rejected' || $decision === 'needs_edits')) {
        return importRefusal(422, 'note_required', 'Say what is wrong with this correction.');
    }
    $noEntry = importRefusal(404, 'no_entry', 'That entry is not in the review list.');
    $seen = _lyricsQueueRows($db, 'q.`Id` = ?', 'i', [$queueId])[0] ?? null;
    if ($seen === null) { return $noEntry; }
    $songId = (string)$seen['SongId'];
    /* The inbox item, found by the proposed version even after the entry has been answered. */
    $lyricsId = (int)$seen['LyricsId'];
    $s = $db->prepare('SELECT i.`Id`, src.`Kind`, src.`SourceKey` FROM `tblImportItems` i
        JOIN `tblImportSources` src ON src.`Id` = i.`SourceId` WHERE i.`LyricsId` = ?');
    $s->bind_param('i', $lyricsId);
    $s->execute();
    $link = $s->get_result()->fetch_assoc();
    $s->close();

    $clearedOrders = [];
    if ($decision === 'approved') {
        /* An Archive book is asked about again. It uses the network, so before anything is held (D-166). */
        if ($link !== null && $link['Kind'] === 'ia' && ($refusal = iaMayShowSaved($db, (string)$link['SourceKey'])) !== null) {
            return importRefusal(409, 'source_closed', $refusal);
        }
        /* The copy from before the first change. It runs its own transaction, so it comes first. */
        ed2_ensureBaselineRevision($db, $songId);
    }

    $work = static function (?array $item = null) use ($db, $queueId, $decision, $note, $userId, $opts, $noEntry, &$clearedOrders): array {
        $s = $db->prepare('SELECT * FROM `tblLyricsReviewQueue` WHERE `Id` = ? FOR UPDATE');
        $s->bind_param('i', $queueId);
        $s->execute();
        $entry = $s->get_result()->fetch_assoc();
        $s->close();
        if ($entry === null) { return $noEntry; }
        $lyricsId = (int)$entry['LyricsId'];
        $songId = (string)$entry['SongId'];
        if (!in_array($entry['ReviewDecision'], [null, 'deferred'], true)) {
            if ($entry['ReviewDecision'] !== $decision) {
                return importRefusal(409, 'already_decided', 'This entry has already been answered.', ['decision' => $entry['ReviewDecision']]);
            }
            return importAnswer(200, ['queueId' => $queueId, 'songId' => $songId, 'decision' => $decision, 'alreadyDecided' => true]);
        }
        $s = $db->prepare('SELECT `SubmittedBy` FROM `tblLyrics` WHERE `Id` = ? FOR UPDATE');
        $s->bind_param('i', $lyricsId);
        $s->execute();
        $sender = $s->get_result()->fetch_row()[0] ?? null;
        $s->close();
        $sender = $sender === null ? null : (int)$sender;
        /* Held before any words are read, so what is read below is today's.
           @disabled-visible: staff review; the book may still be hidden.
           @pd-scope-exempt: staff review (review_lyrics_queue), never shown to readers. */
        $s = $db->prepare('SELECT `SongId` FROM `tblSongs` s WHERE s.`SongId` = ? AND ' . songVisibleSql($db, 's') . ' FOR UPDATE');
        $s->bind_param('s', $songId);
        $s->execute();
        $visible = $s->get_result()->fetch_row() !== null;
        $s->close();

        $rule = importCorrectionApprovalRule($db);
        if ($decision === 'approved' && ($why = _lyricsQueueWhyNot($rule, $sender, $userId)) !== null) {
            return importRefusal(403, $why, $why === 'own_correction'
                ? 'This site needs a second administrator to approve a correction you sent.'
                : 'It is not known who sent this correction, and this site needs a second administrator. Refuse it and send it again.');
        }
        $proposal = _lyricsQueueProposal($db, $lyricsId);
        if ($proposal !== null && ($opts['proposalSha'] ?? null) !== $proposal['sha']) {
            return importRefusal(409, 'changed_elsewhere', 'This correction is not the one you were shown. Look at it again.');
        }

        if ($decision === 'approved') {
            if ($item === null || $item['State'] !== 'correction_sent' || (int)$item['LyricsId'] !== $lyricsId || $proposal === null) {
                return importRefusal(409, 'nothing_to_apply', 'There is no proposed version to apply.');
            }
            if (!importSourceIsOpen($db, (int)$item['SourceId'])) {
                return importRefusal(409, 'not_checked', 'Nothing can be approved until the book has been checked.');
            }
            if (!$visible) { return importRefusal(409, 'song_gone', 'That song has been removed.'); }
            $current = ed2_currentComponents($db, $songId);
            if (importSongFingerprint($current) !== $item['BaseFingerprint']) {
                return importRefusal(409, 'song_changed', 'The song has changed since this correction was sent. It needs sending again.');
            }
            ed2_touchRevision($db, $songId, $userId, 'import-before', true, true);
            /* Worked out before the words are written, while the old positions still mean something. */
            $orders = _lyricsQueueRunningOrders($db, $songId, $current, $proposal['components']);
            lyricLinesDroppedDataTally(null, true);
            ed2_persistComponents($db, $songId, $proposal['components']);
            /* Attached to lines that went, plus anything now on fewer lines or sections than before. */
            $lost = lyricLinesDroppedDataTally()['counts'];
            $after = _lyricsQueueAttached(ed2_currentComponents($db, $songId));
            foreach (_lyricsQueueAttached($current) as $key => $had) {
                if ($had > $after[$key]) { $lost[$key] = $had - $after[$key]; }
            }
            if ($orders['main']['lost'] ?? false) { $lost['runningOrder'] = 1; }
            $lostNamed = array_filter($orders['named'], static fn(array $n): bool => $n['lost']);
            $lost['namedRunningOrders'] = count($lostNamed);
            $lost = array_filter($lost);
            if ($lost !== [] && ($opts['confirmDrop'] ?? false) !== true) {
                return importRefusal(409, 'would_drop_details', 'Some details attached to the song would be lost. Confirm to go ahead.',
                    ['wouldDrop' => $lost, 'pdConfirmed' => _lyricsQueuePdConfirmed($db, $songId)]);
            }
            _lyricsQueueWriteRunningOrders($db, $songId, $orders);
            /* The song's copies hold its main running order but not the named ones, so the log keeps those. */
            $clearedOrders = array_map(static fn(array $n): string => $n['was'], $lostNamed);
            ed2_touchRevision($db, $songId, $userId, 'import-correction', true, true);
        }

        /* "deferred" leaves the entry and the inbox item where they are. */
        $s = $db->prepare('UPDATE `tblLyricsReviewQueue` SET `ReviewDecision` = ?, `ReviewedBy` = ?, `ReviewedAt` = UTC_TIMESTAMP(), `ReviewNote` = ? WHERE `Id` = ?');
        $s->bind_param('sisi', $decision, $userId, $note, $queueId);
        $s->execute();
        $s->close();
        $body = ['queueId' => $queueId, 'songId' => $songId, 'decision' => $decision, 'alreadyDecided' => false, 'sentBy' => $sender];
        if ($decision === 'deferred') { return importAnswer(200, $body); }
        if ($decision === 'approved') { $body['pdConfirmed'] = _lyricsQueuePdConfirmed($db, $songId); }

        /* "archived", not "approved": a reader falls back to any approved version of a song. */
        $status = ['approved' => 'archived', 'rejected' => 'rejected', 'needs_edits' => 'draft'][$decision];
        $approvedBy = $decision === 'approved' ? $userId : null;
        $s = $db->prepare('UPDATE `tblLyrics` SET `Status` = ?, `ApprovedBy` = ?, `ApprovedAt` = IF(? IS NULL, NULL, UTC_TIMESTAMP()) WHERE `Id` = ?');
        $s->bind_param('siii', $status, $approvedBy, $approvedBy, $lyricsId);
        $s->execute();
        $s->close();

        if ($item !== null && $item['State'] === 'correction_sent' && (int)$item['LyricsId'] === $lyricsId) {
            $itemId = (int)$item['Id'];
            $approved = $decision === 'approved';
            $state = $approved ? 'corrected' : 'waiting';
            $toSong = $approved ? $songId : null;
            $by = $approved ? $userId : null;
            $s = $db->prepare('UPDATE `tblImportItems` SET `State` = ?, `SongId` = ?, `DecidedBy` = ?, `DecidedAt` = IF(? IS NULL, NULL, UTC_TIMESTAMP()),
                    `DecisionNote` = ?, `Version` = `Version` + 1 WHERE `Id` = ?');
            $s->bind_param('ssiisi', $state, $toSong, $by, $by, $note, $itemId);
            $s->execute();
            $s->close();
            _importEvent($db, $item, $approved ? 'corrected' : 'correction_refused', $state, $userId, $note, $songId);
            $body['itemId'] = $itemId;
        }
        return importAnswer(200, $body);
    };

    $answer = $link === null
        ? importTransaction($db, $work)
        : _importOnItem($db, (int)$link['Id'], static fn(array $item, ?string $abbr): array => $work($item));

    if ($answer['status'] === 200 && !$answer['body']['alreadyDecided']) {
        /* Who sent it and who answered, even when they are the same person (D-185). Ids only. */
        logActivity('lyrics.review.' . $decision, 'song', $songId,
            ['queueId' => $queueId, 'itemId' => $answer['body']['itemId'] ?? null, 'sentBy' => $answer['body']['sentBy'], 'answeredBy' => $userId]
                + ($clearedOrders === [] ? [] : ['clearedNamedOrders' => $clearedOrders]),
            'success', $userId);
    }
    return $answer;
}
