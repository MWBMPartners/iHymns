<?php

declare(strict_types=1);

/**
 * iHymns — how long the activity log is kept (#2522, decisions D-215 and D-219)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a global administrator chooses how long log lines are kept. Until someone
 * chooses, nothing is deleted. After that, the site removes older lines by itself,
 * a small batch at a time, after a page has been answered.
 *
 * Detail (plan: docs/plans/activity-log-keep-time-2522.md):
 *  - The choice is ONE row in tblAppSettings (`activity_log_keep`, JSON). A value
 *    that cannot be read or does not make sense deletes nothing.
 *  - A shorter period starts 24 hours after saving; a longer one, or "for ever",
 *    applies at once. While a wait is running, no other period starts before that
 *    wait ends (only "for ever" applies at once). The old `activity_log_retention_days` value is not a choice.
 *  - Lines that are the only copy of song information are kept; the account,
 *    address, browser and request details on them are emptied at the chosen age.
 *  - Every batch of deletions and its line in tblActivityLogRetentionRuns are
 *    saved in one transaction. No record table: nothing is deleted.
 *  - This file needs only a mysqli handle (no other include), so cleanup.php can
 *    use it from appWeb/.sql/ (rule #41).
 *
 * This is the ONLY code that deletes from tblActivityLog
 * (tests/php/test-activity-log-keep.php checks the whole tree).
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** The setting row: {"days":N,"by":userId,"at":utc,"start":utc,"prev":N,"hold":utc}. days 0 = for ever.
    `hold` is there only after a restore: nothing may be removed before it, whatever is chosen or undone. */
const ACTIVITY_LOG_KEEP_KEY = 'activity_log_keep';

/** The row the sites take turns on: the UTC time the next clean-up may start. */
const ACTIVITY_LOG_KEEP_TURN_KEY = 'activity_log_keep_turn';

/** An older setting no screen ever wrote. Shown as a suggestion only, never obeyed. */
const ACTIVITY_LOG_KEEP_OLD_KEY = 'activity_log_retention_days';

/** The offered choices, in days. Any other number from MIN to MAX is "your own". */
const ACTIVITY_LOG_KEEP_CHOICES = [
    0    => 'Keep for ever',
    90   => '90 days',
    182  => '6 months',
    365  => '1 year',
    730  => '2 years',
    2555 => '7 years',
];
const ACTIVITY_LOG_KEEP_MIN_DAYS = 30;
const ACTIVITY_LOG_KEEP_MAX_DAYS = 3650;

/** How long a shorter period waits before anything is removed. */
const ACTIVITY_LOG_KEEP_WAIT_SECONDS = 86400;

/**
 * Lines holding information found nowhere else (D-219): kept, without personal data.
 * The last two are read from "never lose the only record" (not the owner's own words):
 * the original text of a language that could not be read, and the record that lets the
 * song-language fill be undone.
 */
const ACTIVITY_LOG_KEEP_ONLY_COPY_ACTIONS = [
    'lyrics.enrichment_orphaned', 'song.merge_not_kept',
    'import.language_unrecognised', 'migration.song_language_backfill',
];

/** A key inside those lines' Details that holds an account number. */
const ACTIVITY_LOG_KEEP_ACCOUNT_KEY_PATTERN = '/(?:By|UserId|user_id)$|^(?:by|userId|AssignedTo)$/D';

/** The same rule for the database, matched with capitals counting: a whole number, or digits in quotes. */
const ACTIVITY_LOG_KEEP_ACCOUNT_SQL_PATTERN = '"([^"]*(By|UserId|user_id)|by|userId|AssignedTo)"[[:space:]]*:[[:space:]]*("[0-9]+"|-?[0-9]+[[:space:]]*[,}])';

const ACTIVITY_LOG_KEEP_BATCH       = 1000;  /* most lines one statement removes */
const ACTIVITY_LOG_KEEP_SMALL_BATCH = 200;   /* when the page cannot be sent first */
const ACTIVITY_LOG_KEEP_SECONDS     = 2.0;   /* longest one turn works */
const ACTIVITY_LOG_KEEP_HOURLY      = 3600;
const ACTIVITY_LOG_KEEP_BACKLOG     = 60;

/** A choice that may be saved: for ever, or a number of days in range. */
function activityLogKeepValidDays(int $days): bool
{
    return $days === 0 || ($days >= ACTIVITY_LOG_KEEP_MIN_DAYS && $days <= ACTIVITY_LOG_KEEP_MAX_DAYS);
}

/** "90 days", "6 months", "400 days". */
function activityLogKeepWords(int $days): string
{
    return ACTIVITY_LOG_KEEP_CHOICES[$days] ?? ($days . ' days');
}

/**
 * Read the stored text. State: never | forever | period | damaged.
 *
 * @return array{state:string,days:int,prev:int,start:string,at:string,by:int,hold:string}
 */
function activityLogKeepParse(?string $raw): array
{
    $none = ['state' => 'never', 'days' => 0, 'prev' => 0, 'start' => '', 'at' => '', 'by' => 0, 'hold' => ''];
    if ($raw === null || trim($raw) === '') {
        return $none;
    }
    $v = json_decode($raw, true);
    $date = static fn(mixed $d): bool => is_string($d) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $d) === 1;
    if (!is_array($v) || !is_int($v['days'] ?? null) || !activityLogKeepValidDays($v['days'])
        || !is_int($v['prev'] ?? null) || !activityLogKeepValidDays($v['prev'])
        || !$date($v['start'] ?? null) || !$date($v['at'] ?? null) || (isset($v['hold']) && !$date($v['hold']))) {
        return ['state' => 'damaged'] + $none;
    }
    return [
        'state' => $v['days'] === 0 ? 'forever' : 'period',
        'days'  => $v['days'],
        'prev'  => $v['prev'],
        'start' => $v['start'],
        'at'    => $v['at'],
        'by'    => (int)($v['by'] ?? 0),
        'hold'  => (string)($v['hold'] ?? ''),
    ];
}

/**
 * The setting, the turn row and the database's time, in one question.
 * A read that fails gives state `unreadable`, which deletes nothing.
 *
 * `pending` = a period is chosen but its start has not come.
 *
 * @return array{state:string,days:int,prev:int,start:string,at:string,by:int,pending:bool,raw:?string,turn:?string,old:?string,now:string}
 */
function activityLogKeepRead(\mysqli $db): array
{
    $rows = [];
    $now = '';
    try {
        $keys = "'" . ACTIVITY_LOG_KEEP_KEY . "', '" . ACTIVITY_LOG_KEEP_TURN_KEY . "', '" . ACTIVITY_LOG_KEEP_OLD_KEY . "'";
        $r = $db->query(
            "SELECT `n`.`Now`, `s`.`SettingKey`, `s`.`SettingValue`
               FROM (SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s') AS `Now`) AS `n`
               LEFT JOIN `tblAppSettings` AS `s` ON `s`.`SettingKey` IN ({$keys})"
        );
        if ($r === false) {
            throw new \RuntimeException('the setting could not be read');
        }
        while ($row = $r->fetch_assoc()) {
            $now = (string)$row['Now'];
            if ($row['SettingKey'] !== null) {
                $rows[$row['SettingKey']] = (string)$row['SettingValue'];
            }
        }
    } catch (\Throwable $e) {
        error_log('[activity_log_keep] ' . $e->getMessage());
        return ['state' => 'unreadable'] + activityLogKeepParse(null)
            + ['pending' => false, 'raw' => null, 'turn' => null, 'old' => null, 'now' => ''];
    }
    $raw = $rows[ACTIVITY_LOG_KEEP_KEY] ?? null;
    $s = activityLogKeepParse($raw);
    return $s + [
        'pending' => $s['state'] === 'period' && $s['start'] > $now,
        'raw'     => $raw,
        'turn'    => $rows[ACTIVITY_LOG_KEEP_TURN_KEY] ?? null,
        'old'     => $rows[ACTIVITY_LOG_KEEP_OLD_KEY] ?? null,
        'now'     => $now,
    ];
}

/** Is a new choice shorter than what is in force now? (0 = for ever.) */
function activityLogKeepIsShorter(int $new, int $inForce): bool
{
    return $new > 0 && ($inForce === 0 || $new < $inForce);
}

/** The period really in force: while a shorter one waits, it is still the one before. */
function activityLogKeepInForce(array $s): int
{
    return $s['pending'] ? $s['prev'] : $s['days'];
}

function _activityLogKeepWrite(\mysqli $db, int $days, int $prev, int $userId, string $now, string $start, string $hold = ''): void
{
    $json = (string)json_encode(['days' => $days, 'by' => $userId, 'at' => $now, 'start' => $start, 'prev' => $prev]
        + ($hold > $now ? ['hold' => $hold] : []));
    $key = ACTIVITY_LOG_KEEP_KEY;
    $st = $db->prepare('INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE `SettingValue` = VALUES(`SettingValue`)');
    $st->bind_param('ss', $key, $json);
    $st->execute();
    $st->close();
    /* The next visit may look at once. */
    $turn = ACTIVITY_LOG_KEEP_TURN_KEY;
    $st = $db->prepare('DELETE FROM `tblAppSettings` WHERE `SettingKey` = ?');
    $st->bind_param('s', $turn);
    $st->execute();
    $st->close();
}

/**
 * Save a choice. The caller has already checked who is asking.
 *
 * @return string The UTC time from which it applies.
 * @throws \InvalidArgumentException for a number that may not be saved.
 */
function activityLogKeepChoose(\mysqli $db, int $days, int $userId): string
{
    if (!activityLogKeepValidDays($days)) {
        throw new \InvalidArgumentException('Choose for ever, or from ' . ACTIVITY_LOG_KEEP_MIN_DAYS . ' to ' . ACTIVITY_LOG_KEEP_MAX_DAYS . ' days.');
    }
    $s = activityLogKeepRead($db);
    if ($s['state'] === 'unreadable') {
        throw new \RuntimeException('The current setting could not be read, so nothing was changed.');
    }
    /* The same number again keeps its start time: saving twice must not restart the wait. */
    if (in_array($s['state'], ['period', 'forever'], true) && $s['days'] === $days) {
        return $s['start'];
    }
    $inForce = activityLogKeepInForce($s);
    $start = $s['now'];
    if (activityLogKeepIsShorter($days, $inForce)) {
        $start = gmdate('Y-m-d H:i:s', strtotime($s['now'] . ' UTC') + ACTIVITY_LOG_KEEP_WAIT_SECONDS);
    }
    /* A wait that is running is never cut short: only "for ever" applies at once. */
    if ($s['pending'] && $days !== 0) {
        $start = max($start, $s['start']);
    }
    _activityLogKeepWrite($db, $days, $inForce, $userId, $s['now'], $start, $s['hold']);
    return $start;
}

/** Take back a choice that has not started yet. False when there is nothing waiting. */
function activityLogKeepUndo(\mysqli $db, int $userId): bool
{
    $s = activityLogKeepRead($db);
    if (!$s['pending'] || $s['prev'] === $s['days']) {
        return false;
    }
    /* Back to the period that was in force, at once, but never inside the wait after a restore. */
    _activityLogKeepWrite($db, $s['prev'], $s['prev'], $userId, $s['now'], max($s['now'], $s['hold']), $s['hold']);
    return true;
}

/**
 * An older backup brings back old lines and the old choice. Wait 24 hours from
 * now before removing anything, so someone can look at it first.
 */
function activityLogKeepAfterRestore(\mysqli $db): bool
{
    $s = activityLogKeepRead($db);
    if ($s['state'] === 'unreadable') {
        throw new \RuntimeException('the setting for how long the activity log is kept could not be read');
    }
    if ($s['state'] !== 'period') {
        return false;
    }
    $start = gmdate('Y-m-d H:i:s', strtotime($s['now'] . ' UTC') + ACTIVITY_LOG_KEEP_WAIT_SECONDS);
    $start = max($start, $s['start']);
    _activityLogKeepWrite($db, $s['days'], $s['days'], $s['by'], $s['at'], $start, $start);
    return true;
}

/** @return list<string> the columns tblActivityLog has here (an old install lacks some) */
function _activityLogKeepColumns(\mysqli $db): array
{
    return array_column($db->query('SHOW COLUMNS FROM `tblActivityLog`')->fetch_all(MYSQLI_ASSOC), 'Field');
}

/**
 * "Older than the chosen age": by CreatedAt, and a counted line also by its last
 * call, so a line still being counted is never removed. $days is our own integer.
 */
function _activityLogKeepOldSql(array $columns, int $days): string
{
    $cut = 'DATE_SUB(NOW(6), INTERVAL ' . $days . ' DAY)';
    return "`CreatedAt` < {$cut}" . (in_array('LastAt', $columns, true) ? " AND (`LastAt` IS NULL OR `LastAt` < {$cut})" : '');
}

function _activityLogKeepOnlyCopyList(): string
{
    return "'" . implode("', '", ACTIVITY_LOG_KEEP_ONLY_COPY_ACTIONS) . "'";
}

/** The only-copy lines that are old and still hold something about a person or a request. */
function _activityLogKeepPersonalSql(array $columns, int $days): string
{
    $has = [];
    foreach (['UserId', 'IpProxyChain', 'ProxyVpnIndicator', 'ProxyVpnDetail', 'RequestPath', 'Referrer', 'Country', 'DurationMs', 'RollupKey'] as $c) {
        if (in_array($c, $columns, true)) {
            $has[] = "`{$c}` IS NOT NULL";
        }
    }
    foreach (['IpAddress', 'UserAgent', 'RequestId', 'Method'] as $c) {
        if (in_array($c, $columns, true)) {
            $has[] = "`{$c}` <> ''";
        }
    }
    $has[] = "CAST(`Details` AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin REGEXP '" . ACTIVITY_LOG_KEEP_ACCOUNT_SQL_PATTERN . "'";
    return _activityLogKeepOldSql($columns, $days) . ' AND `Action` IN (' . _activityLogKeepOnlyCopyList() . ') AND (' . implode(' OR ', $has) . ')';
}

/**
 * What a period would do, and how much is waiting now.
 *
 * @return array{remove:int,blank:int,keptFrom:string} keptFrom: UTC date of the oldest line kept
 */
function activityLogKeepCount(\mysqli $db, int $days): array
{
    if ($days <= 0) {
        return ['remove' => 0, 'blank' => 0, 'keptFrom' => ''];
    }
    $columns = _activityLogKeepColumns($db);
    $remove = (int)$db->query('SELECT COUNT(*) FROM `tblActivityLog` WHERE ' . _activityLogKeepOldSql($columns, $days)
        . ' AND `Action` NOT IN (' . _activityLogKeepOnlyCopyList() . ')')->fetch_row()[0];
    $blank = (int)$db->query('SELECT COUNT(*) FROM `tblActivityLog` WHERE ' . _activityLogKeepPersonalSql($columns, $days))->fetch_row()[0];
    $from = (string)$db->query('SELECT DATE_FORMAT(DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . $days . " DAY), '%Y-%m-%d')")->fetch_row()[0];
    return ['remove' => $remove, 'blank' => $blank, 'keptFrom' => $from];
}

/** The last clean-up that removed something: [UTC time, lines], or null. */
function activityLogKeepLastRun(\mysqli $db): ?array
{
    try {
        $row = $db->query("SELECT `RunAt`, `RowsChanged` FROM `tblActivityLogRetentionRuns` WHERE `ChangeKind` = 'keep_time_delete' ORDER BY `Id` DESC LIMIT 1")->fetch_row();
        return $row === null ? null : ['at' => (string)$row[0], 'lines' => (int)$row[1]];
    } catch (\Throwable $_e) {
        return null;
    }
}

/**
 * The privacy page's sentences about how long lines are kept, from the live
 * setting. A setting that could not be read is said so, never guessed.
 *
 * @param ?array $s activityLogKeepRead()'s answer; null when there is no database.
 */
function activityLogKeepPrivacyText(?array $s): string
{
    if ($s === null || $s['state'] === 'unreadable') {
        $text = 'We could not show here, just now, how long its lines are kept.';
    } elseif ($s['state'] !== 'period') {
        $text = 'We do not at present delete its lines automatically: they are kept until we choose a period.';
    } elseif (!empty($s['blocked'])) {
        $text = 'We have chosen to remove its lines after ' . (int)$s['days'] . ' days, but removing is on hold at present, so nothing is being removed.';
    } else {
        $days = (int)$s['days'];
        $text = !empty($s['pending'])
            ? "We have chosen to remove its lines after {$days} days. Removing starts after a 24-hour wait, and then happens soon after a line reaches that age."
            : "Its lines are removed after {$days} days, soon after they reach that age.";
        $text .= ' A few lines that are the only copy of information about a song or songbook are kept longer, with the account number, internet address, browser and request details removed once they reach that age.';
    }
    return $text . ' Backups hold older lines until those backups are removed.';
}

/** May anything be removed at all here: the record table is there and no restore left its note. */
function activityLogKeepBlocked(\mysqli $db): ?string
{
    $r = $db->query("SELECT `TABLE_NAME` FROM `INFORMATION_SCHEMA`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE()
        AND `TABLE_NAME` IN ('tblActivityLogRetentionRuns', 'tblRestoreInProgress')");
    $there = array_map('strtolower', array_column($r->fetch_all(MYSQLI_ASSOC), 'TABLE_NAME'));
    if (!in_array('tblactivitylogretentionruns', $there, true)) {
        return 'no_record_table';
    }
    return in_array('tblrestoreinprogress', $there, true) ? 'restore' : null;
}

/** Take the turn: change the row only if it still holds what was read. */
function _activityLogKeepClaim(\mysqli $db, ?string $seen, string $next): bool
{
    $key = ACTIVITY_LOG_KEEP_TURN_KEY;
    if ($seen === null) {
        $st = $db->prepare('INSERT IGNORE INTO `tblAppSettings` (`SettingKey`, `SettingValue`) VALUES (?, ?)');
        $st->bind_param('ss', $key, $next);
    } else {
        $st = $db->prepare('UPDATE `tblAppSettings` SET `SettingValue` = ? WHERE `SettingKey` = ? AND `SettingValue` = ?');
        $st->bind_param('sss', $next, $key, $seen);
    }
    $st->execute();
    $taken = $st->affected_rows === 1;
    $st->close();
    return $taken;
}

/** Inside a batch: the choice must still be the one the turn started with. */
function _activityLogKeepStillChosen(\mysqli $db, string $raw): bool
{
    $key = ACTIVITY_LOG_KEEP_KEY;
    $st = $db->prepare('SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = ? LOCK IN SHARE MODE');
    $st->bind_param('s', $key);
    $st->execute();
    $row = $st->get_result()->fetch_row();
    $st->close();
    return $row !== null && (string)$row[0] === $raw;
}

/**
 * Asked before each batch, inside its transaction: the choice is unchanged, no restore
 * has started (its note or its pause file) and the caller has no reason to stop.
 */
function _activityLogKeepMayGoOn(\mysqli $db, string $raw, ?callable $held): bool
{
    if ($held !== null && $held()) {
        return false;
    }
    /* The same file and two hours as isRestorePause() in maintenance.php, which this file does not load.
       The constant is for tests only. */
    $pause = defined('IHYMNS_RESTORE_PAUSE_PATH') ? (string)IHYMNS_RESTORE_PAUSE_PATH
        : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data_share' . DIRECTORY_SEPARATOR . 'restore-in-progress.pause';
    clearstatcache(true, $pause);
    if (is_file($pause) && time() - (int)@filemtime($pause) < 7200) {
        return false;
    }
    return activityLogKeepBlocked($db) === null && _activityLogKeepStillChosen($db, $raw);
}

/** An account number: a whole number, digits in quotes, or a number set aside by _activityLogKeepCleanDetails(). */
function _activityLogKeepIsAccount(mixed $x): bool
{
    return is_int($x) || (is_string($x) && preg_match('/^(?:\d+|\x01[0-9a-f]{16}-?\d+)$/D', $x) === 1);
}

/**
 * A line's details without account numbers, or null when there is nothing to take out.
 * Every number is set aside as marked text while the details are read, then written back
 * exactly as it was: PHP would round a very large one.
 */
function _activityLogKeepCleanDetails(string $json): ?string
{
    $mark = bin2hex(random_bytes(8));
    $safe = preg_replace('/"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/', '"\\\\u0001' . $mark . '$0"', $json);
    $v = $safe === null ? null : json_decode($safe);
    if ($v === null || !_activityLogKeepDropAccounts($v)) {
        return null;
    }
    $out = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    return (string)preg_replace('/"\\\\u0001' . $mark . '([-+.0-9eE]+)"/', '$1', $out);
}

/** Remove account numbers, at any depth. True when something was taken out. */
function _activityLogKeepDropAccounts(mixed &$v): bool
{
    $changed = false;
    if ($v instanceof \stdClass) {
        foreach (get_object_vars($v) as $k => $x) {
            if (preg_match(ACTIVITY_LOG_KEEP_ACCOUNT_KEY_PATTERN, (string)$k) === 1 && _activityLogKeepIsAccount($x)) {
                unset($v->$k);
                $changed = true;
            } elseif (is_object($x) || is_array($x)) {
                $changed = _activityLogKeepDropAccounts($v->$k) || $changed;
            }
        }
    } elseif (is_array($v)) {
        foreach ($v as &$x) {
            $changed = _activityLogKeepDropAccounts($x) || $changed;
        }
        unset($x);
    }
    return $changed;
}

/** Empty the personal parts of old only-copy lines (D-219). Returns how many; sets $more. */
function _activityLogKeepBlank(\mysqli $db, array $columns, int $days, string $raw, int $batch, bool $oneBatch, float $until, bool &$more, ?callable $held = null, bool &$stopped = false): int
{
    $empty = [];
    foreach (['UserId', 'IpProxyChain', 'ProxyVpnIndicator', 'ProxyVpnDetail', 'RequestPath', 'Referrer', 'Country', 'DurationMs', 'RollupKey'] as $c) {
        if (in_array($c, $columns, true)) {
            $empty[] = "`{$c}` = NULL";
        }
    }
    foreach (['IpAddress', 'UserAgent', 'RequestId', 'Method'] as $c) {
        if (in_array($c, $columns, true)) {
            $empty[] = "`{$c}` = ''";
        }
    }
    $where = _activityLogKeepPersonalSql($columns, $days);
    $total = 0;
    $last = 0;
    do {
        $rows = $db->query("SELECT `Id`, `Details` FROM `tblActivityLog` WHERE `Id` > {$last} AND {$where} ORDER BY `Id` LIMIT {$batch}")->fetch_all(MYSQLI_ASSOC);
        if ($rows === []) {
            return $total;
        }
        $db->begin_transaction();
        try {
            if (!_activityLogKeepMayGoOn($db, $raw, $held)) {
                $db->rollback();
                $stopped = true;
                return $total;
            }
            foreach ($rows as $row) {
                $last = (int)$row['Id'];
                $details = $row['Details'];
                if ($details !== null) {
                    $details = _activityLogKeepCleanDetails((string)$details) ?? $details;
                }
                $st = $db->prepare('UPDATE `tblActivityLog` SET ' . implode(', ', $empty) . ', `Details` = ? WHERE `Id` = ?');
                $st->bind_param('si', $details, $last);
                $st->execute();
                $st->close();
            }
            $kind = 'account_data_blanked';
            $rule = 'keep_time_only_copy';
            $reason = "Account, address, browser and request details removed from lines kept as the only copy of song information, older than {$days} days (decision D-219).";
            $n = count($rows);
            $st = $db->prepare('INSERT INTO `tblActivityLogRetentionRuns` (`RunAt`, `ChangeKind`, `RuleKey`, `Reason`, `CountryCode`, `OlderThanDays`, `RowsChanged`) VALUES (UTC_TIMESTAMP(), ?, ?, ?, NULL, ?, ?)');
            $st->bind_param('sssii', $kind, $rule, $reason, $days, $n);
            $st->execute();
            $st->close();
            $db->commit();
        } catch (\Throwable $e) {
            try { $db->rollback(); } catch (\Throwable $_r) { /* nothing more to undo */ }
            throw $e;
        }
        $total += count($rows);
        if (count($rows) < $batch) {
            return $total;
        }
    } while (!$oneBatch && microtime(true) < $until);
    $more = true;
    return $total;
}

/** Remove old lines, oldest first. One record line for the turn, updated with each batch. */
function _activityLogKeepDelete(\mysqli $db, array $columns, int $days, string $raw, int $batch, bool $oneBatch, float $until, bool &$more, ?callable $held = null, bool &$stopped = false): int
{
    $sql = 'DELETE FROM `tblActivityLog` WHERE ' . _activityLogKeepOldSql($columns, $days)
        . ' AND `Action` NOT IN (' . _activityLogKeepOnlyCopyList() . ") ORDER BY `CreatedAt`, `Id` LIMIT {$batch}";
    $total = 0;
    $record = 0;
    while (true) {
        $db->begin_transaction();
        try {
            if (!_activityLogKeepMayGoOn($db, $raw, $held)) {
                $db->rollback();
                /* "Stopped early" only if there was still something to delete. */
                $left = $db->query('SELECT 1 FROM `tblActivityLog` WHERE ' . _activityLogKeepOldSql($columns, $days)
                    . ' AND `Action` NOT IN (' . _activityLogKeepOnlyCopyList() . ') LIMIT 1')->fetch_row() !== null;
                $stopped = $stopped || $left;
                return $total;
            }
            $db->query($sql);
            $n = $db->affected_rows;
            if ($n > 0 && $record === 0) {
                $reason = "Lines older than {$days} days were removed: the period a global administrator chose (decision D-215).";
                $st = $db->prepare("INSERT INTO `tblActivityLogRetentionRuns` (`RunAt`, `ChangeKind`, `RuleKey`, `Reason`, `CountryCode`, `OlderThanDays`, `RowsChanged`) VALUES (UTC_TIMESTAMP(), 'keep_time_delete', 'keep_time', ?, NULL, ?, ?)");
                $st->bind_param('sii', $reason, $days, $n);
                $st->execute();
                $record = (int)$db->insert_id;
                $st->close();
            } elseif ($n > 0) {
                $db->query('UPDATE `tblActivityLogRetentionRuns` SET `RowsChanged` = `RowsChanged` + ' . $n . ' WHERE `Id` = ' . $record);
            }
            $db->commit();
        } catch (\Throwable $e) {
            try { $db->rollback(); } catch (\Throwable $_r) { /* nothing more to undo */ }
            throw $e;
        }
        $total += max(0, $n);
        if ($n < $batch) {
            return $total;
        }
        if ($oneBatch || microtime(true) >= $until) {
            $more = true;
            return $total;
        }
    }
}

/**
 * One turn of the clean-up. Never throws: any error stops the turn and goes to
 * the PHP error log.
 *
 * @param bool  $pageSent  false = the visitor is still waiting: one small batch only.
 * @param bool  $anyTime   true for the command-line job: do not wait for the hour.
 * @param ?callable $held  asked before each batch: true stops the turn.
 * @return array{ran:bool,removed:int,blanked:int,more:bool,why:string,stopped:bool}
 *         stopped: a batch was not done because a hold began or the choice changed.
 */
function activityLogKeepTurn(
    \mysqli $db,
    bool $pageSent = true,
    bool $anyTime = false,
    int $batch = ACTIVITY_LOG_KEEP_BATCH,
    float $seconds = ACTIVITY_LOG_KEEP_SECONDS,
    ?callable $held = null
): array {
    $out = ['ran' => false, 'removed' => 0, 'blanked' => 0, 'more' => false, 'why' => '', 'stopped' => false];
    try {
        $s = activityLogKeepRead($db);
        if ($s['state'] !== 'period' || $s['pending']) {
            $out['why'] = $s['pending'] ? 'waiting' : $s['state'];
            return $out;
        }
        if (!$anyTime && $s['turn'] !== null && $s['turn'] > $s['now']) {
            $out['why'] = 'not_due';
            return $out;
        }
        $now = strtotime($s['now'] . ' UTC');
        $claim = gmdate('Y-m-d H:i:s', $now + ACTIVITY_LOG_KEEP_HOURLY);
        /* The command-line job may find the row already holding this very value. */
        if (!_activityLogKeepClaim($db, $s['turn'], $claim) && !$anyTime) {
            $out['why'] = 'another_turn';
            return $out;
        }
        $blocked = activityLogKeepBlocked($db);
        if ($blocked !== null) {
            $out['why'] = $blocked;
            return $out;
        }
        $out['ran'] = true;
        $db->query('SET SESSION innodb_lock_wait_timeout = 2');
        $columns = _activityLogKeepColumns($db);
        $size = $pageSent ? $batch : min($batch, ACTIVITY_LOG_KEEP_SMALL_BATCH);
        $until = microtime(true) + $seconds;
        $out['blanked'] = _activityLogKeepBlank($db, $columns, $s['days'], (string)$s['raw'], $size, !$pageSent, $until, $out['more'], $held, $out['stopped']);
        if (!$pageSent && $out['blanked'] > 0) {
            $out['more'] = true;   /* that was the one small batch: the deletions follow at the next turn */
        } else {
            $out['removed'] = _activityLogKeepDelete($db, $columns, $s['days'], (string)$s['raw'], $size, !$pageSent, $until, $out['more'], $held, $out['stopped']);
        }
        if ($out['more']) {
            _activityLogKeepClaim($db, $claim, gmdate('Y-m-d H:i:s', $now + ACTIVITY_LOG_KEEP_BACKLOG));
        }
    } catch (\Throwable $e) {
        /* @lock-check-ignore: the activity log only; its own transactions are rolled back above. */
        error_log('[activity_log_keep] the clean-up stopped: ' . $e->getMessage());
        $out['why'] = 'error';
    }
    return $out;
}
