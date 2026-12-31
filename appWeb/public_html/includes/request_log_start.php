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
 *   1. note the time taken, the last error and any error message an admin page
 *      is about to show, then register step 2, which puts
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
 * The page-error variables of the admin pages. A page that refuses to save
 * usually shows its message on a normal 200 page, so a non-empty one of these
 * means the request failed. Only the fact is stored, never the text.
 * tests/php/test-request-log-coverage.php finds the names in the pages and fails
 * when a new one is missing here.
 */
const IHYMNS_PAGE_ERROR_VARIABLES = [
    'error', 'err', 'errs', 'errBody', 'errorMessage', 'pageError', 'saveError', 'flashError', 'queryError',
    'loadError', 'detectError', 'scanError', 'dbError', 'credError', 'deleteBackupError', 'renameError',
    'uniqError', 'extraUniqError', 'paramError', 'singleErr', 'migErr', 'failed', 'totalFailed',
    'bulkTotalFailed', 'bulkBackupFailed', 'listFailed', 'holdersFailed', 'csrfFailed',
];

/** Messages shown after an action, which count only when they say something went wrong (`type`). */
const IHYMNS_PAGE_FLASH_VARIABLES = ['flash', 'accessPresetFlash'];

/**
 * Report how the request went when the status code does not say (#2497). The
 * worst report wins, and the HTTP status is weighed against it at the end.
 *
 * @param string $result 'failure' (refused) or 'error' (something broke).
 * @param string $reason A fixed word, never message text.
 */
function activityLogOutcome(string $result, string $reason): void
{
    $rank = ['failure' => 1, 'error' => 2];
    $have = $GLOBALS['_ihymnsRequestOutcome'] ?? null;
    if (!isset($rank[$result]) || ($have !== null && $rank[$result] <= $rank[$have[0]])) {
        return;
    }
    $GLOBALS['_ihymnsRequestOutcome'] = [$result, preg_match('/^[a-z_]{1,40}$/', $reason) === 1 ? $reason : 'other'];
}

/**
 * One line for a call this site makes to another service (#2497): the service
 * name, the status and the time taken. Never the address called, the recipient,
 * the content or a key, so none of those is a parameter.
 *
 * @param string    $service One word, e.g. 'email', 'apple_push'.
 * @param int       $status  The HTTP status, 0 when there was no answer.
 * @param float     $startedAt microtime(true) before the call.
 * @param bool      $counted Repeated sends share one line per 10 minutes.
 * @param bool|null $ok      For calls with no HTTP status (mail by SMTP).
 */
function activityLogOutbound(string $service, int $status, float $startedAt, bool $counted = false, ?bool $ok = null): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';
    $ms = (int)round((microtime(true) - $startedAt) * 1000);
    logActivity(
        'outbound.' . $service,
        'outbound',
        $service,
        ['status' => $status, 'duration_ms' => $ms],
        ($ok ?? ($status >= 200 && $status < 400)) ? 'success' : 'failure',
        null,
        $ms,
        false,
        $counted ? (string)$status : null
    );
}

/** The status of the last file_get_contents() of a web address, or 0 (PHP 8.4+). */
function ihymnsLastHttpStatus(): int
{
    $status = 0;
    foreach (http_get_last_response_headers() ?? [] as $header) {
        /* A redirect leaves several status lines: the last one is the answer. */
        if (preg_match('#^HTTP/\S+ (\d{3})#', $header, $m) === 1) {
            $status = (int)$m[1];
        }
    }
    return $status;
}

/** A JSON answer that says `ok: false` or `success: false` is a failure, whatever its status. */
function activityLogNoteJson(array $data): void
{
    if (($data['ok'] ?? null) === false || ($data['success'] ?? null) === false) {
        activityLogOutcome('failure', 'not_ok');
    }
}

/** json_encode() for an answer, noting a refusal inside it. The output is json_encode's own. */
function activityLogJsonEncode(mixed $data, int $flags = 0): string|false
{
    if (is_array($data)) {
        activityLogNoteJson($data);
    }
    return json_encode($data, $flags);
}

/** Does an admin page hold an error message? Objects (a caught exception) do not count. */
function _requestLogPageFailed(): bool
{
    foreach (IHYMNS_PAGE_ERROR_VARIABLES as $name) {
        $value = $GLOBALS[$name] ?? null;
        if (!is_object($value) && !empty($value)) {
            return true;
        }
    }
    foreach (IHYMNS_PAGE_FLASH_VARIABLES as $name) {
        $type = is_array($GLOBALS[$name] ?? null) ? ($GLOBALS[$name]['type'] ?? '') : '';
        if (in_array($type, ['danger', 'error'], true)) {
            return true;
        }
    }
    return false;
}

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
        activityLogOutcome('error', 'fatal_error');
        /* A request that ran out of memory needs a little back, or nothing can be logged. */
        if (str_starts_with((string)$err['message'], 'Allowed memory size')) {
            @ini_set('memory_limit', (string)(memory_get_usage(true) + 32 * 1024 * 1024));
        }
    }
    if ($log['source'] === 'manage' && _requestLogPageFailed()) {
        activityLogOutcome('failure', 'page_error');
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
        /* A connection opened from here on gives up after 2 seconds (the page's own is kept as it is). */
        dbUseBriefTimeouts(2);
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
            $GLOBALS['_ihymnsRequestOutcome'] ?? null
        );
        /* Lines kept while the database was down (#2497). Nothing to do costs one folder check. */
        if (empty($GLOBALS['_ihymnsDbUnreachable'])) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log_pending.php';
            activityLogPendingRecover();
        }
        /* How long the log is kept (#2522): remove old lines, once the answer has gone. */
        if (PHP_SAPI !== 'cli' && empty($GLOBALS['_ihymnsDbUnreachable'])) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'maintenance.php';
            if (!isMaintenanceMode()) {   /* also true while a restore runs */
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log_keep.php';
                /* Asked again before each batch, read afresh (isMaintenanceMode() remembers its answer). */
                activityLogKeepTurn(getDbMysqli(), function_exists('fastcgi_finish_request'), held: static fn(): bool
                    => isRestorePause() || getAppSettingStrict(maintenanceSettingKey('maintenance_mode'), '0') === '1');
            }
        }
        ob_end_clean();
    } catch (\Throwable $e) {
        /* @lock-check-ignore: the activity log only; any transaction was rolled back above. */
        error_log('[request_log] ' . $e->getMessage());
    }
}
