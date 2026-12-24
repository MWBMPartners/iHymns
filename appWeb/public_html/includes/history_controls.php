<?php

declare(strict_types=1);

/**
 * history_controls.php - pause, clear and remove for "recently viewed" (#2300 phase W14)
 * ============================================================================
 *
 * ELI5
 * ----
 * Every time a signed-in person opens a song, the site writes down "this person viewed this song". Three controls
 * let that person take charge of the list:
 *   - PAUSE: while it is on, new views are still counted for the song (so "most popular" stays right) but the
 *     person's name is left off them.
 *   - REMOVE one song: take the person's name off every past view of that one song.
 *   - CLEAR: take the person's name off every past view.
 * Remove and clear never delete the view rows themselves: a row with no person still counts towards how popular a
 * song is and towards church licence reports (account rewrite A5, fact 14 of docs/plans/accounts-ux-2300.md).
 *
 * Detailed
 * --------
 * ONE shared core (rules #22, #48): the api.php actions `song_view`, `song_history_backfill`, `song_history_clear`,
 * `song_history_remove` and `song_history_pause` all come here, so "paused means no row with that person from any
 * path" is decided in one place.
 *
 * The pause is the account setting `privacy.pauseHistory` (profile_registry.php). It is stored in the same table as
 * every other small account setting (`tblUserProfileItems`), written through the ONE profile writer, so another device
 * learns of it through the normal pull when the wider settings sync is on. It does NOT depend on that sync being on:
 * the `song_history_pause` action saves it straight to the account, and the server reads it back here on every view.
 * Where the table does not exist yet (an install that has not run the foundation migration) there is nowhere to keep
 * it: api.php refuses with `history_pause_unavailable` and nothing changes, which is how the site behaved before.
 *
 * If reading the setting FAILS (database trouble), the safe answer is "paused": a view is then recorded without the
 * person rather than with them. Privacy fails closed; a song count is not lost either way.
 *
 * @see appWeb/public_html/api.php            the five actions
 * @see tests/php/test-history-controls.php   the guard that no path writes a person onto a view while paused
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'profile_sync.php';   /* profileItemRead() */

/** The registry id of the setting; the guard checks it exists in profile_registry.php. */
const HISTORY_PAUSE_SECTION = 'privacy';
const HISTORY_PAUSE_KEY     = 'pauseHistory';

if (!function_exists('historyPausedFor')) {
    /**
     * Has this person paused their history?
     *
     * ELI5: look the switch up. Not set, or never saved: not paused. Cannot be read: treat as paused (see file header).
     */
    function historyPausedFor(\mysqli $db, int $userId): bool
    {
        try {
            return profileItemRead($db, $userId, HISTORY_PAUSE_SECTION, HISTORY_PAUSE_KEY) === true;
        } catch (\Throwable $e) {
            error_log('[history_controls] could not read the pause setting: ' . $e->getMessage());
            return true;
        }
    }
}

if (!function_exists('historyViewPersonId')) {
    /**
     * Whose name goes on a NEW view? The person's id, or null (an anonymous view) while their history is paused.
     *
     * Every path that is about to write `tblSongHistory.UserId` for a person passes the id through here first.
     *
     * @param ?int $userId the signed-in person's id, or null for an anonymous view
     */
    function historyViewPersonId(\mysqli $db, ?int $userId): ?int
    {
        if ($userId === null) {
            return null;
        }
        return historyPausedFor($db, $userId) ? null : $userId;
    }
}

if (!function_exists('historyPauseChanges')) {
    /**
     * PURE: the one change that turns the pause on or off, in the shape the account's small-settings writer takes.
     *
     * The write itself is done by api.php (`song_history_pause`) through profileSyncApply(), the ONE door for saving
     * small account settings (tests/php/test-account-foundation-gating.php keeps every other file out of it).
     *
     * @return list<array{section:string,key:string,op:string,value:bool}>
     */
    function historyPauseChanges(bool $paused): array
    {
        return [[
            'section' => HISTORY_PAUSE_SECTION,
            'key'     => HISTORY_PAUSE_KEY,
            'op'      => 'set',
            'value'   => $paused,
        ]];
    }
}

if (!function_exists('historyClearForPerson')) {
    /**
     * Take the person's name off every past view. The rows stay (they still count). Returns how many rows were unlinked.
     */
    function historyClearForPerson(\mysqli $db, int $userId): int
    {
        $stmt = $db->prepare('UPDATE tblSongHistory SET UserId = NULL WHERE UserId = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $n = (int)$stmt->affected_rows;
        $stmt->close();
        return $n;
    }
}

if (!function_exists('historyRemoveSongForPerson')) {
    /**
     * Take the person's name off every past view of ONE song. The rows stay. Returns how many rows were unlinked.
     */
    function historyRemoveSongForPerson(\mysqli $db, int $userId, string $songId): int
    {
        $stmt = $db->prepare('UPDATE tblSongHistory SET UserId = NULL WHERE UserId = ? AND SongId = ?');
        $stmt->bind_param('is', $userId, $songId);
        $stmt->execute();
        $n = (int)$stmt->affected_rows;
        $stmt->close();
        return $n;
    }
}

if (!function_exists('historySongIdValid')) {
    /** The same shape every other song id check in api.php accepts. */
    function historySongIdValid(string $songId): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_-]{1,32}$/', $songId);
    }
}
