<?php

declare(strict_types=1);

/**
 * iHymns — public-domain CONFIRMATION core (#2280, D-018)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a song's "public domain" tick says "this is free to show". This file records
 * WHO ticked it and WHEN, so the app can tell "a person confirmed it" from "an import
 * or a text match set it". Only a confirmed song is shown to signed-out visitors and
 * store apps. A date-based suggestion (includes/pd_suggest.php) never counts.
 *
 * ONE write core (rule #22). Every place that writes tblSongs.LyricsPublicDomain /
 * MusicPublicDomain calls pdConfirmReconcileAfterFlagWrite() AFTER its write:
 *   - flag 0 -> 1 by a person who may confirm  => stamped (who + when);
 *   - flag 0 -> 1 by anyone else (an importer)  => any stale stamp cleared, NOT stamped;
 *   - flag 1 -> 1 (re-save, nothing changed)    => stamp untouched;
 *   - flag -> 0                                 => stamp cleared.
 * So a stale stamp can never "re-confirm" a song the day an import flips the flag back on.
 *
 * The columns come from migrate-pd-confirmation.php; every function degrades to a safe
 * no-op when they are absent (the song then simply counts as NOT confirmed, which is the
 * restricted, fail-closed answer).
 *
 * @link https://www.php.net/manual/en/mysqli.reporting-mode.php
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'transaction_fatal.php';   /* songRelocateIsTransactionFatal() */

if (!function_exists('pdConfirmColsReady')) {

    /** Are the four confirmation columns present? Memoised per connection-less request. */
    function pdConfirmColsReady(\mysqli $db): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        try {
            $res = $db->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongs'
                    AND COLUMN_NAME IN ('LyricsPdConfirmedAt','LyricsPdConfirmedBy','MusicPdConfirmedAt','MusicPdConfirmedBy')"
            );
            $row = $res ? $res->fetch_row() : null;
            $ready = $row !== null && (int)$row[0] === 4;
        } catch (\Throwable $e) {
            if (songRelocateIsTransactionFatal($e)) { throw $e; }   /* never swallow an error that has ended the transaction */
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';
            accessCheckFailed($e);   /* D-178 */
            $ready = false;
        }
        return $ready;
    }

    /**
     * PURE decision: what should happen to one half's stamp after a flag write?
     *
     * @param int  $prev       flag before the write (0/1)
     * @param int  $now        flag after the write (0/1)
     * @param bool $canConfirm may the acting person confirm?
     * @return string 'stamp' | 'clear' | 'keep'
     */
    function pdConfirmDecide(int $prev, int $now, bool $canConfirm): string
    {
        if ($now === 0) {
            return 'clear';
        }
        if ($prev === 1) {
            return 'keep';
        }
        return $canConfirm ? 'stamp' : 'clear';
    }

    /** The two flags of a song BEFORE a write; [0,0] when the row is new or the read fails. */
    function pdConfirmFlagsFor(\mysqli $db, string $songId): array
    {
        try {
            /* @deleted-visible: @disabled-visible: write-path bookkeeping on ONE already-identified
               row (the editor's own song). A curator must be able to reconcile a soft-deleted or
               disabled-book song's stamp, so no public visibility filter applies here (#2280). */
            $st = $db->prepare('SELECT `LyricsPublicDomain`, `MusicPublicDomain` FROM `tblSongs` WHERE `SongId` = ?');
            $st->bind_param('s', $songId);
            $st->execute();
            $row = $st->get_result()->fetch_row();
            $st->close();
            return $row ? [(int)$row[0], (int)$row[1]] : [0, 0];
        } catch (\Throwable $e) {
            /* @lock-check-ignore: used only while staff save a song. */
            if (songRelocateIsTransactionFatal($e)) { throw $e; }   /* never swallow an error that has ended the transaction */
            return [0, 0];
        }
    }

    /**
     * Reconcile the stamps after ANY write of the two flags. $prev = pdConfirmFlagsFor()
     * taken before the write. $actorUserId null or $canConfirm false => never stamps.
     */
    function pdConfirmReconcileAfterFlagWrite(\mysqli $db, string $songId, array $prev, ?int $actorUserId, bool $canConfirm): void
    {
        if (!pdConfirmColsReady($db)) {
            return;
        }
        [$nowL, $nowM] = pdConfirmFlagsFor($db, $songId);
        $can = $canConfirm && $actorUserId !== null && $actorUserId > 0;
        foreach (['Lyrics' => [(int)($prev[0] ?? 0), $nowL], 'Music' => [(int)($prev[1] ?? 0), $nowM]] as $half => [$p, $n]) {
            $do = pdConfirmDecide($p, $n, $can);
            if ($do === 'keep') {
                continue;
            }
            if ($do === 'stamp') {
                $st = $db->prepare("UPDATE `tblSongs` SET `{$half}PdConfirmedAt` = UTC_TIMESTAMP(), `{$half}PdConfirmedBy` = ? WHERE `SongId` = ?");
                $st->bind_param('is', $actorUserId, $songId);
            } else {
                $st = $db->prepare("UPDATE `tblSongs` SET `{$half}PdConfirmedAt` = NULL, `{$half}PdConfirmedBy` = NULL WHERE `SongId` = ? AND `{$half}PdConfirmedAt` IS NOT NULL");
                $st->bind_param('s', $songId);
            }
            $st->execute();
            $st->close();
        }
    }

    /** Does this role/user hold the confirm entitlement? Thin wrapper so callers never hardcode roles. */
    function pdConfirmActorCanConfirm(?array $user): bool
    {
        if (!$user || empty($user['role']) || !function_exists('userHasEntitlement')) {
            return false;
        }
        return userHasEntitlement('confirm_public_domain', (string)$user['role']);
    }

    /**
     * Confirm songs a curator has already flagged (the review page and the bulk button, O4).
     * Only songs whose flag is ALREADY 1 and not yet stamped are touched; nothing is ever
     * flagged here. $which = 'lyrics' | 'music' | 'both'. Returns the ids actually stamped,
     * so the caller can log each one and offer an undo.
     *
     * @param string[] $songIds
     * @return string[]
     */
    function pdConfirmSongs(\mysqli $db, array $songIds, string $which, int $userId): array
    {
        if (!pdConfirmColsReady($db) || $userId <= 0 || !in_array($which, ['lyrics', 'music', 'both'], true)) {
            return [];
        }
        $done = [];
        foreach (array_values(array_unique(array_map('strval', $songIds))) as $id) {
            $changed = false;
            foreach (['lyrics' => 'Lyrics', 'music' => 'Music'] as $k => $half) {
                if ($which !== 'both' && $which !== $k) {
                    continue;
                }
                $st = $db->prepare(
                    "UPDATE `tblSongs` SET `{$half}PdConfirmedAt` = UTC_TIMESTAMP(), `{$half}PdConfirmedBy` = ?
                      WHERE `SongId` = ? AND `{$half}PublicDomain` = 1 AND `{$half}PdConfirmedAt` IS NULL"
                );
                $st->bind_param('is', $userId, $id);
                $st->execute();
                $changed = $changed || $st->affected_rows > 0;
                $st->close();
            }
            if ($changed) {
                $done[] = $id;
            }
        }
        return $done;
    }

    /** Undo a confirmation (the "can be undone" half of O4). Returns ids actually cleared. */
    function pdUnconfirm(\mysqli $db, array $songIds, string $which): array
    {
        if (!pdConfirmColsReady($db) || !in_array($which, ['lyrics', 'music', 'both'], true)) {
            return [];
        }
        $done = [];
        foreach (array_values(array_unique(array_map('strval', $songIds))) as $id) {
            $changed = false;
            foreach (['lyrics' => 'Lyrics', 'music' => 'Music'] as $k => $half) {
                if ($which !== 'both' && $which !== $k) {
                    continue;
                }
                $st = $db->prepare("UPDATE `tblSongs` SET `{$half}PdConfirmedAt` = NULL, `{$half}PdConfirmedBy` = NULL WHERE `SongId` = ? AND `{$half}PdConfirmedAt` IS NOT NULL");
                $st->bind_param('s', $id);
                $st->execute();
                $changed = $changed || $st->affected_rows > 0;
                $st->close();
            }
            if ($changed) {
                $done[] = $id;
            }
        }
        return $done;
    }

    /**
     * The review queue: songs a curator has flagged public domain that no person has confirmed yet,
     * with the evidence (copyright text, the date-based suggestion, first-published year). Staff
     * surface: shows every song, including those in disabled songbooks.
     *
     * @return array<int,array<string,mixed>>
     */
    function pdConfirmReviewList(\mysqli $db, string $songbookAbbr = '', int $limit = 200, int $offset = 0): array
    {
        if (!pdConfirmColsReady($db)) {
            return [];
        }
        $limit  = max(1, min(500, $limit));
        $offset = max(0, $offset);
        /* @deleted-visible: @disabled-visible: staff review queue (#2280) — curators must see every flagged song, including soft-deleted-book and disabled-book ones. */
        $sql = 'SELECT s.`SongId`, s.`Title`, s.`SongbookAbbr`, s.`Number`, s.`Copyright`,
                       s.`LyricsPublicDomain`, s.`LyricsPdConfirmedAt`, s.`MusicPublicDomain`, s.`MusicPdConfirmedAt`,
                       s.`LyricsPdFromYear`, s.`MusicPdFromYear`
                  FROM `tblSongs` s
                 WHERE s.`IsDeleted` = 0
                   AND ((s.`LyricsPublicDomain` = 1 AND s.`LyricsPdConfirmedAt` IS NULL)
                     OR (s.`MusicPublicDomain` = 1 AND s.`MusicPdConfirmedAt` IS NULL))'
             . ($songbookAbbr !== '' ? ' AND s.`SongbookAbbr` = ?' : '')
             . ' ORDER BY s.`SongbookAbbr`, s.`Number`, s.`SongId` LIMIT ? OFFSET ?';
        $st = $db->prepare($sql);
        if ($songbookAbbr !== '') {
            $st->bind_param('sii', $songbookAbbr, $limit, $offset);
        } else {
            $st->bind_param('ii', $limit, $offset);
        }
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $rows;
    }

    /** SongIds of one songbook that are flagged but unconfirmed (for the typed-confirmation bulk action, O4). */
    function pdConfirmSongbookPendingIds(\mysqli $db, string $songbookAbbr): array
    {
        $ids = [];
        foreach (pdConfirmReviewList($db, $songbookAbbr, 500, 0) as $r) {
            $ids[] = (string)$r['SongId'];
        }
        return $ids;
    }

    /**
     * ONE entry point for the review page AND its API twin (rule #22): does the op, logs one activity
     * row PER SONG (each bulk confirmation is logged and can be undone, D-019 O4), returns a result.
     *
     * @param string $op 'confirm' | 'unconfirm' | 'confirm_songbook'
     * @return array{ok:bool,http:int,error?:string,changed?:string[]}
     */
    function pdConfirmRunOp(\mysqli $db, string $op, array $in, int $userId): array
    {
        $which = (string)($in['which'] ?? 'both');
        if (!in_array($which, ['lyrics', 'music', 'both'], true)) {
            return ['ok' => false, 'http' => 422, 'error' => 'which must be lyrics, music or both.'];
        }
        if (!pdConfirmColsReady($db)) {
            return ['ok' => false, 'http' => 409, 'error' => 'The public-domain confirmation migration has not been applied on this install.'];
        }
        if ($op === 'confirm_songbook') {
            $abbr = trim((string)($in['songbook'] ?? ''));
            /* Typed confirmation, enforced here as well as in the page (a hand-built request cannot skip it). */
            if ($abbr === '' || strcasecmp(trim((string)($in['confirm'] ?? '')), $abbr) !== 0) {
                return ['ok' => false, 'http' => 400, 'error' => 'Type the exact songbook abbreviation to confirm the whole songbook.'];
            }
            $ids = pdConfirmSongbookPendingIds($db, $abbr);
            $op  = 'confirm';
        } else {
            $ids = array_values(array_filter(array_map(static fn($v) => trim((string)$v), (array)($in['song_ids'] ?? []))));
            if ($ids === []) {
                return ['ok' => false, 'http' => 400, 'error' => 'No songs were selected.'];
            }
            if (count($ids) > 500) {
                return ['ok' => false, 'http' => 422, 'error' => 'At most 500 songs at a time.'];
            }
        }
        if ($op !== 'confirm' && $op !== 'unconfirm') {
            return ['ok' => false, 'http' => 400, 'error' => 'Unknown operation.'];
        }
        $changed = $op === 'confirm' ? pdConfirmSongs($db, $ids, $which, $userId) : pdUnconfirm($db, $ids, $which);
        if (function_exists('logActivity')) {
            foreach ($changed as $sid) {
                logActivity('admin.song.pd_' . $op, 'song', $sid, ['which' => $which], 'success', $userId);
            }
        }
        return ['ok' => true, 'http' => 200, 'changed' => $changed];
    }
}

if (!function_exists('pdConfirmStatus')) {

    /**
     * What the editor shows next to the two public-domain ticks: for each of lyrics and music, is
     * the tick CONFIRMED (flag is 1 AND a person stamped it), when, and by whom. Never throws:
     * missing columns or any error give ready=false (the editor then shows nothing).
     *
     * @return array{ready:bool,lyrics:array,music:array,canConfirm:bool}
     */
    function pdConfirmStatus(\mysqli $db, string $songId, bool $canConfirm): array
    {
        $none = ['ready' => false, 'lyrics' => ['flag' => false, 'confirmed' => false, 'at' => null, 'by' => null],
                 'music' => ['flag' => false, 'confirmed' => false, 'at' => null, 'by' => null], 'canConfirm' => $canConfirm];
        try {
            if (!pdConfirmColsReady($db)) { return $none; }
            /* @deleted-visible: @disabled-visible: the editor shows the facts of the ONE song a curator opened (#2280). */
            $st = $db->prepare(
                'SELECT s.`LyricsPublicDomain`, s.`LyricsPdConfirmedAt`, lu.`DisplayName`,
                        s.`MusicPublicDomain`,  s.`MusicPdConfirmedAt`,  mu.`DisplayName`
                   FROM `tblSongs` s
                   LEFT JOIN `tblUsers` lu ON lu.`Id` = s.`LyricsPdConfirmedBy`
                   LEFT JOIN `tblUsers` mu ON mu.`Id` = s.`MusicPdConfirmedBy`
                  WHERE s.`SongId` = ?'
            );
            $st->bind_param('s', $songId);
            $st->execute();
            $r = $st->get_result()->fetch_row();
            $st->close();
            if (!$r) { return $none; }
            return [
                'ready' => true,
                'lyrics' => ['flag' => (int)$r[0] === 1, 'confirmed' => (int)$r[0] === 1 && $r[1] !== null, 'at' => $r[1], 'by' => $r[2]],
                'music'  => ['flag' => (int)$r[3] === 1, 'confirmed' => (int)$r[3] === 1 && $r[4] !== null, 'at' => $r[4], 'by' => $r[5]],
                'canConfirm' => $canConfirm,
            ];
        } catch (\Throwable $e) {
            /* @lock-check-ignore: the staff editor panel only. */
            if (songRelocateIsTransactionFatal($e)) { throw $e; }
            return $none;
        }
    }
}
