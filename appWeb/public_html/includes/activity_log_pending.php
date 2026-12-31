<?php

declare(strict_types=1);

/**
 * iHymns — log lines kept while the database is down (#2497)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: if a log line cannot be saved because the database cannot be reached, it
 * is put in a small private file. The next request that can reach the database
 * moves the lines into the table, with the times they really happened.
 *
 * The folder is appWeb/data_share/activity_log/: outside every web folder, not
 * in git, and a deploy does not delete it. All three sites share it, as they
 * share the database; each line says which site it came from. The lines were
 * cleaned before they got here, exactly as a stored line is.
 *
 * At most 5 MB is kept. Past that only the number of lost lines is counted, and
 * that number is logged when the database is back.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

const IHYMNS_LOG_PENDING_MAX_BYTES = 5242880;

/** The most lines one request moves into the table. */
const IHYMNS_LOG_PENDING_BATCH = 200;

/** A claimed file this old belonged to a request that died; another may take it. */
const IHYMNS_LOG_PENDING_STALE_SECONDS = 600;

/** The folder, or null where there is no data_share folder. */
function activityLogPendingDir(): ?string
{
    /* A test names its own folder, as for the erasure record. */
    $share = defined('IHYMNS_DATA_SHARE_DIR') ? (string)IHYMNS_DATA_SHARE_DIR : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data_share';
    return is_dir($share) ? $share . DIRECTORY_SEPARATOR . 'activity_log' : null;
}

/** Run $work while no other request is adding to or taking the files. */
function _activityLogPendingLocked(string $dir, callable $work): mixed
{
    $lock = @fopen($dir . DIRECTORY_SEPARATOR . 'lock', 'c');
    if ($lock === false) {
        return null;
    }
    try {
        return flock($lock, LOCK_EX) ? $work() : null;
    } finally {
        fclose($lock);
    }
}

/** Keep one line. FALSE means it could not be kept at all. */
function activityLogPendingAdd(array $row): bool
{
    $dir = activityLogPendingDir();
    if ($dir === null || (!is_dir($dir) && !@mkdir($dir, 0750) && !is_dir($dir))) {
        return false;
    }
    $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    return (bool)_activityLogPendingLocked($dir, static function () use ($dir, $line): bool {
        $file = $dir . DIRECTORY_SEPARATOR . 'pending.jsonl';
        clearstatcache(true, $file);
        if (is_file($file) && filesize($file) + strlen($line) > IHYMNS_LOG_PENDING_MAX_BYTES) {
            $lost = $dir . DIRECTORY_SEPARATOR . 'lost.count';
            return @file_put_contents($lost, (string)((int)@file_get_contents($lost) + 1)) !== false;
        }
        return @file_put_contents($file, $line, FILE_APPEND) === strlen($line);
    });
}

/** Move up to one batch of kept lines into the table. Costs one folder check when there are none. */
function activityLogPendingRecover(): void
{
    $dir = activityLogPendingDir();
    if ($dir === null || !is_dir($dir)) {
        return;
    }
    $file = $dir . DIRECTORY_SEPARATOR . 'pending.jsonl';
    $lost = $dir . DIRECTORY_SEPARATOR . 'lost.count';
    $old  = array_filter(glob($dir . DIRECTORY_SEPARATOR . 'claimed-*.jsonl') ?: [], static fn(string $f): bool => (int)@filemtime($f) < time() - IHYMNS_LOG_PENDING_STALE_SECONDS);
    /* A request killed mid-move leaves a .rest file. Its lines are all still in the
       claimed file (the .rest only replaces it by a rename), so an old one can go. */
    foreach (glob($dir . DIRECTORY_SEPARATOR . 'claimed-*.jsonl.rest') ?: [] as $left) {
        if ((int)@filemtime($left) < time() - IHYMNS_LOG_PENDING_STALE_SECONDS) {
            @unlink($left);
        }
    }
    if (!is_file($file) && !is_file($lost) && $old === []) {
        return;
    }
    $db = getDbMysqli();
    /* Asked before anything is renamed: a database that accepts the connection but
       not this would otherwise leave one claimed file behind for every request. */
    $columns = array_column($db->query('SHOW COLUMNS FROM `tblActivityLog`')->fetch_all(MYSQLI_ASSOC), 'Field');
    /* Renaming under the lock means two requests never move the same line. */
    $claimed = _activityLogPendingLocked($dir, static function () use ($dir, $file, $old): ?string {
        $source = $old !== [] ? reset($old) : $file;
        $mine = $dir . DIRECTORY_SEPARATOR . 'claimed-' . bin2hex(random_bytes(6)) . '.jsonl';
        if (!is_file($source) || !@rename($source, $mine)) {
            return null;
        }
        touch($mine);
        return $mine;
    });
    if (is_string($claimed)) {
        _activityLogPendingMove($db, $dir, $claimed, $columns);
    }
    $count = (int)_activityLogPendingLocked($dir, static function () use ($lost): int {
        $n = is_file($lost) ? (int)file_get_contents($lost) : 0;
        @unlink($lost);
        return $n;
    });
    if ($count > 0) {
        logActivity('system.activity_log_lost', 'system', '', ['lines' => $count], 'error');
    }
}

/**
 * Move one batch from a claimed file into the table, all or nothing. The claimed
 * file is only deleted once every line is in the table or back in the waiting file;
 * until then it stays, and a later request takes it up.
 */
function _activityLogPendingMove(\mysqli $db, string $dir, string $claimed, array $columns): void
{
    $lines = @file($claimed, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        /* Not the same as empty: keep the file. */
        error_log('[activity_log] kept lines could not be read, trying again later: ' . basename($claimed));
        return;
    }
    $rest = $claimed . '.rest';
    $left = array_slice($lines, IHYMNS_LOG_PENDING_BATCH);
    $text = static fn(array $l): string => $l === [] ? '' : implode("\n", $l) . "\n";
    $committed = false;
    try {
        $db->begin_transaction();
        foreach (array_slice($lines, 0, IHYMNS_LOG_PENDING_BATCH) as $line) {
            _activityLogPendingInsert($db, json_decode($line, true), $columns);
        }
        /* The lines over the batch are written out before the commit, so a full disk
           cannot leave them neither saved nor written. */
        if (@file_put_contents($rest, $text($left)) !== strlen($text($left))) {
            throw new \RuntimeException('the lines left over could not be written');
        }
        $db->commit();
        $committed = true;
    } finally {
        /* The files first: the rollback below fails when the connection is gone,
           which has undone the batch anyway. */
        if (!$committed) {
            @unlink($rest);
            _activityLogPendingPutBack($dir, $claimed, $text($lines));
        } elseif (@rename($rest, $claimed)) {
            _activityLogPendingPutBack($dir, $claimed, $text($left));
        } else {
            error_log('[activity_log] a claimed file could not be shortened: ' . basename($claimed));
        }
        if (!$committed) {
            $db->rollback();
        }
    }
}

/**
 * Add what is left of a claimed file back to the waiting file, then delete the
 * claimed one. If it cannot all be written, the claimed file stays.
 */
function _activityLogPendingPutBack(string $dir, string $claimed, string $back): void
{
    if ($back !== '') {
        $file = $dir . DIRECTORY_SEPARATOR . 'pending.jsonl';
        $written = _activityLogPendingLocked($dir, static function () use ($file, $back): bool {
            clearstatcache(true, $file);
            $before = is_file($file) ? (int)filesize($file) : 0;
            if (@file_put_contents($file, $back, FILE_APPEND) === strlen($back)) {
                return true;
            }
            /* Take off a half-written tail, so no line is there twice. */
            if (is_file($file) && ($h = @fopen($file, 'r+')) !== false) {
                ftruncate($h, $before);
                fclose($h);
            }
            return false;
        });
        if ($written !== true) {
            error_log('[activity_log] lines could not be put back, kept in ' . basename($claimed));
            return;
        }
    }
    @unlink($claimed);
}

/** One kept line into the table, at its own time. A line the table refuses is dropped, not retried for ever. */
function _activityLogPendingInsert(\mysqli $db, mixed $row, array $columns): void
{
    if (!is_array($row) || !isset($row['At'], $row['Action'])) {
        return;
    }
    $at = (float)$row['At'];
    /* Only real column names go into the SQL: the list comes from the table itself. */
    $row = array_intersect_key($row, array_flip($columns));
    $names = '`' . implode('`, `', array_keys($row)) . '`';
    $marks = implode(', ', array_fill(0, count($row), '?'));
    $values = array_values($row);
    $values[] = $at;
    $types = str_repeat('s', count($row)) . 'd';
    try {
        $stmt = $db->prepare("INSERT INTO `tblActivityLog` ({$names}, `CreatedAt`) VALUES ({$marks}, FROM_UNIXTIME(?))");
        $stmt->bind_param($types, ...$values);
        $stmt->execute();
        $stmt->close();
    } catch (\mysqli_sql_exception $e) {
        /* An error that ends the transaction goes back to the caller, which rolls back. */
        if (isDbConnectionFailure($e) || songRelocateIsTransactionFatal($e)) {
            throw $e;
        }
        /* The account has gone since: keep the line without it. */
        if ($e->getCode() === 1452 && ($row['UserId'] ?? null) !== null) {
            _activityLogPendingInsert($db, ['At' => $at, 'UserId' => null] + $row, $columns);
            return;
        }
        error_log('[activity_log] a kept line was dropped: ' . $e->getMessage());
    }
}
