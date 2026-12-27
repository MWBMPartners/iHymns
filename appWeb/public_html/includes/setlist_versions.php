<?php

declare(strict_types=1);

/**
 * setlist_versions.php — earlier copies of a set list (#2300 W6, D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * When two devices change the same set list, the newest change now wins — and
 * the copy that loses is written down here first, so nothing is lost quietly.
 * The same happens when a collaborator or someone holding an edit link changes
 * a list: the copy they are about to replace is saved. A person can open
 * "Earlier versions" on a set list, look at each saved copy, and put one back.
 *
 * The rules, in plain words (D-036 and the accounts plan, phase W6):
 *
 *   - A copy is saved ONLY on a real clash (two devices changed one list) and
 *     when ANOTHER person (a collaborator or an edit-link holder) changes a
 *     list. A person's ordinary saves of their own list are not versioned.
 *   - The copy about to be replaced is saved IN THE SAME TRANSACTION as the
 *     replacement. If saving the copy fails, the replacement does not happen.
 *   - "Newest" is decided by the SERVER's clock. The device says only how long
 *     ago it made its edit (`ageSeconds`); the server subtracts that from its
 *     own clock. A device's wall clock is never trusted (plan rule 4), so a
 *     wrong clock can at worst make an edit look OLDER, never newer.
 *     A negative age counts as 0. A tie keeps the account copy. An older app
 *     that sends no age keeps today's result (the account copy stays), but the
 *     refused copy is saved too, so it can still be recovered.
 *   - Repeated edits by the SAME other person within 10 minutes make ONE
 *     version (the copy from before their first edit — which is the one worth
 *     keeping; the in-between copies are that person's own typing).
 *   - At most 20 versions per list; each is kept 30 days; old ones are tidied
 *     away during normal requests (every save prunes).
 *
 * EVERYTHING HERE IS SCHEMA-GATED. The three docroots share one MySQL and
 * migrations are web-run, so this code must behave exactly as before on an
 * install where `tblUserSetlistVersions` does not exist yet:
 * setlistVersionsReady() is the gate, and with the table absent every function
 * is a quiet no-op and the sync keeps today's "the account copy stays" answer.
 *
 * The clocks: SavedAt and KeepUntil are stored in UTC (the schema says so), so
 * they are written with UTC_TIMESTAMP() — the same "absolute instant" clock
 * ExpiresAt uses (see userSyncUtcNow()). The newest-wins comparison instead
 * uses the SESSION clock ($dbNow = userSyncNow()), because it is compared
 * against tblUserSetlists.UpdatedAt, which lives in that frame (#1675).
 *
 * @see appWeb/.sql/migrate-accounts-ux.php           the W1 migration that makes the table
 * @see appWeb/public_html/api.php                    user_setlists_sync, setlist_versions, setlist_version_restore
 * @see includes/setlist_collab.php                   setlistCollabPerformUpdate(), the collaborator write core
 * @see tests/php/test-setlist-versions-core.php      the behaviour tests
 * @see tests/php/test-setlist-version-write-guard.php the tree-derived write guard
 * @link https://dev.mysql.com/doc/refman/8.0/en/date-and-time-functions.html#function_utc-timestamp
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 */

/* Direct access blocked so this can't be loaded as an endpoint. */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'transaction_fatal.php'; /* songRelocateIsTransactionFatal() */

if (!function_exists('setlistVersionsMaxPerList')) {
    /**
     * The most saved copies one set list may have. The OLDEST beyond this are
     * tidied away. A function, not a const, for double-include safety (the
     * userSyncMaxBodyBytes() precedent).
     */
    function setlistVersionsMaxPerList(): int
    {
        return 20;
    }
}

if (!function_exists('setlistVersionsKeepDays')) {
    /** How many days a saved copy is kept before it is tidied away. */
    function setlistVersionsKeepDays(): int
    {
        return 30;
    }
}

if (!function_exists('setlistVersionsBurstSeconds')) {
    /**
     * Repeated edits by the SAME other person within this window make ONE
     * version (10 minutes — the W6 plan's number).
     */
    function setlistVersionsBurstSeconds(): int
    {
        return 600;
    }
}

if (!function_exists('setlistVersionsReasons')) {
    /**
     * The `Reason` vocabulary — why a copy was kept. VARCHAR app-validated,
     * never ENUM (rule #20). W6 writes 'overwritten' and 'refused';
     * 'deleted' and 'expired' are declared for W7 (Recently deleted).
     *
     * @return string[]
     */
    function setlistVersionsReasons(): array
    {
        return ['overwritten', 'refused', 'deleted', 'expired'];
    }
}

if (!function_exists('setlistVersionsKinds')) {
    /**
     * The `ChangedByKind` vocabulary — what kind of writer replaced the copy.
     *
     * @return string[]
     */
    function setlistVersionsKinds(): array
    {
        return ['owner', 'collaborator', 'share_link'];
    }
}

if (!function_exists('setlistVersionsReady')) {
    /**
     * Is `tblUserSetlistVersions` present on THIS install?
     *
     * ELI5: check the new table exists before touching it. Migrations are
     * web-run and the three docroots share one MySQL, so "it is in schema.sql"
     * does not mean "it exists here" — and under MYSQLI_REPORT_STRICT an
     * absent table THROWS (the #1228 class). Remembered for the request; an
     * error while asking counts as "not ready", except one that has already
     * ended the transaction, which is passed up (the
     * userSyncItemTombstonesReady() pattern).
     *
     * @param \mysqli $db Live connection.
     */
    function setlistVersionsReady(\mysqli $db): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }
        try {
            $stmt = $db->prepare(
                "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUserSetlistVersions' LIMIT 1"
            );
            $stmt->execute();
            $ready = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
            return $ready;
        } catch (\Throwable $_e) {
            if (songRelocateIsTransactionFatal($_e)) { throw $_e; }
            return false;
        }
    }
}

if (!function_exists('setlistVersionsParseAge')) {
    /**
     * Read a device's `ageSeconds` — "I edited this list N seconds ago".
     *
     * ELI5: accept a plain number of seconds; anything else means "the app
     * did not say". A NEGATIVE number (a device whose clock ran backwards
     * between the edit and the send) counts as 0 — "just now" — never as a
     * time in the future.
     *
     * Capped at ten years: an absurdly large age (a corrupted value) would
     * otherwise put the edit before the product existed, and the cap keeps
     * the later date arithmetic in a sane range. The capped value still
     * loses every newest-wins comparison, which is the right reading of
     * "edited impossibly long ago".
     *
     * @param mixed $raw The `ageSeconds` field off the decoded JSON body.
     * @return int|null Whole seconds >= 0, or null when the app sent nothing usable.
     */
    function setlistVersionsParseAge($raw): ?int
    {
        if (!is_int($raw) && !is_float($raw) && !(is_string($raw) && is_numeric($raw))) {
            return null;
        }
        $n = (float)$raw;
        if (is_nan($n) || is_infinite($n)) {
            return null;
        }
        if ($n < 0) {
            return 0;
        }
        return (int)min(floor($n), 10 * 365 * 86400);
    }
}

if (!function_exists('setlistVersionsEditedAt')) {
    /**
     * The server's reading of WHEN the device made its edit.
     *
     * ELI5: take the server's own clock and step back the number of seconds
     * the device said. The device's wall clock never enters the sum.
     *
     * Pure string arithmetic on a same-frame value: both parse and format are
     * pinned to UTC so PHP's ambient time zone cancels out (the
     * userSyncRowNewerThanWatermark() ceiling pattern). $dbNow is the DB
     * SESSION clock (userSyncNow()), the same frame as
     * tblUserSetlists.UpdatedAt, so the result compares soundly against it.
     *
     * @param string $dbNow      'YYYY-MM-DD HH:MM:SS' from userSyncNow().
     * @param int    $ageSeconds From setlistVersionsParseAge(); >= 0.
     * @return string|null Same format, or null when $dbNow is unparseable.
     */
    function setlistVersionsEditedAt(string $dbNow, int $ageSeconds): ?string
    {
        $now = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr($dbNow, 0, 19), new \DateTimeZone('UTC'));
        if ($now === false) {
            return null;
        }
        return $now->modify('-' . max(0, $ageSeconds) . ' seconds')->format('Y-m-d H:i:s');
    }
}

if (!function_exists('setlistVersionsDeviceWins')) {
    /**
     * On a real clash, does the DEVICE's copy win? (The newest-wins rule.)
     *
     * ELI5: the device's edit happened (server clock minus age) — if that is
     * strictly AFTER the stored copy's last change, the device's change is
     * newer and wins. A tie keeps the account copy (D-036: when in doubt, the
     * copy every other device already agrees on stays). No age (an older app)
     * keeps the account copy too — today's answer, unchanged.
     *
     * PURE so the two-device decision is testable with no MySQL.
     *
     * @param int|null $ageSeconds      From setlistVersionsParseAge(); null = app sent none.
     * @param string   $dbNow           userSyncNow() — the session clock.
     * @param string   $serverUpdatedAt The stored row's UpdatedAt (same frame).
     * @return bool true = the device's copy replaces the account copy.
     */
    function setlistVersionsDeviceWins(?int $ageSeconds, string $dbNow, string $serverUpdatedAt): bool
    {
        if ($ageSeconds === null) {
            return false;
        }
        $editedAt = setlistVersionsEditedAt($dbNow, $ageSeconds);
        if ($editedAt === null) {
            return false;
        }
        return $editedAt > substr($serverUpdatedAt, 0, 19);
    }
}

if (!function_exists('setlistVersionsSave')) {
    /**
     * Save ONE copy of a set list into the versions table, then tidy.
     *
     * ELI5: write down this copy of the list — its name, songs, plan and
     * expiry — along with why it was kept and who caused that, so a person
     * can get it back for 30 days.
     *
     * Skips (returns false) rather than inserting when:
     *   - the versions table is not on this install yet;
     *   - the newest saved copy of this list is byte-identical in name and
     *     songs with the same reason (re-sending the same refusal must not
     *     fill the list's 20 slots with copies of one moment);
     *   - the newest saved copy was made by the SAME other person within the
     *     10-minute burst window (their first copy — the one from before they
     *     started — is the one worth keeping).
     *
     * THROWS on a real database error (MYSQLI_REPORT_STRICT). The caller
     * decides what that means: inside a replacement transaction it must mean
     * "the replacement does not happen" (W6's rule 3: never lose the only
     * copy); for a refused copy it may be reported and swallowed, because no
     * replacement is happening there.
     *
     * @param \mysqli  $db              Live connection.
     * @param int      $userId          The list's owner.
     * @param string   $setlistId       tblUserSetlists.SetlistId.
     * @param array    $copy            ['name'=>string, 'songsJson'=>string,
     *                                   'slotsJson'=>?string, 'expiresAt'=>?string]
     * @param string   $reason          One of setlistVersionsReasons().
     * @param string   $changedByKind   One of setlistVersionsKinds().
     * @param int|null $changedByUserId The account that wrote the replacing
     *                                  change; null = the owner, an anonymous
     *                                  link holder, or unknown.
     * @return bool true = a copy was written; false = skipped (gate or dedupe).
     */
    function setlistVersionsSave(
        \mysqli $db,
        int $userId,
        string $setlistId,
        array $copy,
        string $reason,
        string $changedByKind = 'owner',
        ?int $changedByUserId = null
    ): bool {
        if (!setlistVersionsReady($db)) {
            return false;
        }
        /* Unrecognised vocabulary degrades to the safest words rather than
           refusing the save — refusing would turn a label problem into a
           lost copy (the userSyncTombstoneReason() instinct). */
        if (!in_array($reason, setlistVersionsReasons(), true)) {
            $reason = 'overwritten';
        }
        if (!in_array($changedByKind, setlistVersionsKinds(), true)) {
            $changedByKind = 'owner';
        }

        $name      = mb_substr((string)($copy['name'] ?? ''), 0, 200);
        $songsJson = (string)($copy['songsJson'] ?? '[]');
        $slotsJson = isset($copy['slotsJson']) && is_string($copy['slotsJson']) && $copy['slotsJson'] !== ''
            ? $copy['slotsJson'] : null;
        $expiresAt = isset($copy['expiresAt']) && is_string($copy['expiresAt']) && $copy['expiresAt'] !== ''
            ? substr($copy['expiresAt'], 0, 19) : null;

        /* The newest saved copy, for the two skip rules. */
        $stmt = $db->prepare(
            'SELECT Reason, ChangedByKind, ChangedByUserId, SavedAt, Name, SongsJson,
                    SlotsJson, SetlistExpiresAt,
                    (SavedAt > UTC_TIMESTAMP() - INTERVAL ? SECOND) AS InBurst
               FROM tblUserSetlistVersions
              WHERE UserId = ? AND SetlistId = ?
              ORDER BY SavedAt DESC, Id DESC LIMIT 1'
        );
        $burst = setlistVersionsBurstSeconds();
        $stmt->bind_param('iis', $burst, $userId, $setlistId);
        $stmt->execute();
        $newest = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($newest !== null) {
            $sameContent = (string)$newest['Name'] === $name
                && (string)$newest['SongsJson'] === $songsJson
                && ($newest['SlotsJson'] === null ? null : (string)$newest['SlotsJson']) === $slotsJson
                && ($newest['SetlistExpiresAt'] === null ? null : substr((string)$newest['SetlistExpiresAt'], 0, 19)) === $expiresAt
                && (string)$newest['Reason'] === $reason;
            $samePerson = (string)$newest['ChangedByKind'] === $changedByKind
                && ((int)($newest['ChangedByUserId'] ?? 0) ?: null) === $changedByUserId;
            $inBurst = (int)($newest['InBurst'] ?? 0) === 1;
            if ($sameContent && $inBurst) {
                return false;   /* the same moment, re-sent */
            }
            if ($changedByKind !== 'owner' && $samePerson && $inBurst) {
                return false;   /* the same other person, still typing */
            }
        }

        $ins = $db->prepare(
            'INSERT INTO tblUserSetlistVersions
                 (UserId, SetlistId, Name, SongsJson, SlotsJson, SetlistExpiresAt,
                  Reason, ChangedByKind, ChangedByUserId, SavedAt, KeepUntil)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(),
                     UTC_TIMESTAMP() + INTERVAL ? DAY)'
        );
        $days = setlistVersionsKeepDays();
        $ins->bind_param(
            'isssssssii',
            $userId, $setlistId, $name, $songsJson, $slotsJson, $expiresAt,
            $reason, $changedByKind, $changedByUserId, $days
        );
        $ins->execute();
        $ins->close();

        setlistVersionsPrune($db, $userId, $setlistId);
        return true;
    }
}

if (!function_exists('setlistVersionsPrune')) {
    /**
     * Tidy one list's saved copies: drop expired ones, then keep the newest
     * 20. Runs inside the save (a normal request), so no scheduler is needed.
     *
     * @return int rows removed
     */
    function setlistVersionsPrune(\mysqli $db, int $userId, string $setlistId): int
    {
        if (!setlistVersionsReady($db)) {
            return 0;
        }
        $removed = 0;

        $del = $db->prepare(
            'DELETE FROM tblUserSetlistVersions
              WHERE UserId = ? AND SetlistId = ? AND KeepUntil < UTC_TIMESTAMP()'
        );
        $del->bind_param('is', $userId, $setlistId);
        $del->execute();
        $removed += $del->affected_rows;
        $del->close();

        /* Keep the newest N: read the ids past the cap (newest first), then
           remove them by their own key — the read-then-delete shape
           userSyncItemTombstonePrune() uses. */
        $cap = setlistVersionsMaxPerList();
        $stmt = $db->prepare(
            'SELECT Id FROM tblUserSetlistVersions
              WHERE UserId = ? AND SetlistId = ?
              ORDER BY SavedAt DESC, Id DESC LIMIT 1000 OFFSET ?'
        );
        $stmt->bind_param('isi', $userId, $setlistId, $cap);
        $stmt->execute();
        $old = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'Id');
        $stmt->close();
        if ($old !== []) {
            $delOne = $db->prepare('DELETE FROM tblUserSetlistVersions WHERE Id = ? AND UserId = ?');
            $vid = 0;
            $delOne->bind_param('ii', $vid, $userId);
            foreach ($old as $vid) {
                $vid = (int)$vid;
                $delOne->execute();
                $removed += $delOne->affected_rows;
            }
            $delOne->close();
        }
        return $removed;
    }
}

if (!function_exists('setlistVersionsSaveCurrent')) {
    /**
     * Keep the REFUSED device copy in "Earlier versions" and say whether it is
     * really there (#2300, second-tool review round 1). The sync answer carries
     * `resolution: account` only when this returns true, so a device never drops
     * its own copy on the strength of a copy that was not stored.
     *
     * true  = the copy was written, or an identical one was saved moments ago;
     * false = the versions table is missing, or the save failed (logged).
     * A lost connection is rethrown so the caller's transaction handling sees it.
     */
    function setlistVersionsKeepRefused(\mysqli $db, int $userId, string $setlistId, array $copy): bool
    {
        if (!setlistVersionsReady($db)) {
            return false;
        }
        try {
            /* A false answer from the save means an identical copy (same words,
               plan and expiry) was saved moments ago, which counts as kept. */
            $saved = setlistVersionsSave($db, $userId, $setlistId, $copy, 'refused', 'owner', null);
            return $saved === true || setlistVersionsReady($db);
        } catch (\Throwable $e) {
            if (function_exists('songRelocateIsTransactionFatal') && songRelocateIsTransactionFatal($e)) {
                throw $e;
            }
            error_log('[user_setlists_sync] could not save the refused copy: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Save the CURRENT stored copy of a set list — the copy about to be
     * replaced — as a version.
     *
     * ELI5: before someone else's change lands on this list, photograph what
     * is there now.
     *
     * Reads the row with the same schema gates the sync uses (the SlotsJson
     * and ExpiresAt columns may not exist on an un-migrated install).
     *
     * @return bool true = a copy was written; false = no row, table absent,
     *              or the dedupe skipped it. THROWS on a real database error,
     *              exactly like setlistVersionsSave().
     */
    function setlistVersionsSaveCurrent(
        \mysqli $db,
        int $userId,
        string $setlistId,
        string $reason,
        string $changedByKind = 'owner',
        ?int $changedByUserId = null
    ): bool {
        if (!setlistVersionsReady($db)) {
            return false;
        }
        $hasSlots  = function_exists('setlistSlotsColumnReady') && setlistSlotsColumnReady($db);
        $hasExpiry = function_exists('userSyncExpiryReady') && userSyncExpiryReady($db);
        $stmt = $db->prepare(
            'SELECT Name, SongsJson'
            . ($hasSlots ? ', SlotsJson' : '')
            . ($hasExpiry ? ', ExpiresAt' : '')
            . ' FROM tblUserSetlists WHERE UserId = ? AND SetlistId = ? LIMIT 1'
        );
        $stmt->bind_param('is', $userId, $setlistId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return false;
        }
        return setlistVersionsSave($db, $userId, $setlistId, [
            'name'      => (string)$row['Name'],
            'songsJson' => (string)$row['SongsJson'],
            'slotsJson' => isset($row['SlotsJson']) ? (string)$row['SlotsJson'] : null,
            'expiresAt' => isset($row['ExpiresAt']) && $row['ExpiresAt'] !== null ? (string)$row['ExpiresAt'] : null,
        ], $reason, $changedByKind, $changedByUserId);
    }
}

if (!function_exists('setlistVersionsList')) {
    /**
     * The saved copies of one list, newest first, for the "Earlier versions"
     * screen. Copies past their keep-until date are left out even before the
     * next tidy removes them.
     *
     * @return array<int,array{versionId:int,savedAt:string,reason:string,
     *               changedByKind:string,name:string,songsJson:string,
     *               slotsJson:?string}>
     */
    function setlistVersionsList(\mysqli $db, int $userId, string $setlistId): array
    {
        if (!setlistVersionsReady($db)) {
            return [];
        }
        $stmt = $db->prepare(
            'SELECT Id, SavedAt, Reason, ChangedByKind, Name, SongsJson, SlotsJson
               FROM tblUserSetlistVersions
              WHERE UserId = ? AND SetlistId = ? AND KeepUntil >= UTC_TIMESTAMP()
              ORDER BY SavedAt DESC, Id DESC'
        );
        $stmt->bind_param('is', $userId, $setlistId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return array_map(static fn(array $r): array => [
            'versionId'     => (int)$r['Id'],
            'savedAt'       => substr((string)$r['SavedAt'], 0, 19),
            'reason'        => (string)$r['Reason'],
            'changedByKind' => (string)$r['ChangedByKind'],
            'name'          => (string)$r['Name'],
            'songsJson'     => (string)$r['SongsJson'],
            'slotsJson'     => isset($r['SlotsJson']) && $r['SlotsJson'] !== null ? (string)$r['SlotsJson'] : null,
        ], $rows);
    }
}

if (!function_exists('setlistVersionsRestore')) {
    /**
     * "Use this version": put a saved copy back onto the live list.
     *
     * ELI5: first photograph what the list says NOW (so this step can itself
     * be undone), then write the saved copy's name, songs and plan back onto
     * the list — both inside one transaction, so a failure changes nothing.
     *
     * The write is the versions family's own targeted single-row UPDATE
     * (UpdatedAt = NOW(), the #1675 session frame, so other devices' watermark
     * comparisons see the restore as a fresh change and pick it up). It can
     * only UPDATE the owner's one existing row — never INSERT one — so a
     * deleted (tombstoned) list can never be resurrected through here; W7's
     * Recently deleted handles those with a fresh id.
     *
     * The list's CURRENT expiry is deliberately left alone: the expiry is a
     * lifecycle setting, not content, and silently re-arming an old expiry
     * could delete the list at a moment the person no longer expects.
     *
     * @return array{status:int, reason:?string, setlist:?array} status 200 and
     *         the restored wire row on success; otherwise an HTTP status and a
     *         machine word (rule #35): 404 version_not_found / setlist_gone,
     *         409 versions_unavailable, 500 restore_failed.
     */
    function setlistVersionsRestore(\mysqli $db, int $userId, string $setlistId, int $versionId): array
    {
        if (!setlistVersionsReady($db)) {
            return ['status' => 409, 'reason' => 'versions_unavailable', 'setlist' => null];
        }

        $stmt = $db->prepare(
            'SELECT Name, SongsJson, SlotsJson FROM tblUserSetlistVersions
              WHERE Id = ? AND UserId = ? AND SetlistId = ? AND KeepUntil >= UTC_TIMESTAMP() LIMIT 1'
        );
        $stmt->bind_param('iis', $versionId, $userId, $setlistId);
        $stmt->execute();
        $version = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($version === null) {
            return ['status' => 404, 'reason' => 'version_not_found', 'setlist' => null];
        }

        $hasSlots = function_exists('setlistSlotsColumnReady') && setlistSlotsColumnReady($db);

        $db->begin_transaction();
        try {
            /* The live row, locked so a concurrent sync cannot slip between
               the photograph and the write. */
            $cur = $db->prepare('SELECT SetlistId FROM tblUserSetlists WHERE UserId = ? AND SetlistId = ? LIMIT 1 FOR UPDATE');
            $cur->bind_param('is', $userId, $setlistId);
            $cur->execute();
            $live = $cur->get_result()->fetch_assoc();
            $cur->close();
            if ($live === null) {
                $db->rollback();
                return ['status' => 404, 'reason' => 'setlist_gone', 'setlist' => null];
            }

            /* Save the current copy FIRST (W6: "Use this version saves the
               current copy first"). The dedupe may skip it when it is already
               the newest saved copy — that is fine; a thrown error is not,
               and aborts the restore. */
            setlistVersionsSaveCurrent($db, $userId, $setlistId, 'overwritten', 'owner', null);

            $name      = mb_substr((string)$version['Name'], 0, 200);
            $songsJson = (string)$version['SongsJson'];
            if ($hasSlots) {
                $slotsJson = isset($version['SlotsJson']) && $version['SlotsJson'] !== null
                    ? (string)$version['SlotsJson'] : null;
                $upd = $db->prepare(
                    'UPDATE tblUserSetlists
                        SET Name = ?, SongsJson = ?, SlotsJson = ?, UpdatedAt = NOW()
                      WHERE UserId = ? AND SetlistId = ? LIMIT 1'
                );
                $upd->bind_param('sssis', $name, $songsJson, $slotsJson, $userId, $setlistId);
            } else {
                $upd = $db->prepare(
                    'UPDATE tblUserSetlists
                        SET Name = ?, SongsJson = ?, UpdatedAt = NOW()
                      WHERE UserId = ? AND SetlistId = ? LIMIT 1'
                );
                $upd->bind_param('ssis', $name, $songsJson, $userId, $setlistId);
            }
            $upd->execute();
            $upd->close();

            $db->commit();
        } catch (\Throwable $e) {
            try { $db->rollback(); } catch (\Throwable $_e) { /* connection already gone */ }
            error_log('[setlist_versions] restore failed: ' . $e->getMessage());
            return ['status' => 500, 'reason' => 'restore_failed', 'setlist' => null];
        }

        return [
            'status'  => 200,
            'reason'  => null,
            'setlist' => [
                'id'    => $setlistId,
                'name'  => $name,
                'songs' => json_decode($songsJson, true) ?: [],
                'plan'  => function_exists('setlistTemplateDecodePlan')
                    ? setlistTemplateDecodePlan($version['SlotsJson'] ?? null)
                    : null,
            ],
        ];
    }
}

/* ===========================================================================
 * RECENTLY DELETED (#2300 W7, D-036)
 * ===========================================================================
 *
 * ELI5
 * ----
 * When a set list is deleted (or reaches its expiry date) the server first
 * keeps its last copy here, with the reason 'deleted' or 'expired', for 30
 * days. "Recently deleted" lists those copies. "Restore" makes a NEW set list
 * from one (a deleted list's id is dead for ever, so the old id is never
 * reused) and moves the things that belonged to the old one across to it:
 * the people it was shared with, its schedule and its share links. A share
 * link the person had switched off stays switched off. "Delete for good"
 * throws the saved copies away.
 *
 * Everything is schema-gated like the rest of this file: with no versions
 * table nothing is kept and nothing is listed, and a delete behaves exactly as
 * it did before (plan rule 2).
 */

if (!function_exists('setlistVersionsKeepBeforeDelete')) {
    /**
     * Keep the last copy of a set list that is about to be deleted or expire.
     *
     * Throws on a real database error, so the caller can REFUSE the delete —
     * never lose the only copy (plan rule 3). A quiet false means there is
     * nothing to keep here (table absent, row already gone, or the same copy
     * was just kept).
     *
     * @param string $reason 'deleted' or 'expired'
     */
    function setlistVersionsKeepBeforeDelete(\mysqli $db, int $userId, string $setlistId, string $reason): bool
    {
        if ($reason !== 'deleted' && $reason !== 'expired') {
            $reason = 'deleted';
        }
        return setlistVersionsSaveCurrent($db, $userId, $setlistId, $reason, 'owner', null);
    }
}

if (!function_exists('setlistVersionsTableExists')) {
    /** Is a (named, trusted-constant) table present on this install? Remembered per request. */
    function setlistVersionsTableExists(\mysqli $db, string $table): bool
    {
        static $seen = [];
        if (isset($seen[$table])) {
            return $seen[$table];
        }
        try {
            $stmt = $db->prepare(
                'SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
            );
            $stmt->bind_param('s', $table);
            $stmt->execute();
            $seen[$table] = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();
        } catch (\Throwable $_e) {
            if (songRelocateIsTransactionFatal($_e)) { throw $_e; }
            $seen[$table] = false;
        }
        return $seen[$table];
    }
}

if (!function_exists('setlistVersionsDeletedList')) {
    /**
     * The person's set lists that were deleted or expired, still inside their
     * 30 days, newest first — one entry per list (its newest kept copy).
     * A list that is live again under the same id (a copy kept for an expiry
     * that a concurrent request cancelled) is left out.
     *
     * @return array<int,array{setlistId:string,versionId:int,deletedAt:string,
     *               reason:string,name:string,songsJson:string,slotsJson:?string,
     *               keepUntil:string}>
     */
    function setlistVersionsDeletedList(\mysqli $db, int $userId): array
    {
        if (!setlistVersionsReady($db)) {
            return [];
        }
        $stmt = $db->prepare(
            "SELECT v.Id, v.SetlistId, v.SavedAt, v.Reason, v.Name, v.SongsJson, v.SlotsJson, v.KeepUntil
               FROM tblUserSetlistVersions v
              WHERE v.UserId = ? AND v.Reason IN ('deleted','expired') AND v.KeepUntil >= UTC_TIMESTAMP()
                AND NOT EXISTS (SELECT 1 FROM tblUserSetlists s WHERE s.UserId = v.UserId AND s.SetlistId = v.SetlistId)
              ORDER BY v.SavedAt DESC, v.Id DESC"
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            $id = (string)$r['SetlistId'];
            if (isset($seen[$id])) { continue; }
            $seen[$id] = true;
            $out[] = [
                'setlistId' => $id,
                'versionId' => (int)$r['Id'],
                'deletedAt' => substr((string)$r['SavedAt'], 0, 19),
                'reason'    => (string)$r['Reason'],
                'name'      => (string)$r['Name'],
                'songsJson' => (string)$r['SongsJson'],
                'slotsJson' => isset($r['SlotsJson']) && $r['SlotsJson'] !== null ? (string)$r['SlotsJson'] : null,
                'keepUntil' => substr((string)$r['KeepUntil'], 0, 19),
            ];
        }
        return $out;
    }
}

if (!function_exists('setlistVersionsNewId')) {
    /** A fresh set-list id, in the same shape the apps make (a random UUID). */
    function setlistVersionsNewId(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }
}

if (!function_exists('setlistVersionsRestoreDeleted')) {
    /**
     * "Restore": make a NEW set list from a deleted or expired one.
     *
     * One transaction does all of it, or none:
     *   1. lock the kept copy (so two taps, or two devices, cannot both win);
     *   2. create the new list under a fresh id, with NO expiry;
     *   3. move the collaborators, the schedule and the share links to it
     *      (share links keep whatever switched-off / expiry state they had —
     *      this never touches a link's revoked time);
     *   4. move the list's earlier versions across, and use up the kept copy.
     * The old id stays dead for ever (its marker is never removed), so another
     * device that is offline cannot bring the old list back.
     *
     * Restoring the same list twice makes one list: the second call finds no
     * kept copy and answers 404 `deleted_not_found`.
     *
     * @return array{status:int, reason:?string, setlist:?array} status 200 and
     *         {id, oldId, name, songCount}; otherwise an HTTP status and a
     *         machine word (rule #35): 404 deleted_not_found, 409
     *         versions_unavailable | setlist_live, 500 restore_failed.
     */
    function setlistVersionsRestoreDeleted(\mysqli $db, int $userId, string $oldId): array
    {
        if (!setlistVersionsReady($db)) {
            return ['status' => 409, 'reason' => 'versions_unavailable', 'setlist' => null];
        }
        $hasSlots   = function_exists('setlistSlotsColumnReady') && setlistSlotsColumnReady($db);
        $hasCollab  = setlistVersionsTableExists($db, 'tblSetlistCollaborators');
        $hasSched   = setlistVersionsTableExists($db, 'tblSetlistSchedule');
        $hasShared  = setlistVersionsTableExists($db, 'tblSharedSetlists');

        $db->begin_transaction();
        try {
            $stmt = $db->prepare(
                "SELECT Id, Name, SongsJson, SlotsJson FROM tblUserSetlistVersions
                  WHERE UserId = ? AND SetlistId = ? AND Reason IN ('deleted','expired') AND KeepUntil >= UTC_TIMESTAMP()
                  ORDER BY SavedAt DESC, Id DESC LIMIT 1 FOR UPDATE"
            );
            $stmt->bind_param('is', $userId, $oldId);
            $stmt->execute();
            $copy = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($copy === null) {
                $db->rollback();
                return ['status' => 404, 'reason' => 'deleted_not_found', 'setlist' => null];
            }
            $live = $db->prepare('SELECT 1 FROM tblUserSetlists WHERE UserId = ? AND SetlistId = ? LIMIT 1');
            $live->bind_param('is', $userId, $oldId);
            $live->execute();
            $isLive = $live->get_result()->fetch_row() !== null;
            $live->close();
            if ($isLive) {
                $db->rollback();
                return ['status' => 409, 'reason' => 'setlist_live', 'setlist' => null];
            }

            $newId     = setlistVersionsNewId();
            $name      = mb_substr((string)$copy['Name'], 0, 200);
            $songsJson = (string)$copy['SongsJson'];
            $slotsJson = isset($copy['SlotsJson']) && $copy['SlotsJson'] !== null ? (string)$copy['SlotsJson'] : null;

            /* @setlist-version-exempt: creates a brand-new list under a fresh id (nothing is
               replaced); the kept copy it comes from is moved across in this same transaction. */
            if ($hasSlots) {
                $ins = $db->prepare(
                    'INSERT INTO tblUserSetlists (UserId, SetlistId, Name, SongsJson, SlotsJson, CreatedAt, UpdatedAt)
                     VALUES (?, ?, ?, ?, ?, NOW(), NOW())'
                );
                $ins->bind_param('issss', $userId, $newId, $name, $songsJson, $slotsJson);
            } else {
                $ins = $db->prepare(
                    'INSERT INTO tblUserSetlists (UserId, SetlistId, Name, SongsJson, CreatedAt, UpdatedAt)
                     VALUES (?, ?, ?, ?, NOW(), NOW())'
                );
                $ins->bind_param('isss', $userId, $newId, $name, $songsJson);
            }
            $ins->execute();
            $ins->close();

            if ($hasCollab) {
                $u = $db->prepare('UPDATE tblSetlistCollaborators SET SetlistId = ? WHERE SetlistOwnerId = ? AND SetlistId = ?');
                $u->bind_param('sis', $newId, $userId, $oldId);
                $u->execute();
                $u->close();
            }
            if ($hasSched) {
                $u = $db->prepare('UPDATE tblSetlistSchedule SET SetlistId = ? WHERE UserId = ? AND SetlistId = ?');
                $u->bind_param('sis', $newId, $userId, $oldId);
                $u->execute();
                $u->close();
            }
            if ($hasShared) {
                /* Only the pointer moves. RevokedAt / ExpiresAt are never written here,
                   so a link the person had switched off stays switched off. */
                $u = $db->prepare('UPDATE tblSharedSetlists SET SourceSetlistId = ? WHERE OwnerUserId = ? AND SourceSetlistId = ?');
                $u->bind_param('sis', $newId, $userId, $oldId);
                $u->execute();
                $u->close();
            }

            /* The list's other earlier versions follow it; the deleted/expired copies are used up. */
            $mv = $db->prepare(
                "UPDATE tblUserSetlistVersions SET SetlistId = ?
                  WHERE UserId = ? AND SetlistId = ? AND Reason NOT IN ('deleted','expired')"
            );
            $mv->bind_param('sis', $newId, $userId, $oldId);
            $mv->execute();
            $mv->close();
            $rm = $db->prepare(
                "DELETE FROM tblUserSetlistVersions WHERE UserId = ? AND SetlistId = ? AND Reason IN ('deleted','expired')"
            );
            $rm->bind_param('is', $userId, $oldId);
            $rm->execute();
            $rm->close();

            $db->commit();
        } catch (\Throwable $e) {
            try { $db->rollback(); } catch (\Throwable $_e) { /* connection already gone */ }
            error_log('[setlist_versions] restore-deleted failed: ' . $e->getMessage());
            return ['status' => 500, 'reason' => 'restore_failed', 'setlist' => null];
        }

        $songs = json_decode($songsJson, true);
        return [
            'status'  => 200,
            'reason'  => null,
            'setlist' => [
                'id'        => $newId,
                'oldId'     => $oldId,
                'name'      => $name,
                'songCount' => is_array($songs) ? count($songs) : 0,
            ],
        ];
    }
}

if (!function_exists('setlistVersionsDeleteForever')) {
    /**
     * "Delete for good": throw away every kept copy of ONE deleted list.
     * Only that person's own copies of a list that is not live; a live list's
     * earlier versions are never touched by this.
     *
     * @return array{status:int, reason:?string, removed:int} 404
     *         deleted_not_found (nothing of that list is kept), 409 setlist_live
     *         | versions_unavailable.
     */
    function setlistVersionsDeleteForever(\mysqli $db, int $userId, string $setlistId): array
    {
        if (!setlistVersionsReady($db)) {
            return ['status' => 409, 'reason' => 'versions_unavailable', 'removed' => 0];
        }
        $live = $db->prepare('SELECT 1 FROM tblUserSetlists WHERE UserId = ? AND SetlistId = ? LIMIT 1');
        $live->bind_param('is', $userId, $setlistId);
        $live->execute();
        $isLive = $live->get_result()->fetch_row() !== null;
        $live->close();
        if ($isLive) {
            return ['status' => 409, 'reason' => 'setlist_live', 'removed' => 0];
        }
        $rm = $db->prepare('DELETE FROM tblUserSetlistVersions WHERE UserId = ? AND SetlistId = ?');
        $rm->bind_param('is', $userId, $setlistId);
        $rm->execute();
        $removed = (int)$rm->affected_rows;
        $rm->close();
        if ($removed === 0) {
            return ['status' => 404, 'reason' => 'deleted_not_found', 'removed' => 0];
        }
        return ['status' => 200, 'reason' => null, 'removed' => $removed];
    }
}

if (!function_exists('setlistVersionsBlankUnavailable')) {
    /**
     * Public-domain rule (#57 / #2280): blank the title and number of every
     * song the viewer may not see, in place, and say which ones they were.
     * `$groups` is a list of arrays that each hold a `songs` list.
     *
     * @param array<int,array{songs:array}> $groups
     * @return string[] the unavailable song ids (empty when none, or when the rule is off)
     */
    function setlistVersionsBlankUnavailable(\mysqli $db, array &$groups): array
    {
        if (!function_exists('pdScopeUnavailableSongIds')) {
            return [];
        }
        $ids = [];
        foreach ($groups as $g) {
            foreach ((array)($g['songs'] ?? []) as $s) {
                if (is_array($s) && !empty($s['id'])) { $ids[] = (string)$s['id']; }
            }
        }
        if ($ids === []) {
            return [];
        }
        $unavailable = pdScopeUnavailableSongIds($db, $ids);
        if ($unavailable === []) {
            return [];
        }
        $dead = array_flip($unavailable);
        foreach ($groups as &$g) {
            foreach ($g['songs'] as &$s) {
                if (is_array($s) && isset($dead[(string)($s['id'] ?? '')])) {
                    $s['title'] = '';
                    $s['number'] = 0;
                    $s['unavailable'] = true;
                }
            }
            unset($s);
        }
        unset($g);
        return $unavailable;
    }
}
