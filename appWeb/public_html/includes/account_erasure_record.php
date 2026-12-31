<?php

declare(strict_types=1);

/**
 * iHymns — a deleted account stays deleted after a database restore (#2491)
 * ========================================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a restore takes the database back to an earlier day, which would bring
 * back an account that was deleted after that day. So each time an account is
 * erased we note its number in a small file outside the database, and after a
 * restore those accounts are erased again.
 *
 * The file is data_share/erased-accounts.txt (beside the public folders, shared
 * by the sites as the database is). One line per account: its number and the
 * time the account was made. No name, address or other detail. The time is what
 * stops a later account that happens to get the same number from being erased.
 *
 * The line is written only once the database shows the account as erased, so an
 * erasure that was rolled back is never noted. restore.php also notes every
 * erased account it finds just before it replaces the data, which covers
 * accounts erased before this file existed.
 *
 * @see appWeb/.sql/restore.php
 * @see appWeb/public_html/includes/account_lifecycle.php  accountErase()
 * @see docs/plans/backup-restore-2375.md section 10
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** Where the record lives. $dataShare is the site's data_share folder. */
function accountErasureRecordPath(?string $dataShare = null): string
{
    /* The constant is for tests only. */
    $dataShare ??= defined('IHYMNS_DATA_SHARE_DIR')
        ? (string)IHYMNS_DATA_SHARE_DIR
        : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data_share';
    return $dataShare . DIRECTORY_SEPARATOR . 'erased-accounts.txt';
}

/** @return array<int, array<int, true>> account number => the creation times noted for it */
function accountErasureRecorded(?string $dataShare = null): array
{
    $path = accountErasureRecordPath($dataShare);
    if (!is_file($path)) {
        return [];
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new \RuntimeException('the record of erased accounts (data_share/erased-accounts.txt) could not be read.');
    }
    $recorded = [];
    foreach ($lines as $line) {
        if (preg_match('/^(\d+) (\d+)$/', $line, $m) === 1) {
            $recorded[(int)$m[1]][(int)$m[2]] = true;
        }
    }
    return $recorded;
}

/** How many lines of the record are not in its shape, so are not acted on. */
function accountErasureUnreadableLines(?string $dataShare = null): int
{
    $path = accountErasureRecordPath($dataShare);
    $lines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    if ($lines === false) {
        throw new \RuntimeException('the record of erased accounts (data_share/erased-accounts.txt) could not be read.');
    }
    return count(preg_grep('/^\d+ \d+$/', $lines, PREG_GREP_INVERT));
}

/**
 * Note every erased account the database holds (or just $userId, if it is erased).
 *
 * An erased account's name is deleted#<number>, which nobody can register.
 *
 * @return int how many lines were added
 * @throws \mysqli_sql_exception when the database cannot be read
 * @throws \RuntimeException when the file cannot be written
 */
function accountErasureRememberAll(\mysqli $db, ?string $dataShare = null, ?int $userId = null): int
{
    $sql = "SELECT `Id`, COALESCE(UNIX_TIMESTAMP(`CreatedAt`), 0) FROM `tblUsers` WHERE `Username` = CONCAT('deleted#', `Id`)";
    if ($userId !== null) {
        $stmt = $db->prepare($sql . ' AND `Id` = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_all(MYSQLI_NUM);
        $stmt->close();
    } else {
        $found = $db->query($sql)->fetch_all(MYSQLI_NUM);
    }
    $recorded = accountErasureRecorded($dataShare);
    $add = '';
    $count = 0;
    foreach ($found as [$id, $created]) {
        if (!isset($recorded[(int)$id][(int)$created])) {
            $add .= (int)$id . ' ' . (int)$created . "\n";
            $count++;
        }
    }
    if ($add !== '' && @file_put_contents(accountErasureRecordPath($dataShare), $add, FILE_APPEND | LOCK_EX) !== strlen($add)) {
        throw new \RuntimeException('the record of erased accounts (data_share/erased-accounts.txt) could not be written.');
    }
    return $count;
}

/**
 * Called after an erasure has been saved. Never throws: the account is already
 * erased, and the next restore notes it from the database anyway.
 */
function accountErasureRemember(\mysqli $db, int $userId, ?string $dataShare = null): void
{
    try {
        accountErasureRememberAll($db, $dataShare, $userId);
    } catch (\Throwable $e) {
        /* @lock-check-ignore: a note about an erased account; reads no song and grants nothing. */
        error_log('[account erasure record] account ' . $userId . ': ' . $e->getMessage());
    }
}

/**
 * After a restore: erase again every noted account that the restored database
 * holds as a live account.
 *
 * @return array{erased: list<int>, other: list<int>, failed: array<int, string>}
 *         other = the number now belongs to an account made at a different time, so it was left alone
 */
function accountErasureApply(\mysqli $db, ?string $dataShare = null): array
{
    $out = ['erased' => [], 'other' => [], 'failed' => []];
    $recorded = accountErasureRecorded($dataShare);
    if ($recorded === []) {
        return $out;
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_lifecycle.php';
    $find = $db->prepare("SELECT `Username`, COALESCE(UNIX_TIMESTAMP(`CreatedAt`), 0) FROM `tblUsers` WHERE `Id` = ?");
    foreach ($recorded as $id => $times) {
        $find->bind_param('i', $id);
        $find->execute();
        $row = $find->get_result()->fetch_row();
        if ($row === null || (string)$row[0] === 'deleted#' . $id) {
            continue;
        }
        if (!isset($times[(int)$row[1]])) {
            $out['other'][] = $id;
            continue;
        }
        try {
            $db->begin_transaction();
            accountErase($db, $id);
            $db->commit();
            $out['erased'][] = $id;
        } catch (\Throwable $e) {
            /* @lock-check-ignore: erasing an account again; reads no song and grants nothing. */
            try { $db->rollback(); } catch (\Throwable $ignored) { /* @lock-check-ignore: nothing more to do. */ }
            $out['failed'][$id] = $e->getMessage();
        }
    }
    $find->close();
    return $out;
}
