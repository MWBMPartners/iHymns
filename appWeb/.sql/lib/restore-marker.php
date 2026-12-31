<?php

declare(strict_types=1);

/**
 * iHymns — mark a database restore that has not finished
 * ======================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a restore empties every table and fills it again, so for a while there
 * are no accounts, which looks like a brand new site. While it runs we leave a
 * note in the database, so the first-install pages stay closed.
 *
 * The note is a table, not a file, because the sites share one database. A
 * restore that is cut off, or that fails and cannot be undone, leaves it there.
 * It only matters while there are no accounts. The restore does not drop it and
 * the backup does not copy it. The next restore that loads a whole backup removes it.
 *
 * @see appWeb/public_html/manage/includes/auth.php  needsSetup()
 */

const IHYMNS_RESTORE_MARKER_TABLE = 'tblRestoreInProgress';

/** Leave the note. Returns the name of this run's entry. */
function ihymnsRestoreMarkerSet(\mysqli $db): string
{
    $db->query('CREATE TABLE IF NOT EXISTS `' . IHYMNS_RESTORE_MARKER_TABLE . '` (
        `Token` CHAR(32) NOT NULL PRIMARY KEY,
        `StartedAt` DATETIME NOT NULL
    ) ENGINE=InnoDB');
    $token = bin2hex(random_bytes(16));
    $stmt = $db->prepare('INSERT INTO `' . IHYMNS_RESTORE_MARKER_TABLE . '` (`Token`, `StartedAt`) VALUES (?, UTC_TIMESTAMP())');
    $stmt->bind_param('s', $token);
    $stmt->execute();
    $stmt->close();
    return $token;
}

/**
 * Remove a note. Pass this run's name when the database is only back as it was
 * (which may itself be what an earlier cut-off run left), or null after a
 * restore that loaded a whole backup, which removes every note. Never throws.
 * Returns false when it could not do so: a note left behind holds the daily
 * account deletion run.
 */
function ihymnsRestoreMarkerClear(\mysqli $db, ?string $token): bool
{
    try {
        if ($token !== null) {
            $stmt = $db->prepare('DELETE FROM `' . IHYMNS_RESTORE_MARKER_TABLE . '` WHERE `Token` = ?');
            $stmt->bind_param('s', $token);
            $stmt->execute();
            $stmt->close();
            if ((int)$db->query('SELECT COUNT(*) FROM `' . IHYMNS_RESTORE_MARKER_TABLE . '`')->fetch_row()[0] > 0) {
                return true;   /* another run's note stays */
            }
        }
        $db->query('DROP TABLE IF EXISTS `' . IHYMNS_RESTORE_MARKER_TABLE . '`');
        return true;
    } catch (\Throwable $e) {
        error_log('[restore] the "restore in progress" note could not be removed: ' . $e->getMessage());
        return false;
    }
}

/* =========================================================================
 * PAUSING THE SITES WHILE THE DATABASE IS REPLACED (#2375, step 4)
 *
 * A file, not a setting: the settings table is one of the things being
 * replaced. includes/maintenance.php reads it on each site and shows the
 * maintenance page. It is ignored after two hours, so a restore that is killed
 * cannot close the sites for good.
 * ========================================================================= */

/** The same name as MAINTENANCE_RESTORE_PAUSE_FILE in includes/maintenance.php (a test checks). */
const IHYMNS_RESTORE_PAUSE_FILE = 'restore-in-progress.pause';

/** Pause the sites, or start the two hours again. Returns this run's token; throws when it cannot. */
function ihymnsRestorePauseSet(string $dataShare, ?string $token = null): string
{
    $token ??= bin2hex(random_bytes(16));
    $path = $dataShare . '/' . IHYMNS_RESTORE_PAUSE_FILE;
    if (@file_put_contents($path, $token) !== strlen($token)) {
        throw new \RuntimeException('the file that pauses the sites could not be written (is data_share/ writable?).');
    }
    return $token;
}

/** Let the sites run again, unless a later restore has since paused them. */
function ihymnsRestorePauseClear(string $dataShare, string $token): void
{
    $path = $dataShare . '/' . IHYMNS_RESTORE_PAUSE_FILE;
    if (is_file($path) && file_get_contents($path) === $token && !@unlink($path)) {
        error_log('[restore] the file that pauses the sites could not be removed: ' . $path);
    }
}
