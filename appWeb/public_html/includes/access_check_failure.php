<?php

declare(strict_types=1);

/**
 * access_check_failure.php — "did one of the lock checks fail on this request?" (decision D-176)
 * ============================================================================
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: if the site cannot find out whether words are locked, it keeps them locked. Several files read
 * different tables to answer that; each one that fails leaves a note here, and whoever is about to show
 * words looks for the note.
 *
 * The note also stops a device being told to drop saved songs (D-177). Every `catch` on that path calls this or
 * says why it need not; tests/php/test-lock-check-catches.php walks the code and checks (D-178).
 *
 * The words are only hidden while content locking is ON. A table that has not been created yet (MySQL error 1146)
 * means "no rules", not a failure. Only a failed DATABASE question is noted: when there is no database at all
 * getDbMysqli() throws something else and the request cannot show a song anyway. The note lasts for the rest of the request, on purpose: the readers
 * cache their answers, so a later song must not be judged by a cached fallback.
 *
 * @see https://dev.mysql.com/doc/mysql-errors/8.4/en/server-error-reference.html#error_er_no_such_table
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** True when $e only says a table does not exist. */
function accessCheckTableMissing(\Throwable $e): bool
{
    return $e instanceof \mysqli_sql_exception && $e->getCode() === 1146;
}

/** Pass the caught error to note a failed check; call with nothing to ask whether any check has failed. */
function accessCheckFailed(?\Throwable $e = null): bool
{
    static $failed = false;
    if ($e instanceof \mysqli_sql_exception && !accessCheckTableMissing($e)) {
        $failed = true;
    }
    return $failed;
}
