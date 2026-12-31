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
    $share = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data_share';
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
    if (!is_file($file) && !is_file($lost) && $old === []) {
        return;
    }
    $db = getDbMysqli();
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
        $lines = file($claimed, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $columns = array_column($db->query('SHOW COLUMNS FROM `tblActivityLog`')->fetch_all(MYSQLI_ASSOC), 'Field');
        $done = 0;
        try {
            foreach (array_slice($lines, 0, IHYMNS_LOG_PENDING_BATCH) as $line) {
                _activityLogPendingInsert($db, json_decode($line, true), $columns);
                $done++;
            }
        } finally {
            /* Whatever was not moved goes back for a later request. */
            $rest = array_slice($lines, $done);
            if ($rest !== []) {
                _activityLogPendingLocked($dir, static fn() => file_put_contents($file, implode("\n", $rest) . "\n", FILE_APPEND));
            }
            @unlink($claimed);
        }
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
        /* @lock-check-ignore: the activity log only; no transaction is open here. */
        if (isDbConnectionFailure($e)) {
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
