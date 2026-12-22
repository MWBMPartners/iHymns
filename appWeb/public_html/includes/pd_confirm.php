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
}
