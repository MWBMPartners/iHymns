<?php

declare(strict_types=1);

/**
 * iHymns - tidying Works that were split in two (#2604, D-259)
 * ============================================================================
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: until D-258, a song with both an ISWC and a CCLI number got two Works:
 * an empty "parent" holding the ISWC and a child holding the CCLI number. This
 * file lists them, joins one back into a single Work when asked, and undoes it.
 * Nothing is ever joined on its own.
 *
 * DETAILED: the ONE core behind the "Works split in two" section of
 * /manage/works and the admin_work_pair* API actions (rule #22). The CHILD is
 * kept (songs, medleys and sections already point at it); the parent is retired
 * into tblWorkRedirects with a full copy, so its old address still opens
 * (SongData::getWork()) and the join can be undone. A join or an undo runs in
 * its own transaction with the rows locked, and refuses (never guesses) when a
 * pair no longer qualifies.
 *
 * @see docs/plans/work-from-identifiers.md section 5
 * @see appWeb/.sql/migrate-work-redirects.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'work_admin.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';

/** Has the redirects table been set up on this site? */
function workRedirectsReady(\mysqli $db): bool
{
    return _workAdminTableColumnExists($db, 'tblWorkRedirects', 'OldSlug');
}

/**
 * The kept Work for a retired Work's old address, or null.
 *
 * @param string|int $slugOrId An old slug, old internal id (ILW...) or old number.
 */
function workRedirectTarget(\mysqli $db, string|int $slugOrId): ?int
{
    if (!workRedirectsReady($db)) {
        return null;
    }
    $value = (string)$slugOrId;
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'ilyrics_id.php';
    $il = ilidParse($value);
    if ($il !== null && $il['entityType'] === 'work') {
        $column = 'OldIlId';
        $value  = $il['canonical'];
    } else {
        $column = ctype_digit($value) ? 'OldWorkId' : 'OldSlug';
    }
    $stmt = $db->prepare("SELECT `KeptWorkId` FROM `tblWorkRedirects` WHERE `{$column}` = ? ORDER BY `Id` DESC LIMIT 1");
    $stmt->bind_param('s', $value);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    return $row === null ? null : (int)$row[0];
}

/** One Work row, whole. `$lock` holds it until the transaction ends. */
function _workPairRow(\mysqli $db, int $id, bool $lock = false): ?array
{
    $stmt = $db->prepare('SELECT * FROM `tblWorks` WHERE `Id` = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/** How many rows of `$table` point at this Work through `$columns`. 0 when the table is not there. */
function _workPairCount(\mysqli $db, string $table, array $columns, int $workId): int
{
    if (!_workAdminTableColumnExists($db, $table, $columns[0])) {
        return 0;
    }
    $where = implode(' OR ', array_map(static fn(string $c): string => "`{$c}` = ?", $columns));
    $stmt = $db->prepare("SELECT COUNT(*) FROM `{$table}` WHERE {$where}");
    $values = array_fill(0, count($columns), $workId);
    $stmt->bind_param(str_repeat('i', count($columns)), ...$values);
    $stmt->execute();
    $n = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $n;
}

/**
 * Why this parent and child may NOT be joined. An empty list means the pair is
 * exact: the parent is an empty shell holding only the ISWC.
 *
 * @return list<string> Plain reasons, shown to the curator.
 */
function workPairBlockers(\mysqli $db, array $parent, array $child): array
{
    $text = static fn(array $row, string $key): string => trim((string)($row[$key] ?? ''));
    $pid = (int)$parent['Id'];
    $why = [];

    if ($text($parent, 'Iswc') === '' || $text($parent, 'Ccli') !== '') {
        $why[] = 'The parent work does not hold just an ISWC.';
    }
    if ((int)($child['ParentWorkId'] ?? 0) !== $pid || $text($child, 'Ccli') === '') {
        $why[] = 'The other work is no longer its child with a CCLI number.';
    }
    if ($text($child, 'Iswc') !== '') {
        $why[] = 'The child work has an ISWC of its own.';
    }
    $same = $db->prepare('SELECT COUNT(*) FROM `tblWorks` WHERE `Id` IN (?, ?) AND `Title` = (SELECT `Title` FROM `tblWorks` WHERE `Id` = ?)');
    $cid = (int)$child['Id'];
    $same->bind_param('iii', $pid, $cid, $pid);
    $same->execute();
    if ((int)$same->get_result()->fetch_row()[0] !== 2) {
        $why[] = 'The two works have different titles.';
    }
    $same->close();
    if (_workPairCount($db, 'tblWorks', ['ParentWorkId'], $pid) !== 1) {
        $why[] = 'The parent work has more than one child work.';
    }
    if ($parent['ParentWorkId'] !== null) {
        $why[] = 'The parent work is itself filed under another work.';
    }
    if (_workPairCount($db, 'tblWorkSongs', ['WorkId'], $pid) > 0) {
        $why[] = 'The parent work has songs of its own.';
    }
    if ($text($parent, 'Notes') !== '' && !workNoteIsAutomatic($text($parent, 'Notes'))) {
        $why[] = 'The parent work has notes.';
    }
    if (_workPairCount($db, 'tblWorkExternalLinks', ['WorkId'], $pid) > 0) {
        $why[] = 'The parent work has web links.';
    }
    if ($text($parent, 'MusicBrainzWorkMBID') !== '' || $text($parent, 'Bowi') !== ''
        || _workPairCount($db, 'tblWorkExternalIds', ['WorkId'], $pid) > 0) {
        $why[] = 'The parent work has other identifiers.';
    }
    if (_workPairCount($db, 'tblWorkComponents', ['MedleyWorkId', 'ComponentWorkId'], $pid) > 0
        || _workPairCount($db, 'tblSongComponents', ['SourceWorkId'], $pid) > 0) {
        $why[] = 'The parent work is used by a medley or a song section.';
    }
    /* Every other detail the parent holds must be on the child too, or it would be lost. */
    $skip = ['Id', 'ParentWorkId', 'Iswc', 'Ccli', 'Slug', 'IlId', 'CreatedAt', 'UpdatedAt',
             'Title', 'TitleAsTyped', 'TitleTyped', 'Notes', 'MusicBrainzWorkMBID', 'Bowi'];
    foreach ($parent as $column => $value) {
        if (!in_array($column, $skip, true) && trim((string)$value) !== '' && (string)$value !== (string)($child[$column] ?? '')) {
            $why[] = "The parent work has a detail the child lacks ({$column}).";
        }
    }
    return $why;
}

/** The current state of a kept Work, for "has anything changed since the join?". */
function _workPairUnchanged(array $now, array $after): bool
{
    foreach ($after as $column => $value) {
        if ($column !== 'UpdatedAt' && (string)($now[$column] ?? '') !== (string)$value) {
            return false;
        }
    }
    return true;
}

/**
 * Every pair the screen shows. Counting changes nothing.
 *
 * @return array{ready:bool, exact: list<array>, other: list<array>, joined: list<array>}
 */
function workPairsList(\mysqli $db): array
{
    $out = ['ready' => workAdminReady($db) && workRedirectsReady($db), 'exact' => [], 'other' => [], 'joined' => []];
    if (!workAdminReady($db)) {
        return $out;
    }
    $res = $db->query(
        "SELECT `p`.`Id` AS `ParentId`, `c`.`Id` AS `ChildId`
           FROM `tblWorks` `p` JOIN `tblWorks` `c` ON `c`.`ParentWorkId` = `p`.`Id`
          WHERE `p`.`Iswc` IS NOT NULL AND `p`.`Iswc` <> '' AND (`p`.`Ccli` IS NULL OR `p`.`Ccli` = '')
            AND `c`.`Ccli` IS NOT NULL AND `c`.`Ccli` <> ''
          ORDER BY `p`.`Title`, `p`.`Id`, `c`.`Id`"
    );
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $pair) {
        $parent = _workPairRow($db, (int)$pair['ParentId']);
        $child  = _workPairRow($db, (int)$pair['ChildId']);
        $why    = workPairBlockers($db, $parent, $child);
        $row = [
            'parentId' => (int)$parent['Id'], 'parentTitle' => (string)$parent['Title'],
            'parentSlug' => (string)$parent['Slug'], 'iswc' => (string)$parent['Iswc'],
            'childId' => (int)$child['Id'], 'childTitle' => (string)$child['Title'],
            'childSlug' => (string)$child['Slug'], 'ccli' => (string)$child['Ccli'],
            'reasons' => $why,
        ];
        $out[$why === [] ? 'exact' : 'other'][] = $row;
    }
    if ($out['ready']) {
        $res = $db->query('SELECT `Id`, `OldSlug`, `KeptWorkId`, `RetiredJson`, `KeptStateJson`, `JoinedAt` FROM `tblWorkRedirects` ORDER BY `Id` DESC');
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $r) {
            $now   = _workPairRow($db, (int)$r['KeptWorkId']);
            $state = json_decode((string)$r['KeptStateJson'], true) ?: [];
            $old   = json_decode((string)$r['RetiredJson'], true) ?: [];
            $out['joined'][] = [
                'redirectId' => (int)$r['Id'], 'oldSlug' => (string)$r['OldSlug'], 'oldTitle' => (string)($old['Title'] ?? ''),
                'keptWorkId' => (int)$r['KeptWorkId'], 'keptTitle' => (string)($now['Title'] ?? ''), 'keptSlug' => (string)($now['Slug'] ?? ''),
                'joinedAt' => (string)$r['JoinedAt'],
                'canUndo' => $now !== null && _workPairUnchanged($now, $state['after'] ?? []),
            ];
        }
    }
    return $out;
}

/**
 * Join one exact pair: the child takes the ISWC, the empty parent is retired.
 *
 * @return array{ok:bool, status?:int, reason?:string, error?:string, workId?:int, redirectId?:int}
 */
function workPairJoin(\mysqli $db, int $parentId, int $childId, ?int $userId): array
{
    if (!workAdminReady($db) || !workRedirectsReady($db)) {
        return ['ok' => false, 'status' => 409, 'reason' => 'not_ready', 'error' => 'Run the "Work address redirects" card on the database setup page first.'];
    }
    $db->begin_transaction();
    try {
        /* Parent first: holding it stops a new child, song or link being added to it. */
        $parent = _workPairRow($db, $parentId, true);
        $child  = _workPairRow($db, $childId, true);
        if ($parent === null || $child === null || $parentId === $childId) {
            $db->rollback();
            return ['ok' => false, 'status' => 404, 'reason' => 'not_found', 'error' => 'That pair is no longer there.'];
        }
        $why = workPairBlockers($db, $parent, $child);
        if ($why !== []) {
            $db->rollback();
            return ['ok' => false, 'status' => 409, 'reason' => 'not_exact', 'error' => 'This pair cannot be joined. ' . implode(' ', $why)];
        }

        $stmt = $db->prepare('UPDATE `tblWorks` SET `Iswc` = NULL WHERE `Id` = ?');
        $stmt->bind_param('i', $parentId);
        $stmt->execute();
        $stmt->close();
        $stmt = $db->prepare('UPDATE `tblWorks` SET `Iswc` = ?, `ParentWorkId` = NULL WHERE `Id` = ?');
        $stmt->bind_param('si', $parent['Iswc'], $childId);
        $stmt->execute();
        $stmt->close();

        /* An earlier join that kept the parent now leads to the child. */
        $stmt = $db->prepare('UPDATE `tblWorkRedirects` SET `KeptWorkId` = ? WHERE `KeptWorkId` = ?');
        $stmt->bind_param('ii', $childId, $parentId);
        $stmt->execute();
        $stmt->close();

        $retired = json_encode($parent, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $state   = json_encode(['before' => $child, 'after' => _workPairRow($db, $childId)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $oldSlug = (string)$parent['Slug'];
        $oldIlId = $parent['IlId'] ?? null;
        $stmt = $db->prepare(
            'INSERT INTO `tblWorkRedirects` (`OldWorkId`, `OldSlug`, `OldIlId`, `KeptWorkId`, `RetiredJson`, `KeptStateJson`, `JoinedBy`)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('ississi', $parentId, $oldSlug, $oldIlId, $childId, $retired, $state, $userId);
        $stmt->execute();
        $redirectId = (int)$db->insert_id;
        $stmt->close();

        $stmt = $db->prepare('DELETE FROM `tblWorks` WHERE `Id` = ?');
        $stmt->bind_param('i', $parentId);
        $stmt->execute();
        $stmt->close();

        logActivity('work.pair_join', 'work', (string)$childId, [
            'retiredWorkId' => $parentId, 'retiredSlug' => $oldSlug, 'iswc' => (string)$parent['Iswc'],
        ], 'success', $userId);
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }
    return ['ok' => true, 'workId' => $childId, 'redirectId' => $redirectId];
}

/** Join every pair that is exact now. Each is checked again, and joined on its own. */
function workPairsJoinAll(\mysqli $db, ?int $userId): array
{
    $joined = 0;
    $refused = [];
    foreach (workPairsList($db)['exact'] as $pair) {
        $r = workPairJoin($db, $pair['parentId'], $pair['childId'], $userId);
        if ($r['ok']) {
            $joined++;
        } else {
            $refused[] = $pair['parentTitle'] . ': ' . $r['error'];
        }
    }
    return ['ok' => true, 'joined' => $joined, 'refused' => $refused];
}

/** Put a joined pair back, while the kept Work is still as the join left it. */
function workPairUndo(\mysqli $db, int $redirectId, ?int $userId): array
{
    if (!workAdminReady($db) || !workRedirectsReady($db)) {
        return ['ok' => false, 'status' => 409, 'reason' => 'not_ready', 'error' => 'Run the "Work address redirects" card on the database setup page first.'];
    }
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT * FROM `tblWorkRedirects` WHERE `Id` = ? FOR UPDATE');
        $stmt->bind_param('i', $redirectId);
        $stmt->execute();
        $redirect = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $kept = $redirect ? _workPairRow($db, (int)$redirect['KeptWorkId'], true) : null;
        if ($redirect === null || $kept === null) {
            $db->rollback();
            return ['ok' => false, 'status' => 404, 'reason' => 'not_found', 'error' => 'That join is no longer there.'];
        }
        $state  = json_decode((string)$redirect['KeptStateJson'], true, 512, JSON_THROW_ON_ERROR);
        $parent = json_decode((string)$redirect['RetiredJson'], true, 512, JSON_THROW_ON_ERROR);
        $oldId  = (int)$parent['Id'];
        $taken  = $db->prepare('SELECT 1 FROM `tblWorks` WHERE `Id` = ? OR `Slug` = ? LIMIT 1');
        $taken->bind_param('is', $oldId, $parent['Slug']);
        $taken->execute();
        $inUse = $taken->get_result()->fetch_row() !== null;
        $taken->close();
        if ($inUse || !_workPairUnchanged($kept, $state['after'])) {
            $db->rollback();
            return ['ok' => false, 'status' => 409, 'reason' => 'changed', 'error' => 'The work has changed since it was joined, so it cannot be undone.'];
        }

        $keptId = (int)$kept['Id'];
        $iswc = $state['before']['Iswc'];
        $stmt = $db->prepare('UPDATE `tblWorks` SET `Iswc` = ? WHERE `Id` = ?');
        $stmt->bind_param('si', $iswc, $keptId);
        $stmt->execute();
        $stmt->close();

        /* Only columns the table still has (names from the database, never from the copy alone). */
        $columns = array_values(array_intersect(array_keys($parent), array_keys($kept)));
        $values  = array_map(static fn(string $c) => $parent[$c] === null ? null : (string)$parent[$c], $columns);
        $stmt = $db->prepare('INSERT INTO `tblWorks` (`' . implode('`, `', $columns) . '`) VALUES ('
            . implode(', ', array_fill(0, count($columns), '?')) . ')');
        $stmt->bind_param(str_repeat('s', count($values)), ...$values);
        $stmt->execute();
        $stmt->close();

        $stmt = $db->prepare('UPDATE `tblWorks` SET `ParentWorkId` = ?, `UpdatedAt` = ? WHERE `Id` = ?');
        $before = $state['before'];
        $stmt->bind_param('isi', $before['ParentWorkId'], $before['UpdatedAt'], $keptId);
        $stmt->execute();
        $stmt->close();

        $stmt = $db->prepare('DELETE FROM `tblWorkRedirects` WHERE `Id` = ?');
        $stmt->bind_param('i', $redirectId);
        $stmt->execute();
        $stmt->close();

        logActivity('work.pair_join_undo', 'work', (string)$keptId, ['restoredWorkId' => $oldId], 'success', $userId);
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }
    return ['ok' => true, 'workId' => $keptId, 'restoredWorkId' => $oldId];
}
