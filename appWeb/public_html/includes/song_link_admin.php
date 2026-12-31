<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: staff song-link administration (#2280). */

/**
 * iHymns — per-song counterpart-link write core (API-coverage Batch 5, A10,
 * `.claude/api-coverage-2026-08-28.md` §4.3/§9).
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * The one place songs are linked as "the same hymn": add a pair, link a
 * ticked set, join two groups, or take a song out of its group.
 *
 * DETAILED — ONE CORE (#2441 step 3, rule #22)
 * ---------------------------------------------------------------------------
 * Every person-driven write to `tblSongLinks` is here: the editor API
 * (`manage/editor/api2.php` `song_link_add` / `song_link_remove`), the
 * duplicate-songs page (link a ticked set, unlink one) and `api.php`'s
 * `admin_song_link` / `admin_song_unlink`. The callers keep their own
 * permission checks and activity-log lines. The automatic hard-id linker
 * (`includes/tools/auto-link-hard-id-counterparts.php`) writes its own rows.
 *
 * Not here: api2.php's `song_link_suggestions` (read) and
 * `song_link_suggestion_dismiss`.
 *
 * Direct access is blocked (the same guard every other includes/*.php
 * helper carries).
 *
 * @see appWeb/public_html/manage/editor/api2.php        song_link_add / song_link_remove
 * @see appWeb/public_html/manage/duplicate-songs.php    link and unlink
 * @see appWeb/public_html/api.php                        admin_song_link / admin_song_unlink
 * @see .claude/api-coverage-2026-08-28.md §4.3/§9 A10     the plan this implements
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php'; /* songVisibleSql() */

/**
 * The refusal for a link that would put two songs of one songbook into one
 * counterpart group, or null when there is none (D-193, #2441).
 *
 * ELI5: "counterpart" means the same hymn in ANOTHER songbook.
 *
 * DETAILED: every write that links asks here before it writes. It looks at the
 * group that WOULD result: the chosen songs plus every member of the groups they
 * are in. Only pairs the link would newly bring together count, so two songs of
 * one book that were linked before this rule stay as they are and their group
 * can still gain a song from another book. A removed song still counts, so that
 * restoring it cannot bring back such a pair.
 *
 * @param list<string> $ids
 * @return array{ok:false,status:int,reason:string,songbook:string,error:string}|null
 *   `songbook` names the book, so a screen need not read it out of the sentence.
 */
function songLinkSameBookRefusal(\mysqli $db, array $ids): ?array
{
    $ids = array_values(array_unique(array_map('strval', $ids)));
    if (count($ids) < 2) { return null; }
    $read = static function (string $sql, array $args, string $type) use ($db): array {
        $st = $db->prepare($sql);
        $st->bind_param(str_repeat($type, count($args)), ...$args);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_NUM);
        $st->close();
        return $rows;
    };
    $ph = static fn(array $list): string => implode(',', array_fill(0, count($list), '?'));
    $groupOf = [];
    foreach ($read('SELECT SongId, GroupId FROM tblSongLinks WHERE SongId IN (' . $ph($ids) . ')', $ids, 's') as [$id, $g]) {
        $groupOf[(string)$id] = (int)$g;
    }
    $groups = array_values(array_unique($groupOf));
    if ($groups !== []) {
        foreach ($read('SELECT SongId, GroupId FROM tblSongLinks WHERE GroupId IN (' . $ph($groups) . ')', $groups, 'i') as [$id, $g]) {
            $groupOf[(string)$id] = (int)$g;
        }
    }
    $all = array_values(array_unique(array_merge($ids, array_map('strval', array_keys($groupOf)))));
    $byBook = [];
    /* @disabled-visible: admin surface (#1765) — songs in a disabled songbook can still be linked.
       @deleted-visible: a removed song in a group still counts, so restoring it cannot bring back a same-book pair. */
    foreach ($read('SELECT SongId, SongbookAbbr FROM tblSongs WHERE SongId IN (' . $ph($all) . ') ORDER BY SongId', $all, 's') as [$id, $book]) {
        $id = (string)$id;
        $side = isset($groupOf[$id]) ? 'g' . $groupOf[$id] : $id;   /* already together, or on its own */
        foreach ($byBook[(string)$book] ?? [] as $other => $otherSide) {
            if ($side !== $otherSide) {
                return ['ok' => false, 'status' => 422, 'reason' => 'same_songbook', 'songbook' => (string)$book, 'error' =>
                    "Not linked: {$other} and {$id} are in the same songbook ({$book}). Counterparts are the same hymn in different songbooks. "
                    . 'If they are one song, merge them; if not, dismiss the match.'];
            }
        }
        $byBook[(string)$book][$id] = $side;
    }
    return null;
}

/**
 * Each id as the database writes it, each song once. The database takes an id
 * in any case, but the maps built from its answers do not. An id it does not
 * know is left as given.
 *
 * @return list<string>
 */
function songLinkStoredIds(\mysqli $db, array $ids): array
{
    $ids = array_values(array_map(static fn($i): string => trim((string)$i), $ids));
    if ($ids === []) { return []; }
    /* @deleted-visible: spelling only; each caller decides which songs it may use. */
    /* @disabled-visible: admin surface (#1765). */
    $st = $db->prepare('SELECT SongId FROM tblSongs WHERE SongId IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->bind_param(str_repeat('s', count($ids)), ...$ids);
    $st->execute();
    $stored = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_NUM) as [$id]) { $stored[mb_strtolower((string)$id)] = (string)$id; }
    $st->close();
    return array_values(array_unique(array_map(static fn(string $i): string => $stored[mb_strtolower($i)] ?? $i, $ids)));
}

/** The chosen songs and every song in their groups. Read BEFORE the transaction, for songLinkLock(). */
function songLinkGroupMates(\mysqli $db, array $ids): array
{
    $st = $db->prepare('SELECT l.SongId FROM tblSongLinks mine JOIN tblSongLinks l ON l.GroupId = mine.GroupId
                         WHERE mine.SongId IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->bind_param(str_repeat('s', count($ids)), ...$ids);
    $st->execute();
    $mates = array_column($st->get_result()->fetch_all(MYSQLI_NUM), 0);
    $st->close();
    return array_values(array_unique(array_merge($ids, array_map('strval', $mates))));
}

/**
 * Lock these songs, in SongId order, so that two linkings touching one group
 * take turns: whatever is read afterwards, the same-songbook check included,
 * sees what the first one wrote. The caller owns the transaction and must not
 * have read anything in it yet. The same order as linkedDetailsLock().
 */
function songLinkLock(\mysqli $db, array $ids): void
{
    /* @deleted-visible: a lock by direct id, staff write path (#1694). */
    /* @disabled-visible: same reasoning, one predicate over (#1765). */
    $st = $db->prepare('SELECT SongId FROM tblSongs WHERE SongId IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY SongId FOR UPDATE');
    $st->bind_param(str_repeat('s', count($ids)), ...$ids);
    $st->execute();
    $st->get_result()->free();
    $st->close();
}

/**
 * A new group number is MAX(GroupId)+1, so every linking that can make one takes
 * turns: one named lock per database, taken BEFORE the transaction (so before any
 * row lock) and given back after it has committed or rolled back. The automatic
 * linker takes it too.
 *
 * @link https://dev.mysql.com/doc/refman/8.0/en/locking-functions.html#function_get-lock
 */
function songLinkNumberLock(\mysqli $db): bool
{
    $wait = defined('SONG_LINK_NUMBER_WAIT') ? (int)SONG_LINK_NUMBER_WAIT : 15;
    $st = $db->prepare("SELECT GET_LOCK(CONCAT('songlinkgroup:', MD5(DATABASE())), ?)");
    $st->bind_param('i', $wait);
    $st->execute();
    $got = (int)($st->get_result()->fetch_row()[0] ?? 0);
    $st->close();
    return $got === 1;
}

/** Give the turn back. */
function songLinkNumberUnlock(\mysqli $db): void
{
    $db->query("SELECT RELEASE_LOCK(CONCAT('songlinkgroup:', MD5(DATABASE())))")->free();
}

/** The answer when the turn did not come. */
function songLinkBusy(): array
{
    return ['ok' => false, 'status' => 503, 'reason' => 'busy', 'error' => 'Other songs are being linked just now. Nothing was linked. Try again.'];
}

/**
 * iHymns — link two songs as cross-book counterparts (first ported from v1
 * api.php's add_song_link).
 *
 * Group-merge semantics:
 *   - neither song grouped   -> mint a new GroupId, add both
 *   - exactly one grouped    -> add the other to it
 *   - both in the SAME group -> no-op (note refreshed if supplied)
 *   - both in DIFFERENT groups -> refuse (409 — the STATUS is the contract,
 *     rule #35, not the sentence)
 *
 * @return array{ok:bool,status?:int,error?:string,groupId?:int,noop?:bool,created?:bool,extended?:bool}
 *   On success the shape is exactly what a caller should echo back
 *   verbatim as the response body (api2.php sends it as it is).
 */
function songLinkAdd(\mysqli $db, string $srcId, string $tgtId, string $note, ?int $createdBy): array
{
    /* @disabled-visible: admin editor API (#1765) — cross-book link write;
       either song may live in a disabled songbook and still be fully
       linkable. */
    $srcId = trim($srcId);
    $tgtId = trim($tgtId);
    $note  = trim($note);
    if ($srcId === '' || $tgtId === '') {
        return ['ok' => false, 'status' => 400, 'error' => 'sourceSongId and targetSongId are required.'];
    }
    if (mb_strtolower($srcId) === mb_strtolower($tgtId)) {
        return ['ok' => false, 'status' => 400, 'error' => 'A song cannot be linked to itself.'];
    }
    [$srcId, $tgtId] = songLinkStoredIds($db, [$srcId, $tgtId]);

    if (!songLinkNumberLock($db)) { return songLinkBusy(); }
    try {
        $mates = songLinkGroupMates($db, [$srcId, $tgtId]);
        $db->begin_transaction();
        /* Read, decide and write under the lock, so no other linking can change the answer in between. */
        songLinkLock($db, $mates);

        /* Both songs must exist AND be visible (#1694: a hidden song cannot be linked to).
           Asked after the lock, so one removed while waiting is seen. */
        $probe = $db->prepare(
            'SELECT SongId FROM tblSongs WHERE SongId IN (?, ?) AND ' . songVisibleSql($db, '')
        );
        $probe->bind_param('ss', $srcId, $tgtId);
        $probe->execute();
        $found = $probe->get_result()->num_rows;
        $probe->close();
        if ($found < 2) {
            $db->rollback();
            return ['ok' => false, 'status' => 404, 'error' => 'One or both songs were not found.'];
        }
        $lookup = $db->prepare('SELECT SongId, GroupId FROM tblSongLinks WHERE SongId IN (?, ?)');
        $lookup->bind_param('ss', $srcId, $tgtId);
        $lookup->execute();
        $existing = [];
        $res = $lookup->get_result();
        while ($r = $res->fetch_assoc()) { $existing[$r['SongId']] = (int)$r['GroupId']; }
        $lookup->close();

        $srcGroup = $existing[$srcId] ?? 0;
        $tgtGroup = $existing[$tgtId] ?? 0;

        if ($srcGroup > 0 && $tgtGroup > 0 && $srcGroup === $tgtGroup) {
            if ($note !== '') {
                $upd = $db->prepare('UPDATE tblSongLinks SET Note = ? WHERE SongId = ?');
                $upd->bind_param('ss', $note, $tgtId);
                $upd->execute();
                $upd->close();
            }
            $db->commit();
            return ['ok' => true, 'groupId' => $srcGroup, 'noop' => true];
        }
        if ($srcGroup > 0 && $tgtGroup > 0) {
            /* Different groups. The 409 status IS the contract (rule #35). */
            $db->rollback();
            return ['ok' => false, 'status' => 409, 'error' =>
                'Both songs are already in different counterpart groups. Unlink one before linking, or use the merge tool.'];
        }
        if (($refusal = songLinkSameBookRefusal($db, [$srcId, $tgtId])) !== null) {
            $db->rollback();
            return $refusal;
        }

        if ($srcGroup === 0 && $tgtGroup === 0) {
            /* Neither grouped — mint a new GroupId. songLinkNumberLock() stops
               two linkings taking the same one. */
            $r = $db->query('SELECT COALESCE(MAX(GroupId), 0) + 1 AS NextId FROM tblSongLinks');
            $newGroup = $r ? (int)$r->fetch_assoc()['NextId'] : 1;
            if ($r) { $r->close(); }

            $ins = $db->prepare(
                'INSERT INTO tblSongLinks (GroupId, SongId, Note, CreatedBy)
                 VALUES (?, ?, ?, ?), (?, ?, ?, ?)'
            );
            $emptyNote = '';
            /* 'issiissi' = i,s,s,i,i,s,s,i — note stays 's', createdBy stays
               'i' for BOTH value tuples. (v1's api.php:561 bound this same
               8-value pair as 'issiisis', a positional type-string
               transposition that silently coerced a curator-typed note to
               the string "0" on every brand-new counterpart group — fixed
               when this was first ported into api2.php, kept fixed here.) */
            $ins->bind_param(
                'issiissi',
                $newGroup, $srcId, $emptyNote, $createdBy,
                $newGroup, $tgtId, $note,      $createdBy
            );
            $ins->execute();
            $ins->close();
            $groupId = $newGroup;
            $extra   = ['created' => true];
        } else {
            /* Exactly one side already grouped — extend it. */
            $joinGroup = $srcGroup > 0 ? $srcGroup : $tgtGroup;
            $newSongId = $srcGroup > 0 ? $tgtId    : $srcId;
            $ins = $db->prepare(
                'INSERT INTO tblSongLinks (GroupId, SongId, Note, CreatedBy)
                 VALUES (?, ?, ?, ?)'
            );
            $ins->bind_param('issi', $joinGroup, $newSongId, $note, $createdBy);
            $ins->execute();
            $ins->close();
            $groupId = $joinGroup;
            $extra   = ['extended' => true];
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    } finally {
        songLinkNumberUnlock($db);
    }

    return ['ok' => true, 'groupId' => $groupId] + $extra;
}

/**
 * iHymns — drop ONE song from its counterpart group.
 *
 * A resulting group of <2 members is meaningless, so it's cleaned up too.
 * Already-gone -> {ok:true, deleted:0} (a double-click on Unlink must not
 * surface a spurious error), NOT a 404.
 *
 * @param int|null    $id     tblSongLinks.Id — takes priority over $songId
 *                             when both are given (matches api2's `id?:
 *                             songId?` either-identifier contract).
 * @param string|null $songId tblSongLinks.SongId.
 * @return array{ok:bool,status?:int,error?:string,deleted?:int,groupId?:int}
 *   `groupId` (present only when a row was actually found, deleted or not)
 *   is carried so a caller's own logActivity() can report it exactly as
 *   both original call sites always did.
 */
function songLinkRemove(\mysqli $db, ?int $id, ?string $songId): array
{
    $songId = $songId !== null ? trim($songId) : null;
    $hasId     = $id !== null && $id > 0;
    $hasSongId = $songId !== null && $songId !== '';
    if (!$hasId && !$hasSongId) {
        return ['ok' => false, 'status' => 400, 'error' => 'id or songId is required.'];
    }

    if ($hasId) {
        $stmt = $db->prepare('SELECT Id, GroupId FROM tblSongLinks WHERE Id = ?');
        $stmt->bind_param('i', $id);
    } else {
        $stmt = $db->prepare('SELECT Id, GroupId FROM tblSongLinks WHERE SongId = ?');
        $stmt->bind_param('s', $songId);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return ['ok' => true, 'deleted' => 0];
    }

    $groupId = (int)$row['GroupId'];
    $rowId   = (int)$row['Id'];

    $db->begin_transaction();
    try {
        $del = $db->prepare('DELETE FROM tblSongLinks WHERE Id = ?');
        $del->bind_param('i', $rowId);
        $del->execute();
        $deleted = $del->affected_rows;
        $del->close();

        /* Fewer than two members left in the group? Drop the remainder —
           a singleton group is meaningless. */
        $r = $db->prepare('SELECT COUNT(*) AS n FROM tblSongLinks WHERE GroupId = ?');
        $r->bind_param('i', $groupId);
        $r->execute();
        $remaining = (int)$r->get_result()->fetch_assoc()['n'];
        $r->close();
        if ($remaining < 2) {
            $cleanup = $db->prepare('DELETE FROM tblSongLinks WHERE GroupId = ?');
            $cleanup->bind_param('i', $groupId);
            $cleanup->execute();
            $cleanup->close();
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }

    return ['ok' => true, 'deleted' => (int)$deleted, 'groupId' => $groupId];
}

/**
 * The chosen songs' current groups. Answers 404 for a song that does not exist
 * or has been removed, so nothing is linked to it (#1694).
 *
 * @return array{ok:bool,status?:int,error?:string,member?:array<string,int>}
 */
function songLinkMembership(\mysqli $db, array $ids): array
{
    $ph    = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('s', count($ids));

    /* @disabled-visible: admin surface (#1765) — songs in a disabled songbook can still be linked. */
    $chk = $db->prepare("SELECT SongId FROM tblSongs WHERE SongId IN ($ph) AND " . songVisibleSql($db, ''));
    $chk->bind_param($types, ...$ids);
    $chk->execute();
    $exist = [];
    $r = $chk->get_result();
    while ($row = $r->fetch_assoc()) { $exist[(string)$row['SongId']] = true; }
    $chk->close();
    foreach ($ids as $id) {
        if (!isset($exist[$id])) {
            return ['ok' => false, 'status' => 404, 'error' => "Song not found: {$id}"];
        }
    }

    $lk = $db->prepare("SELECT SongId, GroupId FROM tblSongLinks WHERE SongId IN ($ph)");
    $lk->bind_param($types, ...$ids);
    $lk->execute();
    $member = [];
    $r = $lk->get_result();
    while ($row = $r->fetch_assoc()) { $member[(string)$row['SongId']] = (int)$row['GroupId']; }
    $lk->close();

    return ['ok' => true, 'member' => $member];
}

/** Add songs that are in no group to $groupId. The caller owns the transaction. */
function songLinkInsertRows(\mysqli $db, int $groupId, array $ids, ?int $createdBy): int
{
    $ins = $db->prepare('INSERT INTO tblSongLinks (GroupId, SongId, Note, CreatedBy) VALUES (?, ?, ?, ?)');
    $emptyNote = '';
    foreach ($ids as $id) {
        $ins->bind_param('issi', $groupId, $id, $emptyNote, $createdBy);
        $ins->execute();
    }
    $ins->close();
    return count($ids);
}

/** Best effort: a suggestion for two songs that are now linked is finished with. */
function songLinkForgetSuggestions(\mysqli $db, array $ids): void
{
    try {
        $del = $db->prepare('DELETE FROM tblSongLinkSuggestions WHERE SongIdA = ? AND SongIdB = ?');
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                [$a, $b] = strcmp($ids[$i], $ids[$j]) > 0 ? [$ids[$j], $ids[$i]] : [$ids[$i], $ids[$j]];
                $del->bind_param('ss', $a, $b);
                $del->execute();
            }
        }
        $del->close();
    } catch (\Throwable $e) {
        /* The link is made; a missing table or a stray row must not undo it. */
        error_log('[songLinkForgetSuggestions] ' . $e->getMessage());
    }
}

/**
 * Link a set of songs (the duplicate-songs page). No group among them: a new
 * one. One group: the others join it. Two or more: refused with 409 — see
 * songLinkJoinGroups().
 *
 * @param list<string> $ids Two or more distinct song ids.
 * @return array{ok:bool,status?:int,error?:string,groupId?:int,added?:int}
 */
function songLinkSet(\mysqli $db, array $ids, ?int $createdBy): array
{
    $ids = songLinkStoredIds($db, $ids);
    if (count($ids) < 2) {
        return ['ok' => false, 'status' => 400, 'error' => 'Pick at least two songs.'];
    }
    if (!songLinkNumberLock($db)) { return songLinkBusy(); }
    try {
        $mates = songLinkGroupMates($db, $ids);
        $db->begin_transaction();
        songLinkLock($db, $mates);
        $found = songLinkMembership($db, $ids);
        if (!$found['ok']) {
            $db->rollback();
            return $found;
        }
        $member = $found['member'];
        $groups = array_values(array_unique($member));
        if (count($groups) >= 2) {
            $db->rollback();
            return ['ok' => false, 'status' => 409, 'error' => 'These songs are already in different counterpart groups. Unlink one first, or join the two groups.'];
        }
        if (($refusal = songLinkSameBookRefusal($db, $ids)) !== null) {
            $db->rollback();
            return $refusal;
        }

        if ($groups !== []) {
            $groupId = $groups[0];
        } else {
            $r = $db->query('SELECT COALESCE(MAX(GroupId), 0) + 1 AS NextId FROM tblSongLinks');
            $groupId = (int)$r->fetch_assoc()['NextId'];
            $r->close();
        }
        $added = songLinkInsertRows($db, $groupId, array_values(array_diff($ids, array_keys($member))), $createdBy);
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    } finally {
        songLinkNumberUnlock($db);
    }
    songLinkForgetSuggestions($db, $ids);

    return ['ok' => true, 'groupId' => $groupId, 'added' => $added];
}

/** Group lists in one form, whatever order their songs were named in. */
function songLinkListsForm(array $groups): array
{
    $out = [];
    foreach ($groups as $number => $songs) {
        $songs = array_map(static fn($s): string => is_string($s) ? mb_strtolower(trim($s)) : '', (array)$songs);
        sort($songs, SORT_STRING);
        $out[(int)$number] = $songs;
    }
    ksort($out);
    return $out;
}

/** Which of these songs have been removed (they stay in their group until restored or purged). */
function songLinkRemovedAmong(\mysqli $db, array $ids): array
{
    if ($ids === [] || !songSoftDeleteReady($db)) { return []; }
    /* @deleted-visible: names the removed members a join would take with it (#1694). */
    /* @disabled-visible: admin surface (#1765). */
    $st = $db->prepare('SELECT SongId FROM tblSongs WHERE IsDeleted = 1 AND SongId IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY SongId');
    $st->bind_param(str_repeat('s', count($ids)), ...$ids);
    $st->execute();
    $found = array_map('strval', array_column($st->get_result()->fetch_all(MYSQLI_NUM), 0));
    $st->close();
    return $found;
}

/**
 * The title, songbook and number of each song listed, so a person is shown names and not only ids.
 * A removed song is named too: the lists mark it as removed.
 *
 * @param list<string> $ids
 * @return array<string,array{title:string,songbook:string,number:?int}> In id order.
 */
function songLinkNamesOf(\mysqli $db, array $ids): array
{
    if ($ids === []) { return []; }
    /* @deleted-visible: a removed member is still listed in the join preview (#1694).
       @disabled-visible: admin surface (#1765). */
    $st = $db->prepare('SELECT SongId, Title, SongbookAbbr, Number FROM tblSongs WHERE SongId IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY SongId');
    $st->bind_param(str_repeat('s', count($ids)), ...$ids);
    $st->execute();
    $names = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $names[(string)$row['SongId']] = ['title' => (string)$row['Title'], 'songbook' => (string)$row['SongbookAbbr'],
            'number' => $row['Number'] === null ? null : (int)$row['Number']];
    }
    $st->close();
    return $names;
}

/**
 * Join the groups the chosen songs are in into one (the lowest group number).
 * A song can be in only one group, so the rows are moved, keeping their note,
 * origin and checked mark. Ungrouped chosen songs are added.
 *
 * With $preview nothing is written: the answer lists every member of each
 * group, and names the removed songs among them, so a person can see both lists
 * before saying yes. When writing, $shown (those lists) is compared with what is
 * there, under the lock: if they differ nothing is written.
 *
 * @param list<string> $ids Chosen songs, from at least two groups.
 * @param ?array $shown [group number => its songs] as the preview listed them;
 *   null does not compare (a caller that showed nobody anything).
 * A preview also gives `songs`: the name of each song listed.
 *
 * @return array{ok:bool,status?:int,reason?:string,error?:string,songbook?:string,preview?:bool,groupId?:int,groups?:array<int,list<string>>,added?:list<string>,removed?:list<string>,songs?:array<string,array>}
 */
function songLinkJoinGroups(\mysqli $db, array $ids, ?int $createdBy, bool $preview, ?array $shown = null): array
{
    $ids = songLinkStoredIds($db, array_filter(array_map('trim', $ids)));
    if (count($ids) < 2) {
        return ['ok' => false, 'status' => 400, 'error' => 'Pick at least two songs.'];
    }
    /* Asked once to answer a preview, and again under the lock before writing. */
    $decide = static function () use ($db, $ids): array {
        $found = songLinkMembership($db, $ids);
        if (!$found['ok']) {
            return $found;
        }
        $groupIds = array_values(array_unique($found['member']));
        sort($groupIds);
        if (count($groupIds) < 2) {
            return ['ok' => false, 'status' => 409, 'error' => 'These songs are not in two different groups. Link them instead.'];
        }
        return songLinkSameBookRefusal($db, $ids)
            ?? ['ok' => true, 'groupIds' => $groupIds, 'added' => array_values(array_diff($ids, array_keys($found['member'])))];
    };

    $mates = $preview ? [] : songLinkGroupMates($db, $ids);
    $db->begin_transaction();
    try {
        if (!$preview) { songLinkLock($db, $mates); }
        $now = $decide();
        if (!$now['ok']) {
            $db->rollback();
            return $now;
        }
        ['groupIds' => $groupIds, 'added' => $added] = $now;
        $target = $groupIds[0];
        $ph     = implode(',', array_fill(0, count($groupIds), '?'));
        $types  = str_repeat('i', count($groupIds));

        /* Locked when writing, so the lists cannot change between reading and moving. */
        $sel = $db->prepare("SELECT SongId, GroupId FROM tblSongLinks WHERE GroupId IN ($ph) ORDER BY SongId"
            . ($preview ? '' : ' FOR UPDATE'));
        $sel->bind_param($types, ...$groupIds);
        $sel->execute();
        $groups = array_fill_keys($groupIds, []);
        $r = $sel->get_result();
        while ($row = $r->fetch_assoc()) { $groups[(int)$row['GroupId']][] = (string)$row['SongId']; }
        $sel->close();

        if (!$preview && $shown !== null && songLinkListsForm($shown) !== songLinkListsForm($groups)) {
            $db->rollback();
            return ['ok' => false, 'status' => 409, 'reason' => 'changed_since_preview',
                'error' => 'The groups are not the ones shown. Nothing was joined. Preview again.'];
        }
        $removed = songLinkRemovedAmong($db, array_merge($added, ...array_values($groups)));
        $songs = $preview ? songLinkNamesOf($db, array_values(array_unique(array_merge($added, ...array_values($groups))))) : null;

        if (!$preview) {
            $upd = $db->prepare("UPDATE tblSongLinks SET GroupId = ? WHERE GroupId IN ($ph)");
            $upd->bind_param('i' . $types, $target, ...$groupIds);
            $upd->execute();
            $upd->close();
            songLinkInsertRows($db, $target, $added, $createdBy);
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }
    if (!$preview) {
        songLinkForgetSuggestions($db, array_values(array_unique(array_merge($added, ...array_values($groups)))));
    }

    return ['ok' => true, 'preview' => $preview, 'groupId' => $target, 'groups' => $groups, 'added' => $added, 'removed' => $removed]
        + ($songs === null ? [] : ['songs' => $songs]);
}
