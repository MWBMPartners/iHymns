<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli' && is_file($cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once $cliRunLog; }   /* one activity-log line per run (#2497) */

/**
 * iHymns — Token Cleanup CLI Script
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Deletes expired or used tokens from the database to keep tables clean.
 * Safe to run via cron on any schedule (e.g., daily).
 * Deletes nothing while a restore has the sites paused, or while any site is in maintenance.
 *
 * Tables cleaned:
 *   - tblApiTokens:          expired tokens
 *   - tblEmailLoginTokens:   expired or used tokens
 *   - tblPasswordResetTokens: expired or used tokens
 *   - tblLoginAttempts:      entries older than 30 days
 *   - tblActivityLog:        lines older than the period a global administrator
 *                            chose (includes/activity_log_keep.php); nothing
 *                            until one is chosen.
 *
 * USAGE:
 *   CLI:  php appWeb/.sql/cleanup.php
 *   Cron: 0 3 * * * /usr/bin/php /path/to/appWeb/.sql/cleanup.php >> /var/log/ihymns-cleanup.log 2>&1
 *
 * @requires PHP 8.1+ with mysqli extension
 */

/* =========================================================================
 * ENVIRONMENT DETECTION
 * ========================================================================= */

$isCli = (php_sapi_name() === 'cli');

if (!$isCli && !defined('IHYMNS_SETUP_DASHBOARD')) {
    /* Standalone web mode only — skip when included by the Setup dashboard. */
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
}

/* =========================================================================
 * BOOTSTRAP — Load database credentials and connection
 * ========================================================================= */

$credentialsFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.auth' . DIRECTORY_SEPARATOR . 'db_credentials.php';
if (!file_exists($credentialsFile)) {
    echo "ERROR: Database credentials not found at: $credentialsFile\n";
    echo "Run: php appWeb/.sql/install.php\n";
    return;
}

require_once $credentialsFile;

if (!defined('DB_HOST') || !defined('DB_USER') || !defined('DB_PASS') || !defined('DB_NAME')) {
    echo "ERROR: Database credentials are incomplete.\n";
    return;
}

$port    = defined('DB_PORT') ? (int)DB_PORT : 3306;
$charset = defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4';

/* Strict reporting (#525) — exceptions on every failed query so a
   broken DELETE doesn't silently no-op. Matches the migrate-*.php
   scripts in this directory. */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $db = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, $port);
    if ($db->connect_errno) {
        echo "ERROR: Database connection failed: " . $db->connect_error . "\n";
        return;
    }
    $db->set_charset($charset);
} catch (\mysqli_sql_exception $e) {
    echo "ERROR: Database connection failed: " . $e->getMessage() . "\n";
    return;
}

/* =========================================================================
 * NOT NOW (#2522) — while a restore has the sites paused, or a site is in maintenance
 * ========================================================================= */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'restore-marker.php';
$pauseFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data_share' . DIRECTORY_SEPARATOR . IHYMNS_RESTORE_PAUSE_FILE;
/* Why nothing may be deleted just now, or null. Asked here, and again before each activity-log batch. */
$heldBy = static function () use ($db, $pauseFile): ?string {
    clearstatcache(true, $pauseFile);
    /* 7200 = MAINTENANCE_RESTORE_PAUSE_SECONDS in includes/maintenance.php: an older file is ignored. */
    if (is_file($pauseFile) && time() - (int)filemtime($pauseFile) < 7200) {
        return 'a database restore has the sites paused';
    }
    /* The sites share this database, so maintenance on any one of them holds the whole job. */
    try {
        $held = (int)$db->query("SELECT COUNT(*) FROM `tblAppSettings` WHERE `SettingKey` IN
            ('maintenance_mode_alpha', 'maintenance_mode_beta', 'maintenance_mode_production') AND `SettingValue` = '1'")->fetch_row()[0];
    } catch (\mysqli_sql_exception $e) {
        return 'the maintenance setting could not be read';
    }
    return $held > 0 ? 'a site is in maintenance mode' : null;
};
$why = $heldBy();
if ($why !== null) {
    echo "Nothing deleted: {$why}.\n";
    $db->close();
    return;
}

/* =========================================================================
 * CLEANUP OPERATIONS
 * ========================================================================= */

$now = gmdate('Y-m-d H:i:s');
echo "iHymns Token Cleanup — " . date('Y-m-d H:i:s') . "\n";
echo str_repeat('-', 50) . "\n";

$totalDeleted = 0;

/* 1. Expired API tokens */
try {
    /* PR 3: a sign-in that belongs to one device (has a DeviceInstallId) is kept for 180 days after it
       ends, as the "this device was signed out" note. 180 = API_TOKEN_ENDED_KEEP_DAYS in
       includes/api_tokens.php (same duplication reason as the QR figure below: this script cannot
       load that file, rule #41). A database without the column falls back to the plain sweep. */
    try {
        $oldest = gmdate('Y-m-d H:i:s', time() - 180 * 86400);
        $stmt = $db->prepare('DELETE FROM tblApiTokens WHERE (DeviceInstallId IS NULL AND ExpiresAt < ?) OR (DeviceInstallId IS NOT NULL AND ExpiresAt < ?)');
        $stmt->bind_param('ss', $now, $oldest);
        $stmt->execute();
    } catch (\mysqli_sql_exception $e) {
        $stmt = $db->prepare('DELETE FROM tblApiTokens WHERE ExpiresAt < ?');
        $stmt->bind_param('s', $now);
        $stmt->execute();
    }
    $count = $stmt->affected_rows;
    echo "tblApiTokens:          $count expired token(s) deleted\n";
    $totalDeleted += $count;
    $stmt->close();
} catch (\mysqli_sql_exception $e) {
    echo "tblApiTokens:          ERROR — " . $e->getMessage() . "\n";
}

/* 1b. Automatic sign-in keys that ended (ran out or were cancelled) over 30 days ago (PR 3). */
try {
    $keyCut = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    $stmt = $db->prepare('DELETE FROM tblAccountEnrolKeys WHERE ExpiresAt < ? OR (RevokedAt IS NOT NULL AND RevokedAt < ?)');
    $stmt->bind_param('ss', $keyCut, $keyCut);
    $stmt->execute();
    $count = $stmt->affected_rows;
    echo "tblAccountEnrolKeys:   $count ended key(s) deleted\n";
    $totalDeleted += $count;
    $stmt->close();
} catch (\mysqli_sql_exception $e) {
    echo "tblAccountEnrolKeys:   skipped (table not there yet)\n";
}

/* 2. Expired or used email login tokens */
try {
    $stmt = $db->prepare('DELETE FROM tblEmailLoginTokens WHERE ExpiresAt < ? OR Used = 1');
    $stmt->bind_param('s', $now);
    $stmt->execute();
    $count = $stmt->affected_rows;
    echo "tblEmailLoginTokens:   $count expired/used token(s) deleted\n";
    $totalDeleted += $count;
    $stmt->close();
} catch (\mysqli_sql_exception $e) {
    echo "tblEmailLoginTokens:   ERROR — " . $e->getMessage() . "\n";
}

/* 3. Expired or used password reset tokens */
try {
    $stmt = $db->prepare('DELETE FROM tblPasswordResetTokens WHERE ExpiresAt < ? OR Used = 1');
    $stmt->bind_param('s', $now);
    $stmt->execute();
    $count = $stmt->affected_rows;
    echo "tblPasswordResetTokens: $count expired/used token(s) deleted\n";
    $totalDeleted += $count;
    $stmt->close();
} catch (\mysqli_sql_exception $e) {
    echo "tblPasswordResetTokens: ERROR — " . $e->getMessage() . "\n";
}

/* 4. Old login attempts (30+ days) */
try {
    $stmt = $db->prepare('DELETE FROM tblLoginAttempts WHERE AttemptedAt < DATE_SUB(NOW(), INTERVAL 30 DAY)');
    $stmt->execute();
    $count = $stmt->affected_rows;
    echo "tblLoginAttempts:      $count old attempt(s) deleted\n";
    $totalDeleted += $count;
    $stmt->close();
} catch (\mysqli_sql_exception $e) {
    echo "tblLoginAttempts:      ERROR — " . $e->getMessage() . "\n";
}

/* 4b. Expired Live-Follow sessions (#1268) — broadcast state is ephemeral:
   drop rows past their ExpiresAt horizon, plus any deactivated session left
   over from a prior day. ExpiresAt is written in UTC (UTC_TIMESTAMP()) by the
   live_follow_* endpoints, so compare against the UTC $now built above. */
try {
    $stmt = $db->prepare(
        'DELETE FROM tblLiveFollowSessions
          WHERE ExpiresAt < ?
             OR (IsActive = 0 AND UpdatedAt < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY))'
    );
    $stmt->bind_param('s', $now);
    $stmt->execute();
    $count = $stmt->affected_rows;
    echo "tblLiveFollowSessions: $count stale session(s) deleted\n";
    $totalDeleted += $count;
    $stmt->close();
} catch (\mysqli_sql_exception $e) {
    echo "tblLiveFollowSessions: ERROR — " . $e->getMessage() . "\n";
}

/* 5. How long the activity log is kept (#2522, D-215).
   The period is chosen on /manage/configuration and removed by the site itself;
   this job uses the SAME code, so there is one rule. Until a period is chosen,
   nothing is deleted. The old activity_log_retention_days value is not obeyed.
   Rule #41: the include is found in whichever sibling docroot folder exists. */
require_once __DIR__ . '/lib/site-folder.php';
$keepCore = ihymnsSiteFolder(dirname(__DIR__), ['includes/activity_log_keep.php']) . '/includes/activity_log_keep.php';
if (!is_file($keepCore)) {
    echo "tblActivityLog:        skipped (includes/activity_log_keep.php not found)\n";
} else {
    require_once $keepCore;
    $kept = activityLogKeepTurn($db, true, true, ACTIVITY_LOG_KEEP_BATCH, 60.0, static fn(): bool => $heldBy() !== null);
    if ($kept['why'] === 'error') {
        echo "tblActivityLog:        ERROR — the clean-up stopped; see the PHP error log\n";
    } elseif (!$kept['ran']) {
        echo "tblActivityLog:        skipped (" . $kept['why'] . ")\n";
    } else {
        $note = $kept['stopped']
            ? ', then stopped early: a restore, a pause or maintenance began, or the chosen period changed; more may remain'
            : ($kept['more'] ? ', more remain' : '');
        echo "tblActivityLog:        {$kept['removed']} old line(s) deleted{$note}\n";
        $totalDeleted += $kept['removed'];
    }
}

/* 6. QR image cache TTL prune (#1920).
   ELI5: a QR code for a fixed link/text never changes, so we keep a copy of
   it once CueRCode draws it — but a copy nobody's asked for in 90 days is
   just disk space. This deletes those.
   DETAIL: existence-gated (mirrors every other block in this file — a
   missing table is caught by the surrounding try/catch and printed as an
   informational line, never a fatal) so an un-migrated install is a clean
   no-op. Time is SQL-side (DATE_SUB(UTC_TIMESTAMP(), …)) to match the UTC
   frame CreatedAt was written in, exactly like block 4b above.
   Deliberately INLINE rather than requiring includes/qr_cache.php's
   qrCachePrune() (the "real" implementation, reused by any FUTURE in-process
   caller that lives inside a docroot): this script runs from the un-renamed
   appWeb/.sql/ sibling directory and — uniquely in this file — requires
   NOTHING from appWeb/public_html/includes/ today. Reaching in from here
   would be the exact cross-channel docroot-naming trap rule #41 exists to
   prevent (alpha/beta deploy public_html_dev/public_html_beta, not
   public_html, and this CLI cron has no IHYMNS_INCLUDES_DIR to resolve the
   renamed sibling correctly). The 90-day figure is the SAME number as
   QR_CACHE_TTL_DAYS in includes/qr_cache.php — that file's doc-block notes
   this duplication and why it exists. */
try {
    $qrTtlDays = 90;
    $stmt = $db->prepare('DELETE FROM tblQrCache WHERE CreatedAt < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)');
    $stmt->bind_param('i', $qrTtlDays);
    $stmt->execute();
    $count = $stmt->affected_rows;
    echo "tblQrCache:            $count expired QR image(s) deleted\n";
    $totalDeleted += $count;
    $stmt->close();
} catch (\mysqli_sql_exception $e) {
    echo "tblQrCache:            ERROR — " . $e->getMessage() . "\n";
}

/* 7. Outbound-webhooks retention prune (#1909).
   The event ledger + delivery queue each stamp ExpiresAt at insert (enqueue + 30
   days). This nightly sweep is the same work the /webhook-drain endpoint does
   per pass, here for installs that already run cleanup.php on cron. Table-existence
   guarded so an un-migrated install (the 3 docroots share ONE MySQL; migrations are
   web-run) is a clean no-op rather than a fatal. Self-contained SQL — this CLI cron
   deliberately reaches into NOTHING from includes/ (rule #41), so it does NOT call
   includes/webhooks.php::webhookPruneExpired(); the DELETEs are inlined. Deliveries
   are CASCADE-linked to events, but we prune both explicitly so a bounded sweep
   makes steady progress on each. */
try {
    $probe = $db->query(
        "SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.TABLES
          WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('tblWebhookEvents','tblWebhookDeliveries')"
    );
    $haveWebhookTables = $probe && (int)($probe->fetch_assoc()['n'] ?? 0) === 2;
    if ($probe) { $probe->close(); }

    if ($haveWebhookTables) {
        $stmt = $db->query('DELETE FROM tblWebhookDeliveries WHERE ExpiresAt < UTC_TIMESTAMP()');
        $count = $db->affected_rows;
        echo "tblWebhookDeliveries: $count expired delivery row(s) deleted\n";
        $totalDeleted += $count;

        $stmt = $db->query('DELETE FROM tblWebhookEvents WHERE ExpiresAt < UTC_TIMESTAMP()');
        $count = $db->affected_rows;
        echo "tblWebhookEvents:      $count expired event row(s) deleted\n";
        $totalDeleted += $count;
    } else {
        echo "tblWebhook*:           un-migrated — skipped (no-op)\n";
    }
} catch (\mysqli_sql_exception $e) {
    echo "tblWebhook*:           ERROR — " . $e->getMessage() . "\n";
}

/* 8. tblReadRateLimit windowed rate-limit counter prune (#1922).
   ELI5: includes/read_rate_limit.php writes one row per (requester, endpoint,
   minute-or-day window) it counts a public read against — nothing ever
   deleted an old bucket, so the table only grew.
   DETAIL: same single-table shape as the tblQrCache block (#6) above — a
   recent, optional-migration table, existence-gated purely by the
   surrounding try/catch (mysqli STRICT throws mysqli_sql_exception on a
   missing table; caught below and printed as an informational line, so an
   un-migrated install is a clean no-op — migrations aren't auto-applied,
   rule #41). A bucket row is functionally dead the moment its own fixed
   window rolls (every read in read_rate_limit.php matches on an exact,
   currently-computed WindowStart — an old window is never looked at again),
   so any retention here is pure margin; 30 days reuses the tblLoginAttempts
   short-lived-counter horizon above (#4) rather than inventing a new one,
   leaving comfortable room to inspect recent rate-limit activity without
   letting the table grow unbounded. Filters on idx_WindowStart
   (migrate-add-read-rate-limit.php); UTC_TIMESTAMP() matches the UTC frame
   WindowStart is written in, exactly like block 4b/#6 above. */
try {
    $rateLimitRetentionDays = 30;
    $stmt = $db->prepare('DELETE FROM tblReadRateLimit WHERE WindowStart < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)');
    $stmt->bind_param('i', $rateLimitRetentionDays);
    $stmt->execute();
    $count = $stmt->affected_rows;
    echo "tblReadRateLimit:      $count expired rate-limit counter(s) deleted\n";
    $totalDeleted += $count;
    $stmt->close();
} catch (\mysqli_sql_exception $e) {
    echo "tblReadRateLimit:      ERROR — " . $e->getMessage() . "\n";
}

/* 9. Handled reports about public profile pages (#2300 W12 follow-up).
   A report an administrator marked handled is deleted PUBLIC_PROFILE_REPORT_KEEP_DAYS (365) days after it was
   handled; a report nobody has handled is NOT touched. The 365 here is the SAME number as that constant in
   includes/public_profile_report.php, which this CLI cron cannot load (rule #41); tests/php/test-public-profile-report.php
   fails if the two ever differ, and the privacy page's promise is tied to it. A missing table (migration not run)
   is a clean no-op: mysqli STRICT throws, caught below and printed. */
try {
    $reportKeepDays = 365;
    $stmt = $db->prepare('DELETE FROM tblPublicProfileReports WHERE HandledAt IS NOT NULL AND HandledAt < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)');
    $stmt->bind_param('i', $reportKeepDays);
    $stmt->execute();
    $count = $stmt->affected_rows;
    echo "tblPublicProfileReports: $count old handled report(s) deleted\n";
    $totalDeleted += $count;
    $stmt->close();
} catch (\mysqli_sql_exception $e) {
    echo "tblPublicProfileReports: ERROR — " . $e->getMessage() . "\n";
}

echo str_repeat('-', 50) . "\n";
echo "Total deleted: $totalDeleted row(s)\n";
echo "Cleanup complete.\n";

$db->close();
