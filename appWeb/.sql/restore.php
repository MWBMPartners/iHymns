<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — Database Restore (#405)
 *
 * Restores the database from a compressed SQL dump produced by
 * appWeb/.sql/backup.php. Destructive — replaces every table in the
 * schema. Requires confirm=1 (web) or --confirm (CLI) AND a backup
 * filename (basename only; the directory is fixed to the backup dir
 * for safety).
 *
 * In order (#2375, docs/plans/backup-restore-2375.md):
 *   1. check the whole file, changing nothing (Preview and Pre-flight stop here);
 *   2. take a snapshot of the database as it is and check that too: without one,
 *      nothing is changed (only the command line can skip it);
 *   3. remove every view and table, then load the file, with link checking off;
 *   4. check the row counts; report any row pointing at a missing row;
 *   5. if 3 or 4 failed, put the snapshot back the same way;
 *   6. after a successful restore: move waiting account deletions back, erase
 *      again the accounts deleted since (#2491), put the song-count triggers back and recount, sign everyone out (D-201), and list
 *      the database cards still to run. When the snapshot is put back, accounts
 *      erased since it are erased again too.
 * One restore at a time (a named lock in the database).
 * If the waiting deletions cannot be moved back, the "restore in progress" note
 * is left, which holds the daily deletion run until they have been.
 * The sites are paused (maintenance page) from just before step 3 until the end.
 * They stay paused, for two hours at most, if the database could not be put back.
 * A refused or failed restore throws (the command line exits with 1), so the
 * Setup page shows an error and records one.
 * The reading and loading functions are in lib/db-dump.php.
 *
 * ENCRYPTED FILES (#2521): opened with this server's master key, read once at
 * the start. A file made elsewhere needs its recovery key: the "recovery key for
 * this file" box, or --key-file=PATH on the command line. The key is used for
 * this run only, and never stored, logged or printed.
 *
 * USAGE:
 *   CLI:   php appWeb/.sql/restore.php --file=ihymns-backup-20260418-102030.sql.gz --confirm
 *          (add --key-file=PATH for a file made with another server's key)
 *   Web:   the Restore form on /manage/setup-database.php. A POST only (#2260): a restore
 *          also needs the word RESTORE typed, compared here before anything is changed.
 *
 * @requires PHP 8.1+, mysqli, zlib
 */

$isCli = (php_sapi_name() === 'cli');

if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

if (!function_exists('output')) {
    function output(string $msg): void {
        global $isCli;
        echo $msg . ($isCli ? "\n" : "<br>\n");
        if (!$isCli) flush();
    }
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'db-dump.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'restore-signout.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'site-folder.php';

/* The site's shared code (rule #41). The Setup page says where it is. On the command line, search:
   the web folder is public_html_beta or public_html_dev on some sites (#2534). */
$_restoreIncludes = ihymnsSiteFolder(dirname(__DIR__), ['includes/account_erasure_record.php',
    'includes/account_deletion.php', 'includes/activity_log_keep.php', 'includes/api_tokens.php']) . '/includes';

/* Words from the backup file or the database, ready to print. On the Setup page the output is
   HTML, so they are escaped there. A refusal's message is not: the page escapes that itself. */
$_shown = static fn(string $text): string => $isCli ? $text : htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

/* Every refusal and failure ends here. Say nothing was changed only when that is so. */
$_restoreFail = static function (string $message) use ($isCli): never {
    if ($isCli) {
        output('ERROR: ' . $message);
        exit(1);
    }
    throw new \RuntimeException($message);
};

/* ---- Load credentials ---- */
$credentialsFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credentialsFile)) {
    $_restoreFail('Credentials file not found.');
}
require_once $credentialsFile;

/* ---- Resolve source file ---- */
$backupDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data_share' . DIRECTORY_SEPARATOR . 'backups';

$requestedFile = '';
if ($isCli) {
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with($arg, '--file=')) $requestedFile = substr($arg, 7);
    }
} else {
    $requestedFile = (string)($_POST['file'] ?? '');
}

/* Strip any path component — filename only; keep restore scoped to the
   backup directory. A basename check also blocks "../" traversal. */
$requestedFile = basename(trim($requestedFile));
if (!ihymnsBackupNameValid($requestedFile)) {
    $_restoreFail('No (or invalid) backup filename specified. Expected form: ihymns-backup-YYYYMMDD-HHMMSS.sql, .sql.gz or .sql.gz.enc');
}

$source = $backupDir . DIRECTORY_SEPARATOR . $requestedFile;
if (!file_exists($source)) {
    $_restoreFail('Backup file not found: ' . $requestedFile);
}

/* ---- Mode flags (confirm / preflight / skip-snapshot) ----
 * preflight: check the file and print a summary without changing anything.
 * confirm:   actually run the restore (ignored without confirm flag).
 * skip-snapshot: command line only. Without a snapshot there is no way back.
 */
$confirmed = false;
$preflight = false;
$skipSnapshot = false;
if ($isCli) {
    foreach ($argv ?? [] as $arg) {
        if ($arg === '--confirm') $confirmed = true;
        if ($arg === '--preflight') $preflight = true;
        if ($arg === '--skip-snapshot') $skipSnapshot = true;
    }
} else {
    $confirmed = (($_POST['confirm']   ?? '') === '1');
    $preflight = (($_POST['preflight'] ?? '') === '1');
    /* #2260: the typed word, checked on the server. The Setup page has checked the token. */
    if ($confirmed && !$preflight
        && (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['confirm_word'] ?? null) !== 'RESTORE')) {
        $_restoreFail('The word RESTORE was not typed, so nothing has been changed.');
    }
}

output('Source: ' . $requestedFile . ' (' . number_format((int)filesize($source)) . ' bytes)');
output('Shared code from: ' . $_shown(basename(dirname($_restoreIncludes)) . '/includes'));
output('');

/* #2521: the keys, read once, so a restore cannot stop half way for want of one. */
try {
    $_givenKey = null;
    if ($isCli) {
        foreach ($argv ?? [] as $arg) {
            if (str_starts_with($arg, '--key-file=')) {
                $_givenKey = ihymnsBackupReadKeyFile(substr($arg, 11));
            }
        }
    } else {
        $_typed = trim((string)($_POST['recovery_key'] ?? ''));
        unset($_POST['recovery_key']);   /* nothing later in the request needs it */
        if ($_typed !== '') {
            $_givenKey = ihymnsBackupParseRecoveryKey($_typed);
            if ($_givenKey === null) {
                throw new IhymnsDumpError('That is not a recovery key (64 letters and digits).');
            }
            unset($_typed);
        }
    }
} catch (IhymnsDumpError $e) {
    $_restoreFail($e->getMessage() . ' Nothing has been changed.');
}
$_keys = IhymnsBackupKeys::fromServer(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'secrets_master_key.php', $_givenKey);
unset($_givenKey);

/* A large database takes a while; do not stop half way because the browser gave up. */
@set_time_limit(0);
ignore_user_abort(true);

/* ---- 1. Check the whole file first, changing nothing ---- */
output('Checking the backup file…');
/* A mark of the file as checked, compared again just before anything is removed. */
$_sourceMark = hash_file('sha256', $source);
try {
    $backup = ihymnsDumpCheck($source, 65536, $_keys);
} catch (IhymnsDumpError $e) {
    $_restoreFail($e->getMessage() . ' Nothing has been changed.');
}
if ($backup['tables'] === []) {
    $_restoreFail('The file holds no tables. Nothing has been changed.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$_restoreConnect = static function (): \mysqli {
    $connection = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
    $connection->set_charset(defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');
    return $connection;
};
try {
    $mysql = $_restoreConnect();
    $live = ihymnsDumpObjects($mysql);
    $maxPacket = (int)$mysql->query('SELECT @@max_allowed_packet')->fetch_row()[0];
    $mysql->close();
} catch (\Throwable $e) {
    $_restoreFail('Connection failed: ' . $e->getMessage() . ' Nothing has been changed.');
}
$newer = array_values(array_diff(
    array_merge($live['tables'], $live['views']),
    array_map('strval', array_keys($backup['tables'])),
    $backup['views']
));

output('  [OK] the file is complete');
if ($backup['takenAt'] !== '') {
    output('  Backup taken ................... ' . $_shown($backup['takenAt']));
}
output('  Tables ......................... ' . count($backup['tables']));
output('  Views .......................... ' . count($backup['views']));
output('  Rows ........................... ' . number_format(array_sum($backup['tables'])));
$top = $backup['tables'];
arsort($top);
output('  Most rows:');
foreach (array_slice($top, 0, 8, true) as $tbl => $rows) {
    output('    ' . $_shown(str_pad((string)$tbl, 30)) . number_format($rows));
}
if ($newer !== []) {
    output('  In the database now but NOT in this backup (a restore removes them):');
    output('    ' . $_shown(implode(', ', $newer)));
}
if ($backup['skipped'] !== []) {
    output('  A very old backup wrote these views as if they were tables. A view holds no data, so');
    output('  their rows are left out; the database cards make the views again:');
    output('    ' . $_shown(implode(', ', array_keys($backup['skipped']))));
}
if ($backup['format'] < 2) {
    output('  This is an older kind of backup: a time inside the autumn clock-change hour may');
    output('  come back one hour out, and two decimal-number columns keep about six digits.');
}
output('');

if ($backup['longest'] + 1024 > $maxPacket) {
    $_restoreFail('The database server only accepts instructions up to ' . number_format($maxPacket)
        . ' bytes, and this file has one of ' . number_format($backup['longest'])
        . ' bytes (server setting max_allowed_packet). Nothing has been changed.');
}

if ($preflight) {
    output('PRE-FLIGHT ONLY — nothing has been restored.');
    return;
}

if (!$confirmed) {
    output('DRY RUN — nothing has been restored.');
    output('Press Restore (or re-run with --confirm on the command line) to proceed.');
    return;
}

/* One restore at a time: two at once would load over each other and both could report
   success. A named lock, held on its own connection until this run ends. */
try {
    $_lock = $_restoreConnect();
    $_lock->query('SET SESSION wait_timeout = 28800');   /* it sits idle while the other connections work */
    $_gotLock = (int)$_lock->query("SELECT GET_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE()))), 0)")->fetch_row()[0] === 1;
} catch (\Throwable $e) {
    $_restoreFail('The restore could not start: ' . $e->getMessage() . ' Nothing has been changed.');
}
if (!$_gotLock) {
    $_restoreFail('Another restore is running. Nothing has been changed.');
}

/* ---- 2. Snapshot of the database as it is, checked like any other file ----
 * backup.php runs inside its own function so that its variables cannot
 * replace ours. */
$snapshot = null;
if ($skipSnapshot) {
    output('Snapshot skipped (--skip-snapshot): a failed restore cannot be undone.');
} else {
    output('Taking pre-restore snapshot of current state…');
    $_takeSnapshot = static function () use ($source): ?string {
        // The backup being restored is never removed by the snapshot's retention step.
        $_keepBackup = $source;
        $_noPrune = true;
        include __DIR__ . DIRECTORY_SEPARATOR . 'backup.php';
        return (!empty($backupOk) && isset($filepath) && is_file($filepath)) ? $filepath : null;
    };
    $why = 'the backup did not finish.';
    try {
        $snapshot = $_takeSnapshot();
        if ($snapshot !== null) {
            $snapshotHolds = ihymnsDumpCheck($snapshot, 65536, $_keys);
        }
    } catch (\Throwable $e) {
        $why = $e->getMessage();
        $snapshot = null;
    }
    if ($snapshot === null) {
        $_restoreFail('No snapshot could be taken: ' . $why . ' Nothing has been changed.');
    }
    /* The snapshot is the way back, so it has to be loadable too. */
    if ($snapshotHolds['longest'] + 1024 > $maxPacket) {
        $_restoreFail('The snapshot of the database as it is now (' . basename($snapshot) . ') has an instruction of '
            . number_format($snapshotHolds['longest']) . ' bytes, more than the ' . number_format($maxPacket)
            . ' bytes the database server accepts (server setting max_allowed_packet), so it could not be put back. '
            . 'Nothing has been changed.');
    }
    output('  [OK] pre-restore snapshot: ' . basename($snapshot));
}
output('');

/* ---- 3 + 4. Load, then count ---- */
$_alive = null;   /* set once the sites are paused */
$_loadAndCount = static function (string $path, array $expected) use ($_restoreConnect, $_keys, &$_alive): \mysqli {
    $connection = $_restoreConnect();
    $inserted = ihymnsDumpLoad($connection, $path, $_keys, $_alive);
    foreach ($expected as $table => $rows) {
        if (($inserted[$table] ?? -1) !== $rows) {
            throw new \RuntimeException('table ' . $table . ': ' . number_format($inserted[$table] ?? 0)
                . ' rows loaded, ' . number_format($rows) . ' in the file');
        }
    }
    return $connection;
};

/* From here the accounts are gone for a while: keep the first-install pages closed. */
try {
    $_note = $_restoreConnect();
    $_marker = ihymnsRestoreMarkerSet($_note);
    $_note->close();
} catch (\Throwable $e) {
    $_restoreFail('The restore could not start: ' . $e->getMessage() . ' Nothing has been changed.');
}
/* Remove the note: this run's (null: every one). A new connection: the loading one has its own settings. */
$_restoreWhole = static function (?string $which) use ($_restoreConnect): bool {
    try {
        $connection = $_restoreConnect();
        $removed = ihymnsRestoreMarkerClear($connection, $which);
        $connection->close();
        return $removed;
    } catch (\Throwable $e) {
        error_log('[restore] the "restore in progress" note could not be removed: ' . $e->getMessage());
        return false;
    }
};
/* Every site shows the maintenance page while the data is being replaced. */
$dataShare = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data_share';
try {
    $_pause = ihymnsRestorePauseSet($dataShare);
    $_alive = ihymnsRestorePauseKeepAlive($dataShare, $_pause);
} catch (\Throwable $e) {
    $_restoreWhole($_marker);
    $_restoreFail('The restore could not start: ' . $e->getMessage() . ' Nothing has been changed.');
}

/* #2491: note every erased account before the data is replaced, so that it can be
   erased again if the file brings it back. A site without the feature has no such file. */
$_erasures = $_restoreIncludes . '/account_erasure_record.php';
if (is_file($_erasures)) {
    require_once $_erasures;
    try {
        $connection = $_restoreConnect();
        accountErasureRememberAll($connection, $dataShare);
        $connection->close();
    } catch (\mysqli_sql_exception $e) {
        /* A database being rescued may have no accounts table to read. The file already noted stays. */
        output('  [NOTE] erased accounts could not be read from the database as it is now.');
    } catch (\Throwable $e) {
        $_restoreWhole($_marker);
        ihymnsRestorePauseClear($dataShare, $_pause);
        $_restoreFail('The restore could not start: ' . $e->getMessage() . ' Nothing has been changed.');
    }
} else {
    output('  [NOTE] deleted accounts will not be erased again: includes/account_erasure_record.php was not found.');
}

/* Backups do not hold triggers, so they go with their tables. Install them again and
   recount. A host that refuses triggers is a note; the site still counts for itself. */
$_songCounts = static function () use ($_restoreConnect, $_shown): void {
    try {
        $connection = $_restoreConnect();
        $columns = (int)$connection->query(
            "SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE()
              AND ((`TABLE_NAME` = 'tblSongbooks' AND `COLUMN_NAME` = 'SongCount')
                OR (`TABLE_NAME` = 'tblSongs' AND `COLUMN_NAME` = 'SongbookAbbr'))"
        )->fetch_row()[0];
        if ($columns === 2) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'songcount-triggers.php';
            $say = static function (string $line) use ($_shown): void {
                output('  ' . $_shown($line));
            };
            ihymnsSongCountTriggersInstall($connection, $say);
            ihymnsSongCountRecompute($connection, $say);
        }
        $connection->close();
    } catch (\Throwable $e) {
        output('  [NOTE] the song-count triggers were not put back: ' . $_shown($e->getMessage())
            . ' Run the "SongCount Triggers" card on /manage/setup-database.');
    }
};
/* A failure that leaves the database incomplete keeps the sites paused. */
$_keepPaused = static function () use ($dataShare, $_pause): string {
    try {
        ihymnsRestorePauseSet($dataShare, $_pause);
    } catch (\Throwable $e) {
        error_log('[restore] ' . $e->getMessage());
    }
    return ' The sites stay paused (maintenance page) for two hours, or until a restore succeeds.';
};

/* A connection for the work after a load. The data is already replaced by then, so a
   database that does not answer at once is tried again before giving up. */
$_reconnect = static function () use ($_restoreConnect): \mysqli {
    for ($try = 1; ; $try++) {
        try {
            $connection = $_restoreConnect();
            $connection->query('SET FOREIGN_KEY_CHECKS = 1');
            return $connection;
        } catch (\Throwable $e) {
            if ($try >= 3) {
                throw $e;
            }
            sleep($try);
        }
    }
};

/* #2491: an account deleted after the loaded file was made has just come back. Erase it
   again. Used after the backup is loaded, and after the snapshot is put back.
   $since says which file that was. Returns what went wrong. */
$_eraseAgain = static function (\mysqli $db, string $since = 'since this backup was made') use ($dataShare): array {
    if (!function_exists('accountErasureApply')) {
        return [];
    }
    $wrong = [];
    try {
        $unreadable = accountErasureUnreadableLines($dataShare);
        if ($unreadable > 0) {
            output('  [NOTE] ' . $unreadable . ' line(s) of data_share/erased-accounts.txt could not be read: check by hand that no deleted account is back.');
        }
        $erasure = accountErasureApply($db, $dataShare);
        if ($erasure['erased'] !== []) {
            output('  [OK] ' . count($erasure['erased']) . ' account(s) deleted ' . $since . ' have been erased again');
            foreach ($erasure['erased'] as $id) {
                if (function_exists('logActivity')) {
                    logActivity('account.delete', 'user', (string)$id, ['via' => 'database_restore']);
                }
            }
        }
        if ($erasure['other'] !== []) {
            output('  [NOTE] check by hand whether these accounts were deleted before: number(s) ' . implode(', ', $erasure['other'])
                . ' are on the record of erased accounts, but were made at a different time. They were left alone.');
        }
        if ($erasure['failed'] !== []) {
            foreach ($erasure['failed'] as $id => $why) {
                error_log('[restore] account ' . $id . ' was not erased again: ' . $why);
            }
            $wrong[] = 'these deleted accounts came back and could not be erased again: number(s) '
                . implode(', ', array_keys($erasure['failed'])) . ' (' . reset($erasure['failed'])
                . '). First press "Apply all pending" on /manage/setup-database, then delete them on /manage/users.';
        }
    } catch (\Throwable $e) {
        $wrong[] = 'accounts deleted ' . $since . ' could not be erased again (' . $e->getMessage() . ').';
    }
    return $wrong;
};

$_stuck = ' Until a restore succeeds, the first-install pages stay closed while there are no accounts; '
    . 'if you cannot sign in, remove the table tblRestoreInProgress in your database tool.';

/* The lock goes if the server drops its idle connection, and another restore could then start. */
try {
    $_stillLocked = (int)$_lock->query("SELECT IS_USED_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE())))) = CONNECTION_ID()")->fetch_row()[0] === 1;
} catch (\Throwable $e) {
    $_stillLocked = false;
}
if (!$_stillLocked) {
    $_restoreWhole($_marker);
    ihymnsRestorePauseClear($dataShare, $_pause);
    $_restoreFail('The restore was stopped before loading: its one-restore-at-a-time lock in the database was lost. '
        . 'Nothing has been changed. Try again.');
}

output('Running restore… (this may take a moment)');
$problem = null;
try {
    if (!is_file($source) || hash_file('sha256', $source) !== $_sourceMark) {
        throw new IhymnsDumpUntouched('The backup file was changed or removed after it was checked.');
    }
    $mysql = $_loadAndCount($source, $backup['tables']);
} catch (IhymnsDumpUntouched $e) {
    $_restoreWhole($_marker);
    ihymnsRestorePauseClear($dataShare, $_pause);
    $_restoreFail('The restore could not start: ' . $e->getMessage() . ' Nothing has been changed.');
} catch (\Throwable $e) {
    $problem = $e->getMessage();
}

/* ---- 5. Failed: put the snapshot back by the same code ---- */
if ($problem !== null) {
    output('  [FAIL] ' . $_shown($problem));
    if ($snapshot === null) {
        $_restoreFail('The restore failed (' . $problem . '). The database is now incomplete, and no snapshot was taken.' . $_keepPaused() . $_stuck);
    }
    output('  Putting the database back as it was…');
    try {
        $_loadAndCount($snapshot, $snapshotHolds['tables'])->close();
    } catch (\Throwable $e) {
        $_restoreFail('The restore failed (' . $problem . '), and the database could not be put back (' . $e->getMessage()
            . '). The database is incomplete. Restore ' . basename($snapshot) . '.' . $_keepPaused() . $_stuck);
    }
    $_restoreWhole($_marker);
    $_songCounts();
    /* An account may have been erased after the snapshot was taken. */
    try {
        $connection = $_reconnect();
        $_left = $_eraseAgain($connection, 'since the copy taken before this restore');
        $connection->close();
    } catch (\Throwable $e) {
        $_left = ['accounts deleted since the copy taken before this restore could not be erased again (' . $e->getMessage() . ').'];
    }
    ihymnsRestorePauseClear($dataShare, $_pause);
    $_restoreFail('The restore failed (' . $problem . '). The database has been put back as it was just before (snapshot '
        . basename($snapshot) . ').' . ($_left === [] ? '' : ' Also: ' . implode(' Also: ', $_left)));
}

output('  [OK] ' . number_format(array_sum($backup['tables'])) . ' rows in ' . count($backup['tables']) . ' tables');
try {
    foreach (ihymnsDumpCountDifferences($mysql, $backup['tables']) as $tbl => $found) {
        output('  [NOTE] ' . $_shown((string)$tbl) . ' now has ' . number_format($found) . ' rows, not the ' . number_format($backup['tables'][$tbl])
            . ' loaded: the site may have been in use.');
    }
    foreach (ihymnsDumpBrokenLinks($mysql) as $link => $rows) {
        output('  [NOTE] ' . $_shown((string)$link) . ': ' . number_format($rows) . ' row(s) point at a row that is not there.');
    }
} catch (\Throwable $e) {
    output('  [NOTE] the restored data could not be checked further: ' . $_shown($e->getMessage()));
}
$mysql->close();

/* A clean connection again: the one above was set up for loading. */
try {
    $mysql = $_reconnect();
} catch (\Throwable $e) {
    $_restoreFail('The data was restored, but the database could not be reached afterwards (' . $e->getMessage()
        . '). Not done: waiting account deletions were not moved back; accounts deleted since the backup were not erased again; '
        . 'the song-count triggers and counts were not put back; nobody was signed out; database cards were not checked. '
        . 'Restore the same file again.' . $_keepPaused());
}
$_after = [];   /* what still went wrong once the data was back */

/* #2300 W10: a restored copy may hold waiting 30-day deletions whose cancellations (people signing in
   again) were made after the copy was taken. So every waiting deletion moves 30 days from now and its
   reminder mark is cleared. If that cannot be done, the "restore in progress" note stays: the daily
   deletion run does nothing while it is there, so nobody is erased on an old date. */
$_deletionsMoved = true;
try {
    if (!function_exists('accountDeletionPushAllBack')) {
        /* A site without the 30-day deletion feature has no such file. */
        if (is_file($_restoreIncludes . '/account_deletion.php')) {
            require_once $_restoreIncludes . '/account_deletion.php';
        } else {
            output('  [NOTE] waiting account deletions were not moved back: includes/account_deletion.php was not found.');
        }
    }
    if (function_exists('accountDeletionPushAllBack')) {
        $_adMoved = accountDeletionPushAllBack($mysql);
        if ($_adMoved > 0) {
            output('  [OK] ' . $_adMoved . ' waiting account deletion(s) moved to 30 days from now');
        }
        output('  [NOTE] If the backup was older than today, press "Move all waiting deletions back by 30 days" on /manage/configuration.');
    }
} catch (\Throwable $e) {
    $_deletionsMoved = false;
    $_after[] = 'waiting account deletions could not be moved back (' . $e->getMessage() . '). The daily deletion run does nothing '
        . 'until you press "Move all waiting deletions back by 30 days" on /manage/configuration, or a restore succeeds.';
}
/* #2522: the backup brings back old log lines and the old "how long to keep" choice. The clean-up
   waits 24 hours, so nothing that has just come back goes before someone can look. Set BEFORE the
   "restore in progress" note goes, because that note is what holds the clean-up until then. If the
   wait cannot be set, the note stays. */
$_keepSet = true;
try {
    $_keepCore = $_restoreIncludes . '/activity_log_keep.php';
    if (!is_file($_keepCore)) {
        output('  [NOTE] the 24-hour wait before old activity-log lines are removed was skipped: includes/activity_log_keep.php was not found.');
    } else {
        if (!function_exists('activityLogKeepAfterRestore')) {
            require_once $_keepCore;
        }
        if (activityLogKeepAfterRestore($mysql)) {
            output('  [OK] old activity-log lines will not be removed for 24 hours');
        }
    }
} catch (\Throwable $e) {
    $_keepSet = false;
    $_after[] = 'the clean-up of old activity-log lines could not be put off for 24 hours (' . $e->getMessage()
        . '). The "restore in progress" note has been left in place, so no activity-log lines are removed and the daily deletion run '
        . 'does nothing. Restore the same file again, or press "Move all waiting deletions back by 30 days" on /manage/configuration, '
        . 'which tries the wait again.';
}
if ($_deletionsMoved && $_keepSet && !$_restoreWhole(null)) {
    $_after[] = 'the "restore in progress" note could not be removed, so the daily deletion run is still doing nothing. '
        . 'Press "Move all waiting deletions back by 30 days" on /manage/configuration, or remove the table tblRestoreInProgress in your database tool.';
}

/* #2491 */
array_push($_after, ...$_eraseAgain($mysql));

$_songCounts();

/* #2375, D-201: the file holds the sign-ins of the day it was made, so a device signed out since then
   would work again. Everybody is signed out once. Not best effort: if it cannot be done, say so. */
try {
    ihymnsRestoreSignEveryoneOut($mysql, $_restoreIncludes);
    output('  [OK] everyone has been signed out, including you: sign in again.');
} catch (\Throwable $e) {
    $_after[] = 'not everybody could be signed out (' . $e->getMessage()
        . '). Restore the same file again, or use "Sign out everywhere" for each account.';
}

/* An older backup can predate newer database changes. The Setup page knows which
   cards are still to run; the command line does not load them. */
if (isset($migrationOrder, $migrationProbes) && is_array($migrationOrder)) {
    $pending = [];
    foreach ($migrationOrder as $slug) {
        if (!empty($migrationManual[$slug])) {
            continue;
        }
        try {
            $isPending = !isset($migrationProbes[$slug]) || $migrationProbes[$slug]($mysql) === true;
        } catch (\Throwable $e) {
            $isPending = true;
        }
        if ($isPending) {
            $pending[] = $slug;
        }
    }
    output($pending === []
        ? '  [OK] no database cards are waiting to run'
        : '  [NOTE] database cards still to run (press "Apply all pending"): ' . $_shown(implode(', ', $pending)));
} else {
    output('  [NOTE] Open /manage/setup-database and apply any pending database cards.');
}

ihymnsRestorePauseClear($dataShare, $_pause);
if ($_after !== []) {
    $_restoreFail('The database was restored, but ' . implode(' Also: ', $_after));
}

output('');
output('Re-check /manage/setup-database to verify table counts.');

$mysql->close();
return;
