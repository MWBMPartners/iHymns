<?php

declare(strict_types=1);

/**
 * iHymns — activity-log retention: blank account-linked data, shorten old network addresses (#2401)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * The request log keeps one line per visit. After 90 days this job (1) lets go of anything that points at
 * a signed-in person (their account number, the browser label, any email-like words), and (2) cuts the
 * last part off a visitor's network address, but only for visitors in places where the law counts that
 * address as personal data (the UK and the EU/EEA to start with, and any visitor whose country we do not
 * know). Every cut records exactly why. It never runs by itself: it defaults to a DRY RUN that only
 * counts, and a real run needs the owner's approval after a backup.
 *
 * DETAIL
 * ------
 * Decisions: D-116 (account-linked personal data is kept 90 days; other log data is kept) and D-117 (full
 * addresses 90 days, then shortened where the law treats them as personal data, with the reason recorded).
 *
 *   - Account data: ALL rows older than the limit are tested (not only rows with a UserId, so wrong-password
 *     and unknown-user rows are covered). A row with a UserId loses UserId and UserAgent. Any row that is
 *     about a person loses the Details keys that can hold who they are or what they typed (see
 *     ACTIVITY_LOG_RETENTION_DETAIL_KEYS), and its EntityId when EntityType is 'user' or it looks like an
 *     email. If any remaining Details text looks like an email address the whole Details is replaced by a
 *     marker. The browser label is blanked only on account-linked rows.
 *   - Every pass works in steps of at most ACTIVITY_LOG_RETENTION_BATCH rows by `Id`, so no long lock
 *     holds up new log lines. The address pass also clears ProxyVpnDetail's raw x-forwarded-for / x-real-ip
 *     headers, and picks rows by 'full address, chain or raw header still present'.
 *   - Query words (`activityLogRetentionQueryRows`): rows older than the limit that still carry a
 *     Details.query line (written before #2401, when typed words were kept) lose it, signed in or not.
 *     My reading of D-116 and the privacy page: typed words are free text and cannot be vouched for.
 *   - Addresses (`activityLogShortenIp`, `activityLogRetentionIpRows`): IPv4 loses its last number (set
 *     to 0); IPv6 keeps only its first 48 bits (the last 80 bits are zeroed). IpProxyChain is cleared on
 *     those rows because it holds full addresses. Applies to rows older than the limit whose country is on
 *     the list, or unknown (treated as personal data). The list is the tblAppSettings key
 *     `activity_log_personal_data_regions` (comma-separated ISO country codes), a Global Admin setting;
 *     the default is the UK and the EU/EEA.
 *   - Each applied change writes a line to tblActivityLogRetentionRuns (kind, rule, plain reason, country,
 *     age limit, rows). Apply REFUSES to run if that table is missing, so no change is ever unexplained.
 *   - A dry run changes nothing and writes nothing.
 *
 * This file needs only a mysqli handle (no other include), so it can be used from the CLI job in
 * appWeb/.sql/ without reaching into the renamed docroot (rule #41).
 *
 * @link https://www.php.net/manual/en/function.inet-pton.php
 */

/** Default age limit, in days, for account-linked data and for full network addresses (D-116, D-117). */
const ACTIVITY_LOG_RETENTION_DEFAULT_DAYS = 90;

/** tblAppSettings key: days before account-linked data is blanked. */
const ACTIVITY_LOG_RETENTION_ACCOUNT_DAYS_KEY = 'activity_log_account_data_days';

/** tblAppSettings key: days before a full network address is shortened (where the law treats it as personal). */
const ACTIVITY_LOG_RETENTION_IP_DAYS_KEY = 'activity_log_ip_full_days';

/** tblAppSettings key: comma-separated country codes whose visitors' network addresses count as personal data. */
const ACTIVITY_LOG_RETENTION_REGIONS_KEY = 'activity_log_personal_data_regions';

/**
 * Starting list of countries whose law treats a network address as personal data: the UK and the EU/EEA.
 * A Global Admin can change it with the setting above. Not legal advice; the owner decides.
 */
const ACTIVITY_LOG_RETENTION_DEFAULT_REGIONS = [
    'GB', 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT',
    'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'IS', 'LI', 'NO',
];

/** Details keys that can hold who a person is or what they typed; removed from account rows. */
const ACTIVITY_LOG_RETENTION_DETAIL_KEYS = [
    'username', 'email', 'user', 'login', 'identifier', 'query', 'display_name', 'displayName', 'name_used',
    'admin', 'user_id', 'userId', 'target_user', 'target_user_id', 'owner_id', 'ownerId', 'member_id', 'actor_id',
    'adminEmail', 'newEmail', 'new_email', 'old_email', 'target_email',
];

/** The most rows one UPDATE touches, so a long lock never blocks new log lines (S3 of the #2401 review). */
const ACTIVITY_LOG_RETENTION_BATCH = 5000;

/** A pattern (no backslashes, so it reads the same on MySQL and MariaDB) for an email-like piece of text. */
const ACTIVITY_LOG_RETENTION_EMAIL_REGEXP = '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+[.][A-Za-z]{2,}';

/**
 * Read one setting. Missing, empty or unreadable gives the default.
 */
function activityLogRetentionSetting(\mysqli $db, string $key, string $default): string
{
    try {
        $stmt = $db->prepare('SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = ? LIMIT 1');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        $v = $row !== null ? trim((string)$row[0]) : '';
        return $v !== '' ? $v : $default;
    } catch (\Throwable $_e) {
        return $default;
    }
}

/** A day count from a setting, kept between 1 and 3650 (a typo can neither no-op nor wipe years at once). */
function activityLogRetentionDays(\mysqli $db, string $key): int
{
    $n = (int)activityLogRetentionSetting($db, $key, (string)ACTIVITY_LOG_RETENTION_DEFAULT_DAYS);
    return max(1, min(3650, $n > 0 ? $n : ACTIVITY_LOG_RETENTION_DEFAULT_DAYS));
}

/**
 * The countries whose visitors' addresses count as personal data. An unreadable or empty setting gives
 * the default list; entries that are not two letters are ignored.
 *
 * @return list<string> Upper-case two-letter codes.
 */
function activityLogRetentionPersonalRegions(\mysqli $db): array
{
    $raw = activityLogRetentionSetting($db, ACTIVITY_LOG_RETENTION_REGIONS_KEY, '');
    if ($raw === '') {
        return ACTIVITY_LOG_RETENTION_DEFAULT_REGIONS;
    }
    $out = [];
    foreach (explode(',', $raw) as $c) {
        $c = strtoupper(trim($c));
        if (preg_match('/^[A-Z]{2}$/', $c) === 1) {
            $out[$c] = $c;
        }
    }
    return $out === [] ? ACTIVITY_LOG_RETENTION_DEFAULT_REGIONS : array_values($out);
}

/**
 * Shorten a network address by dropping its last part: IPv4 sets the last number to 0; IPv6 keeps the first
 * 48 bits and zeroes the last 80. Anything that is not an address is returned unchanged. An IPv4 address
 * inside IPv6 (::ffff:a.b.c.d) is treated as IPv4.
 */
function activityLogShortenIp(string $ip): string
{
    /* Written with plain text handling, not inet_pton(): the outbound-address guard
       (tests/php/test-outbound-ssrf-guard.php) treats inet_pton() as the start of a
       hand-written private-address check, and this is not one. */
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $parts = explode('.', $ip);
        $parts[3] = '0';
        return implode('.', $parts);
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
        return $ip;
    }
    if (str_contains($ip, '.')) {
        /* An IPv4 address written inside IPv6 (::ffff:203.0.113.77): drop its last number. */
        return (string)preg_replace('/\.[0-9]+$/', '.0', $ip);
    }
    $halves = explode('::', strtolower($ip), 2);
    $left   = $halves[0] === '' ? [] : explode(':', $halves[0]);
    $right  = isset($halves[1]) ? ($halves[1] === '' ? [] : explode(':', $halves[1])) : [];
    $fill   = isset($halves[1]) ? max(0, 8 - count($left) - count($right)) : 0;
    $groups = array_merge($left, array_fill(0, $fill, '0'), $right);
    $keep   = array_map(static fn(string $g): string => ltrim($g, '0') === '' ? '0' : ltrim($g, '0'), array_slice($groups, 0, 3));
    while ($keep !== [] && end($keep) === '0') {
        array_pop($keep);
    }
    return implode(':', $keep) . '::';
}

/** Does the retention-record table exist (a real run needs it to say why)? */
function activityLogRetentionRecordReady(\mysqli $db): bool
{
    try {
        $r = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblActivityLogRetentionRuns' LIMIT 1");
        return $r !== false && $r->fetch_row() !== null;
    } catch (\Throwable $_e) {
        return false;
    }
}

/** SQL for the email-like test on the Details text (MySQL and MariaDB both). */
function _activityLogRetentionEmailTest(): string
{
    return "CAST(`Details` AS CHAR) REGEXP '" . ACTIVITY_LOG_RETENTION_EMAIL_REGEXP . "'";
}

/**
 * The country condition for the address pass: on the list, or not known.
 *
 * @param list<string> $regions
 * @return array{0:string,1:string,2:list<string>} [sql, bind types, bind values]
 */
function _activityLogRetentionCountryCondition(array $regions): array
{
    $marks = implode(',', array_fill(0, count($regions), '?'));
    return ["(`Country` IS NULL OR `Country` = '' OR `Country` IN ({$marks}))", str_repeat('s', count($regions)), $regions];
}

/**
 * Count, or change, the rows that match, in small steps by `Id` so no single UPDATE holds a long lock
 * (new log lines keep going in). Each step takes at most $batch matching rows, found in `Id` order.
 * A row stops matching once changed, so a second run finds nothing.
 *
 * @param string $cond  WHERE text with exactly one `?` (the age limit in days).
 * @param string $set   SET text.
 * @param int    $maxBatch Receives the largest number of rows any one step touched.
 * @return int Rows counted (dry run) or changed (real run).
 */
function _activityLogRetentionBatched(\mysqli $db, bool $apply, string $cond, string $set, int $days, int $batch, int &$maxBatch): int
{
    if (!$apply) {
        $st = $db->prepare("SELECT COUNT(*) FROM `tblActivityLog` WHERE {$cond}");
        $st->bind_param('i', $days);
        $st->execute();
        $n = (int)$st->get_result()->fetch_row()[0];
        $st->close();
        return $n;
    }
    $total = 0;
    $lastId = 0;
    while (true) {
        $st = $db->prepare("SELECT MAX(`Id`) FROM (SELECT `Id` FROM `tblActivityLog` WHERE `Id` > ? AND {$cond} ORDER BY `Id` LIMIT {$batch}) AS `b`");
        $st->bind_param('ii', $lastId, $days);
        $st->execute();
        $upper = $st->get_result()->fetch_row()[0];
        $st->close();
        if ($upper === null) {
            break;
        }
        $upper = (int)$upper;
        $up = $db->prepare("UPDATE `tblActivityLog` SET {$set} WHERE `Id` > ? AND `Id` <= ? AND {$cond}");
        $up->bind_param('iii', $lastId, $upper, $days);
        $up->execute();
        $n = (int)$up->affected_rows;
        $up->close();
        $total += $n;
        $maxBatch = max($maxBatch, $n);
        $lastId = $upper;
    }
    return $total;
}

/**
 * Run the clean-up, or count what it would do.
 *
 * @param \mysqli $db
 * @param bool    $apply true = change rows and record why; false = count only, change and write nothing.
 * @param int     $batch most rows one UPDATE may touch (a test passes a small number).
 * @return array{
 *   mode:string, accountDays:int, ipDays:int, regions:list<string>,
 *   accountRows:int, queryRows:int, ipRows:int, ipByCountry:array<string,int>,
 *   recordReady:bool, refused:?string, maxBatch:int
 * }
 */
function activityLogRetentionRun(\mysqli $db, bool $apply, int $batch = ACTIVITY_LOG_RETENTION_BATCH): array
{
    $accountDays = activityLogRetentionDays($db, ACTIVITY_LOG_RETENTION_ACCOUNT_DAYS_KEY);
    $ipDays      = activityLogRetentionDays($db, ACTIVITY_LOG_RETENTION_IP_DAYS_KEY);
    $regions     = activityLogRetentionPersonalRegions($db);
    $ready       = activityLogRetentionRecordReady($db);
    $summary = [
        'mode' => $apply ? 'apply' : 'dry-run', 'accountDays' => $accountDays, 'ipDays' => $ipDays,
        'regions' => $regions, 'accountRows' => 0, 'queryRows' => 0, 'ipRows' => 0, 'ipByCountry' => [],
        'recordReady' => $ready, 'refused' => null, 'maxBatch' => 0,
    ];
    if ($apply && !$ready) {
        $summary['refused'] = 'The clean-up record table (tblActivityLogRetentionRuns) is missing, so no change was made. Apply the "Activity-log clean-up record" card first.';
        return $summary;
    }

    $regionText = implode(', ', $regions);
    $batch = max(1, $batch);
    $summary['maxBatch'] = 0;

    /* ---- 1. Account-linked data and anything that says who a person is ------------------------- */
    /* Every old row is tested, not only rows with a UserId: a wrong-password or unknown-user row has none, yet its
       EntityId and Details can hold the typed username or email (S1 of the #2401 review). */
    $emailTest = _activityLogRetentionEmailTest();
    $emailEntity = "`EntityId` REGEXP '" . ACTIVITY_LOG_RETENTION_EMAIL_REGEXP . "'";
    $detectKeys = implode(', ', array_map(static fn(string $k): string => "'$." . $k . "'",
        array_values(array_diff(ACTIVITY_LOG_RETENTION_DETAIL_KEYS, ['query']))));
    $removes = implode(', ', array_map(static fn(string $k): string => "'$." . $k . "'", ACTIVITY_LOG_RETENTION_DETAIL_KEYS));
    $acctCond = "`CreatedAt` < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY) AND ("
        . "`UserId` IS NOT NULL"
        . " OR (`EntityType` = 'user' AND `EntityId` <> '')"
        . " OR {$emailEntity}"
        . " OR (`Details` IS NOT NULL AND (JSON_CONTAINS_PATH(`Details`, 'one', {$detectKeys}) OR {$emailTest}))"
        . ")";
    /* SET runs left to right and later parts see earlier changes, so UserAgent is decided before UserId is cleared. */
    $acctSet = "`Details` = CASE
                           WHEN `Details` IS NULL THEN NULL
                           WHEN {$emailTest} THEN JSON_OBJECT('blanked', 'account_data')
                           ELSE JSON_REMOVE(`Details`, {$removes})
                       END,
                       `UserAgent` = CASE WHEN `UserId` IS NOT NULL THEN '' ELSE `UserAgent` END,
                       `EntityId` = CASE WHEN `EntityType` = 'user' OR {$emailEntity} THEN '' ELSE `EntityId` END,
                       `UserId` = NULL";
    $summary['accountRows'] = _activityLogRetentionBatched($db, $apply, $acctCond, $acctSet, $accountDays, $batch, $summary['maxBatch']);
    if ($apply && $summary['accountRows'] > 0) {
        activityLogRetentionRecord($db, 'account_data_blanked', 'account_data_days',
            "Account-linked data (account number, browser label, who or what was typed, name or email) older than {$accountDays} days was blanked (decision D-116).",
            null, $accountDays, $summary['accountRows']);
    }

    /* ---- 2. Typed words still sitting in older request lines ----------------------------------- */
    $qCond = '`CreatedAt` < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY) AND `UserId` IS NULL AND `Details` IS NOT NULL AND JSON_CONTAINS_PATH(`Details`, \'one\', \'$.query\')';
    $summary['queryRows'] = _activityLogRetentionBatched($db, $apply, $qCond, "`Details` = JSON_REMOVE(`Details`, '$.query')", $accountDays, $batch, $summary['maxBatch']);
    if ($apply && $summary['queryRows'] > 0) {
        activityLogRetentionRecord($db, 'query_words_removed', 'account_data_days',
            "The stored request-line query (which before #2401 could hold typed search words) was removed from rows older than {$accountDays} days.",
            null, $accountDays, $summary['queryRows']);
    }

    /* ---- 3. Shorten network addresses where the law treats them as personal data ---------------- */
    [$cSql, $cTypes, $cVals] = _activityLogRetentionCountryCondition($regions);
    $ipWhere = "`CreatedAt` < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY) AND `IpAddress` <> '' AND {$cSql}";
    $rawHeaders = "'$.headers.\"x-forwarded-for\"', '$.headers.\"x-real-ip\"'";
    $lastId = 0;
    $perCountry = [];   /* '' = country not known */
    while (true) {
        $st = $db->prepare("SELECT `Id`, `IpAddress`, `Country`, `IpProxyChain`,
                                   IFNULL(JSON_CONTAINS_PATH(`ProxyVpnDetail`, 'one', {$rawHeaders}), 0)
                              FROM `tblActivityLog` WHERE `Id` > ? AND {$ipWhere} ORDER BY `Id` LIMIT {$batch}");
        $types = 'ii' . $cTypes;
        $args  = array_merge([$lastId, $ipDays], $cVals);
        $st->bind_param($types, ...$args);
        $st->execute();
        $res = $st->get_result();
        $byNew = [];   /* new address => list of [id, country] */
        $seen = 0;
        while ($row = $res->fetch_row()) {
            $seen++;
            $lastId = (int)$row[0];
            $old = (string)$row[1];
            $new = activityLogShortenIp($old);
            /* A row is still to do when its address is full, or when it still holds the proxy chain or the raw
               forwarded-address headers (those hold full addresses too, even when the address itself was already cut). */
            $hasChain  = $row[3] !== null && $row[3] !== '';
            $hasDetail = (int)$row[4] === 1;
            if ($new === $old && !$hasChain && !$hasDetail) {
                continue;
            }
            $cc = strtoupper(trim((string)$row[2]));
            $byNew[$new][] = [(int)$row[0], $cc];
        }
        $st->close();
        if ($seen === 0) {
            break;
        }
        foreach ($byNew as $new => $items) {
            foreach ($items as [$id, $cc]) {
                $perCountry[$cc] = ($perCountry[$cc] ?? 0) + 1;
            }
            if ($apply) {
                $ids = array_map(static fn(array $i): int => $i[0], $items);
                $summary['maxBatch'] = max($summary['maxBatch'], count($ids));
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $up = $db->prepare("UPDATE `tblActivityLog` SET `IpAddress` = ?, `IpProxyChain` = NULL,
                                           `ProxyVpnDetail` = IF(`ProxyVpnDetail` IS NULL, NULL, JSON_REMOVE(`ProxyVpnDetail`, {$rawHeaders}))
                                     WHERE `Id` IN ({$marks})");
                $up->bind_param('s' . str_repeat('i', count($ids)), $new, ...$ids);
                $up->execute();
                $up->close();
            }
        }
    }
    ksort($perCountry);
    foreach ($perCountry as $cc => $n) {
        $summary['ipByCountry'][$cc === '' ? 'unknown' : $cc] = $n;
        $summary['ipRows'] += $n;
    }
    if ($apply) {
        foreach ($perCountry as $cc => $n) {
            if ($cc === '') {
                activityLogRetentionRecord($db, 'ip_shortened', 'country_unknown',
                    "Network address shortened after {$ipDays} days: the visitor's country was not known, so it was treated as a region where the address is personal data (decision D-117).",
                    null, $ipDays, $n);
            } else {
                activityLogRetentionRecord($db, 'ip_shortened', 'region_personal_data',
                    "Network address shortened after {$ipDays} days: country {$cc} is on the personal-data region list ({$regionText}) (decision D-117).",
                    $cc, $ipDays, $n);
            }
        }
    }
    return $summary;
}

/** Write one line to the clean-up record. */
function activityLogRetentionRecord(\mysqli $db, string $kind, string $rule, string $reason, ?string $country, int $days, int $rows): void
{
    $reason = substr($reason, 0, 500);
    $st = $db->prepare('INSERT INTO `tblActivityLogRetentionRuns` (`RunAt`, `ChangeKind`, `RuleKey`, `Reason`, `CountryCode`, `OlderThanDays`, `RowsChanged`) VALUES (UTC_TIMESTAMP(), ?, ?, ?, ?, ?, ?)');
    $st->bind_param('ssssii', $kind, $rule, $reason, $country, $days, $rows);
    $st->execute();
    $st->close();
}

/**
 * A short printable summary of a run (plain text, safe to print in a terminal or inside <pre>).
 */
function activityLogRetentionSummaryText(array $s): string
{
    $lines = [];
    $lines[] = 'Activity-log clean-up: ' . ($s['mode'] === 'apply' ? 'APPLIED' : 'DRY RUN (nothing changed)');
    $lines[] = "Account-linked data older than {$s['accountDays']} days: {$s['accountRows']} row(s) "
        . ($s['mode'] === 'apply' ? 'blanked' : 'would be blanked');
    $lines[] = "Typed-word request lines older than {$s['accountDays']} days: {$s['queryRows']} row(s) "
        . ($s['mode'] === 'apply' ? 'cleared' : 'would be cleared');
    $lines[] = "Network addresses older than {$s['ipDays']} days: {$s['ipRows']} row(s) "
        . ($s['mode'] === 'apply' ? 'shortened' : 'would be shortened');
    foreach ($s['ipByCountry'] as $cc => $n) {
        $lines[] = "    {$cc}: {$n}";
    }
    $lines[] = 'Personal-data region list: ' . implode(', ', $s['regions']) . ' (and any visitor whose country is unknown)';
    $lines[] = 'Clean-up record table: ' . ($s['recordReady'] ? 'present' : 'MISSING (a real run is refused until it is applied)');
    if (!empty($s['refused'])) {
        $lines[] = 'REFUSED: ' . $s['refused'];
    }
    return implode("\n", $lines) . "\n";
}
