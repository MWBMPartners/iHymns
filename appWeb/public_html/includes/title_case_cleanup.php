<?php

declare(strict_types=1);

/**
 * iHymns — tidying the capitals of titles already stored (#2544, D-227, D-032)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * Old titles are never changed by themselves. This lists the ones the Title Case
 * rule would change, and changes only those a person picks. Each change is
 * written down, so a whole batch can be undone.
 *
 * The one core for /manage/data-cleanup and its API twins
 * (admin_title_cleanup*). Gate for both: the `bulk_edit_songs` entitlement.
 * Every change goes into tblTitleCaseChanges (the Title Case database card).
 *
 * A change is "doubtful" (ticked one by one, never by "select all") when the
 * rule is most likely to be wrong:
 *   - an all-capitals title with a "Mc…" name (MCDONALD would become Mcdonald);
 *   - a title that is not in English;
 *   - a work whose songs have different languages;
 *   - a title of one word typed all in small letters ("still").
 * A title with no language set is NOT doubtful for that reason (D-233).
 *
 * @see docs/plans/title-case-song-titles.md section 4
 *
 * @pd-scope-exempt-file: staff-only clean-up of stored titles; never shown to the public
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_title_store.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'title_normalize.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';

/** The group works are listed under: they belong to no songbook. */
const TITLE_CLEANUP_WORKS = 'WORKS';

/** Most rows one request may change. */
const TITLE_CLEANUP_MAX_ITEMS = 500;

/** Has this site run the database card? Without it nothing here may change a title. */
function titleCleanupReady(\mysqli $db): bool
{
    $st = $db->prepare(
        "SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblTitleCaseChanges' LIMIT 1"
    );
    $st->execute();
    $log = $st->get_result()->fetch_row() !== null;
    $st->close();
    return $log && songTitleAsTypedReady($db, 'tblSongs') && songTitleAsTypedReady($db, 'tblSongAlternativeTitles')
        && songTitleAsTypedReady($db, 'tblWorks');
}

/** Why a change needs a person to look at it, or null when it is a clear one. */
function titleCleanupDoubt(string $old, string $language, bool $languageSure = true): ?string
{
    $group = songTitleCaseLanguage($language);
    if (!songTitleCaseUsesEnglish($group)) { return 'Not in English'; }
    $allCapitals = preg_match('/\p{Ll}/u', $old) !== 1;
    if ($allCapitals && preg_match('/(?<!\p{L})MC\p{Lu}{2,}/u', $old) === 1) { return 'May hold a name such as McDonald'; }
    if (preg_match('/\A\p{Ll}[\p{L}\'’]*[.!?]?\z/u', trim($old)) === 1) { return 'One word in small letters'; }
    if (!$languageSure) { return 'Its songs have different languages'; }
    return null;
}

/**
 * The stored rows of one kind, with the songbook and language that apply.
 *
 * @param bool $lock hold the rows (FOR UPDATE) until the caller's transaction ends, so a
 *   save made meanwhile waits instead of being written over
 * @return list<array{kind:string,id:string,songId:string,songbook:string,language:string,sure:bool,title:string}>
 */
function titleCleanupRows(\mysqli $db, string $kind, ?string $id = null, bool $lock = false): array
{
    $visible = songVisibleSql($db, 's');
    /* @disabled-visible: admin clean-up covers every songbook (#1765). */
    $sql = [
        'song' => "SELECT s.SongId AS id, s.SongId AS songId, s.SongbookAbbr AS songbook, s.Language AS language, s.Title AS title
                     FROM tblSongs s WHERE s.TitleAsTyped = 0 AND {$visible}",
        'alt'  => "SELECT a.Id AS id, a.SongId AS songId, s.SongbookAbbr AS songbook, COALESCE(NULLIF(a.Language, ''), s.Language) AS language, a.Title AS title
                     FROM tblSongAlternativeTitles a JOIN tblSongs s ON s.SongId = a.SongId
                    WHERE a.TitleAsTyped = 0 AND {$visible}",
        'work' => "SELECT w.Id AS id, '' AS songId, '" . TITLE_CLEANUP_WORKS . "' AS songbook,
                          (SELECT GROUP_CONCAT(DISTINCT COALESCE(s.Language, '')) FROM tblWorkSongs ws JOIN tblSongs s ON s.SongId = ws.SongId
                            WHERE ws.WorkId = w.Id AND {$visible}) AS language, w.Title AS title
                     FROM tblWorks w WHERE w.TitleAsTyped = 0",
    ][$kind] ?? null;
    if ($sql === null) { return []; }
    if ($id !== null) {
        $sql .= ' AND ' . ['song' => 's.SongId', 'alt' => 'a.Id', 'work' => 'w.Id'][$kind] . ' = ?';
    }
    if ($lock) { $sql .= ' FOR UPDATE'; }
    $st = $db->prepare($sql);
    if ($id !== null) { $st->bind_param('s', $id); }
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        /* A work has no language of its own: it is worked out from its songs'. */
        $languages = explode(',', (string)($row['language'] ?? ''));
        $of = $kind === 'work' ? songWorkLanguageFrom($languages)
            : ['language' => (string)($row['language'] ?? ''), 'sure' => true];
        /* D-233: songs with no language at all are not a reason to doubt. */
        if ($kind === 'work' && !$of['sure']
            && array_filter($languages, static fn(string $l): bool => songTitleCaseLanguage($l) !== IHYMNS_LANGUAGE_UNKNOWN) === []) {
            $of['sure'] = true;
        }
        $out[] = ['kind' => $kind, 'id' => (string)$row['id'], 'songId' => (string)$row['songId'], 'songbook' => (string)$row['songbook'],
            'language' => $of['language'], 'sure' => $of['sure'], 'title' => (string)$row['title']];
    }
    $st->close();
    return $out;
}

/**
 * Every stored title the rule would change. Reads only.
 *
 * @return list<array{kind:string,id:string,songbook:string,language:string,old:string,new:string,doubt:?string,check:string}>
 */
function titleCleanupList(\mysqli $db, ?string $songbook = null): array
{
    $out = [];
    foreach (['song', 'alt', 'work'] as $kind) {
        foreach (titleCleanupRows($db, $kind) as $row) {
            if ($songbook !== null && strcasecmp($row['songbook'], $songbook) !== 0) { continue; }
            $new = songTitleCase($row['title'], $row['language']);
            if ($new === $row['title']) { continue; }
            $out[] = ['kind' => $kind, 'id' => $row['id'], 'songbook' => $row['songbook'], 'language' => $row['language'],
                'old' => $row['title'], 'new' => $new, 'doubt' => titleCleanupDoubt($row['title'], $row['language'], $row['sure']),
                'check' => md5($row['title'])];
        }
    }
    usort($out, static fn(array $a, array $b): int => [$a['songbook'], $a['old'], $a['id']] <=> [$b['songbook'], $b['old'], $b['id']]);
    return $out;
}

/**
 * How many clear and doubtful changes there are, by songbook and language.
 *
 * @param list<array<string,mixed>> $list from titleCleanupList()
 * @return list<array{songbook:string,language:string,clear:int,doubtful:int}>
 */
function titleCleanupCounts(array $list): array
{
    $out = [];
    foreach ($list as $row) {
        $key = $row['songbook'] . "\n" . $row['language'];
        $out[$key] ??= ['songbook' => $row['songbook'], 'language' => $row['language'], 'clear' => 0, 'doubtful' => 0];
        $out[$key][$row['doubt'] === null ? 'clear' : 'doubtful']++;
    }
    ksort($out);
    return array_values($out);
}

/**
 * Check a request's picked rows. Each names what it saw (`check` = md5 of the old title).
 *
 * @return list<array{kind:string,id:string,check:string}>|null null when the request is not readable
 */
function titleCleanupItems(mixed $items): ?array
{
    if (!is_array($items) || $items === [] || count($items) > TITLE_CLEANUP_MAX_ITEMS) { return null; }
    $out = [];
    foreach ($items as $item) {
        /* The page posts "kind|id|check"; the API sends objects. */
        if (is_string($item)) { $item = array_combine(['kind', 'id', 'check'], array_pad(explode('|', $item, 3), 3, '')); }
        if (!is_array($item) || !in_array($item['kind'] ?? null, ['song', 'alt', 'work'], true)
            || !is_scalar($item['id'] ?? null) || !is_string($item['check'] ?? null)) { return null; }
        $out[] = ['kind' => $item['kind'], 'id' => (string)$item['id'], 'check' => $item['check']];
    }
    return $out;
}

/**
 * Keep the wording a title had before it was changed here, unless wording already
 * kept for it can still be trusted (D-232). Does nothing without the column.
 */
function titleCleanupKeepTyped(\mysqli $db, string $kind, string $id, string $old): void
{
    $table = ['song' => 'tblSongs', 'alt' => 'tblSongAlternativeTitles', 'work' => 'tblWorks'][$kind];
    if (!songTitleTypedReady($db, $table)) { return; }
    $key = SONG_TITLE_TABLES[$table];
    /* @deleted-visible: the row the caller has just changed, by its key. */
    /* @disabled-visible: admin clean-up (#1765). */
    $st = $db->prepare("SELECT `TitleTyped` FROM `{$table}` WHERE `{$key}` = ?");
    $st->bind_param('s', $id);
    $st->execute();
    $typed = $st->get_result()->fetch_row()[0] ?? null;
    $st->close();
    songTitleSetTyped($db, $table, $id, songTitleTrustedTyped($typed, $old) ?? $old);
}

/**
 * Change the picked titles of ONE songbook (or the works). The person types the
 * songbook's abbreviation to confirm.
 *
 * A title whose new form another title of the same song already has is left as it
 * is and named in `clashes`; the rest of the batch still goes through.
 *
 * @return array{ok:bool,status:int,error?:string,reason?:string,batch?:string,changed?:int,skipped?:int,
 *   clashes?:list<array{songId:string,title:string,new:string}>}
 */
function titleCleanupApply(\mysqli $db, mixed $items, string $songbook, string $confirm, ?int $userId): array
{
    if (!titleCleanupReady($db)) {
        return ['ok' => false, 'status' => 409, 'reason' => 'not_migrated', 'error' => 'Run the "Title Case song titles" card on Database setup first.'];
    }
    $items = titleCleanupItems($items);
    $songbook = trim($songbook);
    if ($items === null || $songbook === '') {
        return ['ok' => false, 'status' => 400, 'reason' => 'items_invalid', 'error' => 'Choose between 1 and ' . TITLE_CLEANUP_MAX_ITEMS . ' titles in one songbook.'];
    }
    if (strcasecmp(trim($confirm), $songbook) !== 0) {
        return ['ok' => false, 'status' => 422, 'reason' => 'confirm_mismatch', 'error' => "Type {$songbook} to confirm."];
    }
    $batch = bin2hex(random_bytes(16));
    $changed = 0; $skipped = 0; $clashes = [];
    $db->begin_transaction();
    try {
        $log = $db->prepare('INSERT INTO `tblTitleCaseChanges` (`Batch`, `Kind`, `RecordId`, `OldTitle`, `NewTitle`, `ChangedBy`) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($items as $item) {
            /* Read with a lock: a save made since the list was shown is either seen here, or waits for us. */
            $row = titleCleanupRows($db, $item['kind'], $item['id'], true)[0] ?? null;
            /* Gone, ticked "as typed", in another book, or edited since it was shown: left alone. */
            if ($row === null || strcasecmp($row['songbook'], $songbook) !== 0 || md5($row['title']) !== $item['check']) { $skipped++; continue; }
            $new = songTitleCase($row['title'], $row['language']);
            if ($new === $row['title']) { $skipped++; continue; }
            try {
                titleCleanupWrite($db, $item['kind'], $item['id'], $new);
                titleCleanupKeepTyped($db, $item['kind'], $item['id'], $row['title']);
            } catch (\mysqli_sql_exception $e) {
                /* 1062 = "that already exists". Only that one statement is undone; anything else ends the batch. */
                if ($e->getCode() !== 1062) { throw $e; }
                $clashes[] = ['songId' => $row['songId'], 'title' => $row['title'], 'new' => $new];
                continue;
            }
            $log->bind_param('sssssi', $batch, $item['kind'], $item['id'], $row['title'], $new, $userId);
            $log->execute();
            $changed++;
        }
        $log->close();
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }
    if ($changed > 0 && function_exists('logActivity')) {
        logActivity('song.title_case.batch', 'songbook', $songbook, ['batch' => $batch, 'changed' => $changed, 'skipped' => $skipped, 'clashes' => count($clashes)]);
    }
    return ['ok' => true, 'status' => 200, 'batch' => $changed > 0 ? $batch : '', 'changed' => $changed, 'skipped' => $skipped, 'clashes' => $clashes];
}

/**
 * "Keep as it is": tick the picked titles so they are not listed again.
 *
 * @return array{ok:bool,status:int,error?:string,reason?:string,kept?:int}
 */
function titleCleanupKeep(\mysqli $db, mixed $items): array
{
    if (!titleCleanupReady($db)) {
        return ['ok' => false, 'status' => 409, 'reason' => 'not_migrated', 'error' => 'Run the "Title Case song titles" card on Database setup first.'];
    }
    $items = titleCleanupItems($items);
    if ($items === null) {
        return ['ok' => false, 'status' => 400, 'reason' => 'items_invalid', 'error' => 'Choose between 1 and ' . TITLE_CLEANUP_MAX_ITEMS . ' titles.'];
    }
    $kept = 0;
    $db->begin_transaction();
    try {
        foreach ($items as $item) {
            /* Locked, so the title ticked is the title the person saw. */
            $row = titleCleanupRows($db, $item['kind'], $item['id'], true)[0] ?? null;
            if ($row === null || md5($row['title']) !== $item['check']) { continue; }
            $table = ['song' => 'tblSongs', 'alt' => 'tblSongAlternativeTitles', 'work' => 'tblWorks'][$item['kind']];
            songTitleSetAsTyped($db, $table, $item['id'], true);
            $kept++;
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }
    if ($kept > 0 && function_exists('logActivity')) {
        logActivity('song.title_case.keep', 'song', '', ['kept' => $kept]);
    }
    return ['ok' => true, 'status' => 200, 'kept' => $kept];
}

/**
 * Put a batch back. Left as they are now: a title edited since the batch
 * (`leftAlone`), one that can no longer be found, because the song moved to
 * another songbook or the record was removed (`notFound`), and one whose old form
 * another title of the same song now has (`clashed`).
 *
 * @return array{ok:bool,status:int,error?:string,reason?:string,restored?:int,leftAlone?:int,notFound?:int,clashed?:int}
 */
function titleCleanupUndo(\mysqli $db, string $batch): array
{
    if (!titleCleanupReady($db)) {
        return ['ok' => false, 'status' => 409, 'reason' => 'not_migrated', 'error' => 'Run the "Title Case song titles" card on Database setup first.'];
    }
    $restored = 0; $left = 0; $gone = 0; $clashed = 0;
    $db->begin_transaction();
    try {
        $st = $db->prepare('SELECT `Id`, `Kind`, `RecordId`, `OldTitle`, `NewTitle` FROM `tblTitleCaseChanges` WHERE `Batch` = ? AND `UndoneAt` IS NULL ORDER BY `Id` DESC FOR UPDATE');
        $st->bind_param('s', $batch);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        if ($rows === []) {
            $db->rollback();
            return ['ok' => false, 'status' => 404, 'reason' => 'batch_not_found', 'error' => 'There is nothing left to undo in that batch.'];
        }
        $done = $db->prepare('UPDATE `tblTitleCaseChanges` SET `UndoneAt` = UTC_TIMESTAMP() WHERE `Id` = ?');
        foreach ($rows as $change) {
            $table = ['song' => 'tblSongs', 'alt' => 'tblSongAlternativeTitles', 'work' => 'tblWorks'][$change['Kind']] ?? null;
            if ($table === null) { continue; }
            $key = SONG_TITLE_TABLES[$table];
            /* @deleted-visible: a song hidden since the batch still gets its own title back. */
            /* @disabled-visible: admin clean-up (#1765). */
            $now = $db->prepare("SELECT `Title` FROM `{$table}` WHERE `{$key}` = ? FOR UPDATE");
            $now->bind_param('s', $change['RecordId']);
            $now->execute();
            $current = $now->get_result()->fetch_row();
            $now->close();
            /* Compared byte for byte: a change of capitals alone is still an edit. */
            if ($current === null) { $gone++; continue; }
            if ((string)$current[0] !== (string)$change['NewTitle']) { $left++; continue; }
            try {
                titleCleanupWrite($db, (string)$change['Kind'], (string)$change['RecordId'], (string)$change['OldTitle']);
            } catch (\mysqli_sql_exception $e) {
                if ($e->getCode() !== 1062) { throw $e; }
                $clashed++;
                continue;
            }
            $done->bind_param('i', $change['Id']);
            $done->execute();
            $restored++;
        }
        $done->close();
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }
    if (function_exists('logActivity')) {
        logActivity('song.title_case.undo', 'songbook', '', ['batch' => $batch, 'restored' => $restored, 'leftAlone' => $left, 'notFound' => $gone, 'clashed' => $clashed]);
    }
    return ['ok' => true, 'status' => 200, 'restored' => $restored, 'leftAlone' => $left, 'notFound' => $gone, 'clashed' => $clashed];
}

/**
 * The batches made so far, newest first.
 *
 * `restorable` is how many an Undo would put back now: not yet put back, still
 * there, and still exactly as the batch left them.
 *
 * @return list<array{batch:string,changedAt:string,titles:int,undone:int,restorable:int,by:string}>
 */
function titleCleanupBatches(\mysqli $db, int $limit = 20): array
{
    if (!titleCleanupReady($db)) { return []; }
    /* @deleted-visible: the same rows titleCleanupUndo() would put back, hidden songs included. */
    /* @disabled-visible: admin clean-up (#1765). */
    $st = $db->prepare(
        "SELECT c.`Batch`, MIN(c.`ChangedAt`) AS ChangedAt, COUNT(*) AS Titles, COUNT(c.`UndoneAt`) AS Undone, MAX(u.`Username`) AS ByName,
                SUM(c.`UndoneAt` IS NULL AND CASE c.`Kind`
                    WHEN 'song' THEN EXISTS (SELECT 1 FROM `tblSongs` s WHERE s.`SongId` = c.`RecordId` AND BINARY s.`Title` = BINARY c.`NewTitle`)
                    WHEN 'alt'  THEN EXISTS (SELECT 1 FROM `tblSongAlternativeTitles` a WHERE a.`Id` = c.`RecordId` AND BINARY a.`Title` = BINARY c.`NewTitle`)
                    ELSE EXISTS (SELECT 1 FROM `tblWorks` w WHERE w.`Id` = c.`RecordId` AND BINARY w.`Title` = BINARY c.`NewTitle`)
                END) AS Restorable
           FROM `tblTitleCaseChanges` c LEFT JOIN `tblUsers` u ON u.`Id` = c.`ChangedBy`
          GROUP BY c.`Batch` ORDER BY MIN(c.`Id`) DESC LIMIT ?"
    );
    $st->bind_param('i', $limit);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[] = ['batch' => (string)$r['Batch'], 'changedAt' => (string)$r['ChangedAt'], 'titles' => (int)$r['Titles'],
            'undone' => (int)$r['Undone'], 'restorable' => (int)$r['Restorable'], 'by' => (string)($r['ByName'] ?? '')];
    }
    $st->close();
    return $out;
}
