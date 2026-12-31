<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns - Activity-log retention job (#2401, decisions D-116 and D-117)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: after 90 days this lets go of account-linked details in the request log and shortens the
 * network addresses of visitors from places where the law counts them as personal data. It is
 * a DRY RUN unless you ask otherwise: with no options it only counts what would change and prints
 * a summary. It is NOT run by cron or by cleanup.php: a real run needs a backup and the owner's
 * approval after reading a dry run. A dry run's count can be higher than a real run's (never lower): a row that fits
 * several steps is counted by each step in a dry run, but a real run's earlier step has already changed it.
 *
 * SERVER: needs MySQL 8 or later (MariaDB 10.5 or later), because it uses REGEXP_REPLACE. On an older
 * server it refuses to run (dry run included) and says why.
 *
 * USAGE (command line only):
 *   php appWeb/.sql/activity-log-retention.php --help           this text
 *   php appWeb/.sql/activity-log-retention.php                 dry run, prints the counts
 *   php appWeb/.sql/activity-log-retention.php --apply --backup-confirmed
 *                                                             real run (both flags are required)
 *
 * Rule #41: the shared code is found by looking for the include in whichever sibling docroot folder
 * exists (public_html, public_html_dev, public_html_beta), never by a hardcoded name.
 *
 * @see appWeb/public_html/includes/activity_log_retention.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/lib/site-folder.php';
$core = ihymnsSiteFolder(dirname(__DIR__), ['includes/activity_log_retention.php']) . '/includes/activity_log_retention.php';
if (!is_file($core)) {
    fwrite(STDERR, "ERROR: includes/activity_log_retention.php not found beside appWeb/.sql/.\n");
    exit(2);
}
require_once $core;

if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
    echo "Activity-log retention job (#2401).\n"
        . "Needs MySQL 8+ (MariaDB 10.5+). A dry run is the default and changes nothing.\n"
        . "  php appWeb/.sql/activity-log-retention.php                              dry run, prints the counts\n"
        . "  php appWeb/.sql/activity-log-retention.php --apply --backup-confirmed    real run (both flags required)\n"
        . "Exit codes: 0 ok, 2 setup problem, 3 refused, 4 stopped part-way (earlier steps are saved and recorded).\n";
    exit(0);
}

$apply  = in_array('--apply', $argv, true);
$backup = in_array('--backup-confirmed', $argv, true);
if ($apply && !$backup) {
    function_exists('activityLogOutcome') && activityLogOutcome('error', 'script_error');
    fwrite(STDERR, "REFUSED: a real run needs --backup-confirmed as well (take and check a backup first).\n");
    exit(3);
}

$credFile = dirname(__DIR__) . '/.auth/db_credentials.php';
if (!file_exists($credFile)) {
    function_exists('activityLogOutcome') && activityLogOutcome('error', 'script_error');
    fwrite(STDERR, "ERROR: MySQL credentials not found.\n");
    exit(2);
}
require_once $credFile;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
$db->set_charset(defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');

$summary = activityLogRetentionRun($db, $apply);
if (($summary['error'] !== null || $summary['refused'] !== null) && function_exists('activityLogOutcome')) {
    activityLogOutcome('error', 'script_error');   /* printed, but not as a line the run log can recognise (#2497) */
}
echo activityLogRetentionSummaryText($summary);
exit($summary['error'] !== null ? 4 : ($summary['refused'] === null ? 0 : 3));
