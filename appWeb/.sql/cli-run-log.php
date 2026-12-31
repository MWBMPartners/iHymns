<?php

declare(strict_types=1);

/**
 * iHymns — one activity-log line for a command-line run of a script here (#2497)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: running any script in this folder from a terminal leaves one line saying
 * which script ran, whether it worked and how long it took.
 *
 * Every script in appWeb/.sql/ includes this right after its declare() line.
 * It does nothing unless PHP is on the command line AND the script PHP was
 * started with is one of these: a run from the setup page is already logged by
 * the page, and a test that includes a script is not a run.
 *
 * PHP cannot see a script's own exit code at the end, so "it failed" means: PHP
 * itself crashed, the script printed a line starting ERROR, FAIL, REFUSE or
 * ABORT, or it said so with activityLogOutcome().
 *
 * If the site's code, the database settings or the log table are not there yet
 * (a first install), it quietly does nothing.
 *
 * NOT named migrate-*: it is not a migration.
 */

if (PHP_SAPI !== 'cli' || isset($GLOBALS['_ihymnsCliRun'])
    || realpath(dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? ''))) !== __DIR__) {
    return;
}

/* Rule #41: the web folder has a different name on each site. */
require_once __DIR__ . '/lib/site-folder.php';
$cliRunStart = ihymnsSiteFolder(dirname(__DIR__), ['includes/request_log_start.php']) . '/includes/request_log_start.php';
if (!is_file($cliRunStart)) {
    return;
}
require_once $cliRunStart;

$GLOBALS['_ihymnsCliRun'] = [
    'script'    => basename((string)$_SERVER['SCRIPT_FILENAME'], '.php'),
    'startedAt' => microtime(true),
    'includes'  => dirname($cliRunStart),
];

/* Watch what is printed, and pass it straight through. */
ob_start(static function (string $printed): string {
    if (preg_match('/^\s*\[?(ERROR|FAIL|FAILED|REFUSE|REFUSED|ABORT|ABORTED)\]?[:\]\s]/m', $printed) === 1) {
        activityLogOutcome('error', 'script_error');
    }
    return $printed;
}, 1);

/* Registered twice over, so it runs after the script's own end-of-run functions. */
register_shutdown_function(static function (): void {
    register_shutdown_function(static function (): void {
        $run = $GLOBALS['_ihymnsCliRun'];
        try {
            $last = error_get_last();
            if ($last !== null && ($last['type'] & IHYMNS_REQUEST_LOG_FATAL_MASK)) {
                activityLogOutcome('error', 'fatal_error');
            }
            require_once $run['includes'] . '/activity_log.php';
            if (!defined('DB_HOST')) {
                return;
            }
            dbUseBriefTimeouts(2);
            activityLogRollbackLeftOpen();
            try {
                if (getDbMysqli()->query("SHOW TABLES LIKE 'tblActivityLog'")->num_rows === 0) {
                    return;
                }
            } catch (\Throwable $e) {
                /* @lock-check-ignore: the script is over. A database that is down is logActivity()'s to handle. */
                if (!isDbConnectionFailure($e)) {
                    return;
                }
            }
            $ms = (int)round((microtime(true) - $run['startedAt']) * 1000);
            $outcome = $GLOBALS['_ihymnsRequestOutcome'] ?? null;
            logActivity('cli.run', 'cli', $run['script'], $outcome !== null ? ['outcome' => $outcome[1]] : [], $outcome[0] ?? 'success', null, $ms, true);
        } catch (\Throwable $e) {
            /* @lock-check-ignore: the activity log only. */
            error_log('[cli_run_log] ' . $e->getMessage());
        }
    });
});
