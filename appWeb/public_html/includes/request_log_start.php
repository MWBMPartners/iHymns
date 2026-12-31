<?php

declare(strict_types=1);

/**
 * iHymns — the one request recorder, started first (#2497, D-203)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: every page and API call starts by switching this on. When the request
 * is over, it writes one line about it in the activity log.
 *
 * Detail: it is the first `require` of every file a browser can reach (admin
 * pages get it from manage/includes/auth.php). Starting it only notes the
 * time, a source label and a function to run at the end: no database
 * connection is opened and it cannot throw, so a file that promises to
 * "always answer" can use it. A second call does nothing, so there is never
 * more than one request line. The logger itself (activity_log.php) is loaded
 * only at the end.
 *
 * At the end, in two steps:
 *   1. note the time taken and the last error, then register step 2, which puts
 *      step 2 behind every other end-of-request function, so the status is
 *      final (a crash handler may still change it);
 *   2. send the answer first where the server can, roll back a transaction left
 *      open (or the line would be undone with it), and write the line.
 *
 * @see https://www.php.net/manual/en/function.register-shutdown-function.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** PHP error types that end a request. */
const IHYMNS_REQUEST_LOG_FATAL_MASK = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;

/**
 * Start recording this request. Only the first call counts.
 *
 * @param string $source Which front door this is ('api', 'manage', ...): the line's EntityType.
 */
function requestLogStart(string $source): void
{
    if (isset($GLOBALS['_ihymnsRequestLog'])) {
        return;
    }
    $GLOBALS['_ihymnsRequestLog'] = ['source' => $source, 'startedAt' => microtime(true)];
    register_shutdown_function('_requestLogNoteEnd');
}

/** End step 1. Runs early, so it sees the fatal error before another handler can hide it. */
function _requestLogNoteEnd(): void
{
    $log = $GLOBALS['_ihymnsRequestLog'];
    $log['durationMs'] = (int)round((microtime(true) - $log['startedAt']) * 1000);
    $err = error_get_last();
    if ($err !== null && ($err['type'] & IHYMNS_REQUEST_LOG_FATAL_MASK)) {
        $log['crashed'] = true;
        /* A request that ran out of memory needs a little back, or nothing can be logged. */
        if (str_starts_with((string)$err['message'], 'Allowed memory size')) {
            @ini_set('memory_limit', (string)(memory_get_usage(true) + 32 * 1024 * 1024));
        }
    }
    $GLOBALS['_ihymnsRequestLog'] = $log;
    register_shutdown_function('_requestLogWrite');
}

/** End step 2. Runs last, writes the one line and never prints anything. */
function _requestLogWrite(): void
{
    $log = $GLOBALS['_ihymnsRequestLog'];
    try {
        /* A warning from here must never land in the answer (a script, a text file, JSON). */
        if (PHP_SAPI !== 'cli' && empty($GLOBALS['_ihymnsDebugModeOn'])) {
            @ini_set('display_errors', '0');
        }
        ob_start();
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';
        activityLogRollbackLeftOpen();
        /* Read now: the signed-in person is not readable once the session is saved. */
        $userId = activityLogResolveUserId(null);
        ob_end_clean();

        if (function_exists('fastcgi_finish_request')) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            fastcgi_finish_request();
        }

        ob_start();
        activityLogWriteRequestLine(
            $log['source'],
            $log['startedAt'],
            $log['durationMs'] ?? null,
            $userId,
            !empty($log['crashed']) || !empty($GLOBALS['_ihymnsRequestCrashed'])
        );
        ob_end_clean();
    } catch (\Throwable $e) {
        /* @lock-check-ignore: the activity log only; any transaction was rolled back above. */
        error_log('[request_log] ' . $e->getMessage());
    }
}
