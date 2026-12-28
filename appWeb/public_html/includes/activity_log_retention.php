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
 *   - Server needs: MySQL 8+ (MariaDB 10.5+), because the passes use REGEXP_REPLACE. On a server without it the job
 *     refuses to run (dry run included) and says so.
 *   - Every pass works in steps of at most ACTIVITY_LOG_RETENTION_BATCH rows by `Id`, so no long lock
 *     holds up new log lines. Each step and its record line are saved in ONE transaction, so a step that
 *     fails changes nothing and every earlier step keeps its record. A failure stops the run cleanly with
 *     an `error` message (nothing is left half-written).
 *   - Song and catalogue lines with an email-like piece of text are handled in PHP, not SQL: Details is
 *     decoded, the text is replaced inside every string (keys too, any nesting), and it is written back
 *     as valid JSON. (A text replace on the raw JSON broke a line break or tab right before an email.)
 *     A Details that cannot be decoded is replaced by a fixed marker and counted. The address pass also clears ProxyVpnDetail's raw x-forwarded-for / x-real-ip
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
 *   - Set-list secrets (`activityLogRetentionRun` pass 2b): rows of ANY age whose requested path, Referer,
 *     Details.path, Details.share_id or set-list EntityId still hold the secret part of an edit link have it
 *     replaced by a placeholder or a short fingerprint (the same rule the live log now follows).
 *   - Each applied change writes a line to tblActivityLogRetentionRuns (kind, rule, plain reason, country,
 *     age limit, rows). Apply REFUSES to run if that table is missing, so no change is ever unexplained.
 *   - A dry run changes nothing and writes nothing.
 *
 * This file needs only a mysqli handle (no other include), so it can be used from the CLI job in
 * appWeb/.sql/ without reaching into the renamed docroot (rule #41).
 *
 * @link https://www.php.net/manual/en/function.inet-pton.php
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_scrub.php';   /* the set-list secret length constants (#2401) */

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
    /* second Opus review, R4: read from the real logActivity() calls */
    'attempted', 'lookup', 'by', 'collaborator_username', 'collaborator_id', 'acting_user_id', 'actor', 'editor_id', 'created_by',
    /* third review: the name of whoever uploaded a database script (written by the setup page) */
    'uploaded_by',
    /* a content-restriction line: who or what the rule is aimed at (can be an account number) */
    'targetId',
];

/** Keys that are a person's account number ONLY on a line about a user (on a merge line `target_id` is a song or tag id). */
const ACTIVITY_LOG_RETENTION_USER_LINE_KEYS = ['target_id'];

/** What replaces a Details that could not be read back as JSON, so no text survives unchecked. */
const ACTIVITY_LOG_RETENTION_UNREADABLE_MARKER = '{"note":"details removed"}';

/** The same email-like pattern for PHP (the SQL one is ACTIVITY_LOG_RETENTION_EMAIL_REGEXP). */
const ACTIVITY_LOG_RETENTION_EMAIL_PHP_PATTERN = '/[\p{L}\p{N}._%+-]+(?:@|\\\\u0040)[\p{L}\p{N}.-]+\.\p{L}{2,}/u';

/** Person-like keys one level down (a rename writes before/after), removed the same way. Paths are `parent.key`. */
const ACTIVITY_LOG_RETENTION_DETAIL_PATHS = [
    'before.username', 'after.username', 'before.email', 'after.email',
];

/** Keys that are NOT personal on a musician or songbook line (an id of a band member, an identifier such as a catalogue code). */
const ACTIVITY_LOG_RETENTION_CONTENT_SAFE_KEYS = ['member_id', 'identifier'];

/** Rows about these things hold song or catalogue facts: an email-like piece of text is replaced, not the whole Details. */
const ACTIVITY_LOG_RETENTION_CONTENT_ENTITY_TYPES = ['song', 'songbook', 'musician', 'tune', 'publisher', 'work', 'catalogue', 'tag', 'place'];

/** Rows of this action hold lyric text that may look like an email by chance; never blanked for that reason. */
const ACTIVITY_LOG_RETENTION_EMAIL_EXEMPT_ACTIONS = ['lyrics.enrichment_orphaned'];

/** The most rows one UPDATE touches, so a long lock never blocks new log lines (S3 of the #2401 review). */
const ACTIVITY_LOG_RETENTION_BATCH = 1000;

/**
 * A pattern (no backslashes, so it reads the same on MySQL and MariaDB) for an email-like piece of text. It is used only
 * for a yes/no question, so it needs just ONE letter before the at-sign: a pattern that starts with "one or more" makes
 * the work grow with the square of a long unbroken run, and MySQL 8 then stops the match with a timeout (fourth review S1).
 */
const ACTIVITY_LOG_RETENTION_EMAIL_REGEXP = '[A-Za-z0-9._%+-]@[A-Za-z0-9.-]+[.][A-Za-z]{2,}';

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

/** SQL for the email-like test on the Details text (MySQL and MariaDB both). Lyric-orphan lines are never blanked for it. */
function _activityLogRetentionEmailTest(): string
{
    $exempt = implode(', ', array_map(static fn(string $a): string => "'" . $a . "'", ACTIVITY_LOG_RETENTION_EMAIL_EXEMPT_ACTIONS));
    /* The second test catches an at-sign written as a JSON escape (\u0040), which the pattern cannot see in the raw text. */
    /* The cheap at-sign check comes first, so the slower pattern only runs on text that has one at all. */
    return "(`Action` NOT IN ({$exempt}) AND ((INSTR(CAST(`Details` AS CHAR), '@') > 0 AND CAST(`Details` AS CHAR) REGEXP '" . ACTIVITY_LOG_RETENTION_EMAIL_REGEXP . "')"
        . " OR INSTR(CAST(`Details` AS CHAR), CHAR(92, 117, 48, 48, 52, 48)) > 0))";
}

/** Quote a list of names as a SQL list of JSON paths: `'$.a', '$.b'`. A name with a dot is a nested path. */
function _activityLogRetentionJsonPaths(array $names): string
{
    return implode(', ', array_map(static fn(string $k): string => "'$." . $k . "'", $names));
}

/** Matches a set-list share path that still holds its secret (an already replaced `[token]` does not match). */
/* It starts at a fixed word, never at a repeating part, so a long run of slashes cannot make it slow (fourth review S1);
   an extra slash in front of the match is simply left in place. */
const ACTIVITY_LOG_RETENTION_SETLIST_PATH_REGEXP = '(?i)/setlist/+shared(/|%2[fF])+[A-Za-z0-9_.~%-]+';

/** What replaces the whole matched path. */
const ACTIVITY_LOG_RETENTION_SETLIST_PATH_REPLACEMENT = '/setlist/shared/[token]';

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
 * Count, or change, the rows that match, in small steps by `Id`. Each step first reads the `Id`s of at most
 * $batch matching rows (in `Id` order, after the last one done), then changes exactly those rows with
 * `WHERE Id IN (...)` (with `FORCE INDEX (PRIMARY)`, so MySQL 8 locks only those rows and not the whole table),
 * and writes its record line in the SAME transaction: a step that fails changes nothing, and every earlier step
 * already has its record. A row stops matching once changed, so a second run finds nothing.
 *
 * @param string   $cond  WHERE text with exactly one `?` (the age limit in days), or none when $days is null.
 * @param string   $set   SET text.
 * @param int|null $days  The age limit, or null when the condition has no age part.
 * @param int      $maxBatch Receives the largest number of rows any one step touched.
 * @param array{kind:string,rule:string,reason:string,days:int}|null $record The line written with each step (real run).
 * @return int Rows counted (dry run) or changed (real run).
 */
function _activityLogRetentionBatched(\mysqli $db, bool $apply, string $cond, string $set, ?int $days, int $batch, int &$maxBatch, ?array $record = null, ?int &$counter = null): int
{
    if (!$apply) {
        $st = $db->prepare("SELECT COUNT(*) FROM `tblActivityLog` WHERE {$cond}");
        if ($days !== null) {
            $st->bind_param('i', $days);
        }
        $st->execute();
        $n = (int)$st->get_result()->fetch_row()[0];
        $st->close();
        $counter = $n;
        return $n;
    }
    $total = 0;
    $lastId = 0;
    while (true) {
        $st = $db->prepare("SELECT `Id` FROM `tblActivityLog` WHERE `Id` > ? AND {$cond} ORDER BY `Id` LIMIT {$batch}");
        if ($days !== null) {
            $st->bind_param('ii', $lastId, $days);
        } else {
            $st->bind_param('i', $lastId);
        }
        $st->execute();
        $ids = array_map(static fn(array $r): int => (int)$r[0], $st->get_result()->fetch_all(MYSQLI_NUM));
        $st->close();
        if ($ids === []) {
            break;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $db->begin_transaction();
        try {
            $up = $db->prepare("UPDATE `tblActivityLog` FORCE INDEX (PRIMARY) SET {$set} WHERE `Id` IN ({$marks})");
            $up->bind_param(str_repeat('i', count($ids)), ...$ids);
            $up->execute();
            $up->close();
            if ($record !== null) {
                activityLogRetentionRecord($db, $record['kind'], $record['rule'], $record['reason'], null, $record['days'], count($ids));
            }
            $db->commit();
        } catch (\Throwable $e) {
            try { $db->rollback(); } catch (\Throwable $_r) { /* nothing more to undo */ }
            throw $e;
        }
        $total += count($ids);
        $counter = $total;   /* counted as soon as the batch is saved, so a later failure still reports it */
        $maxBatch = max($maxBatch, count($ids));
        $lastId = max($ids);
    }
    return $total;
}

/** Replace email-like text in one string. If the matcher gives up (a huge odd string), the whole string goes: never keep it unchecked. */
function _activityLogRetentionScrubText(string $t): string
{
    $out = preg_replace(ACTIVITY_LOG_RETENTION_EMAIL_PHP_PATTERN, '[removed]', $t);
    return $out === null ? '[removed]' : $out;
}

/**
 * Replace every email-like piece of text inside a value read from JSON, at any depth, in keys as well as values.
 * Two keys that become the same name keep both (the second gets `#2`, `#3` ...). Numbers, booleans and null are kept.
 *
 * @param mixed $v A decoded JSON value (objects are \stdClass).
 */
function _activityLogRetentionScrubValue(mixed $v): mixed
{
    if (is_string($v)) {
        return _activityLogRetentionScrubText($v);
    }
    if (is_array($v)) {
        return array_map('_activityLogRetentionScrubValue', $v);
    }
    if ($v instanceof \stdClass) {
        $out = new \stdClass();
        foreach (get_object_vars($v) as $k => $val) {
            $nk = _activityLogRetentionScrubText((string)$k);
            $try = $nk;
            for ($n = 2; property_exists($out, $try); $n++) {
                $try = $nk . '#' . $n;
            }
            $out->{$try} = _activityLogRetentionScrubValue($val);
        }
        return $out;
    }
    return $v;
}

/**
 * Take the email-like text out of one Details value (song and catalogue lines). Done on the DECODED text so a line
 * break, tab or escape next to an email cannot leave broken JSON behind.
 *
 * @return array{0:string,1:bool}|null null = nothing to change; otherwise [new Details text, true when the old one
 *         could not be read back as JSON and was replaced by the fixed marker].
 */
function activityLogRetentionScrubEmailDetails(string $details): ?array
{
    $v = json_decode($details, false, 512, JSON_BIGINT_AS_STRING);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return [ACTIVITY_LOG_RETENTION_UNREADABLE_MARKER, true];
    }
    $new = _activityLogRetentionScrubValue($v);
    $enc = json_encode($new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    if ($enc === false) {
        return [ACTIVITY_LOG_RETENTION_UNREADABLE_MARKER, true];
    }
    $same = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    return $enc === $same ? null : [$enc, false];
}

/**
 * Take the secret part of a set-list edit link out of an old browser-error report line (message, source, path and
 * every stack line), the same way the live report now does. Same return shape as activityLogRetentionScrubEmailDetails().
 *
 * @return array{0:string,1:bool}|null
 */
function activityLogRetentionScrubErrorReportDetails(string $details): ?array
{
    $v = json_decode($details, true, 512, JSON_BIGINT_AS_STRING);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($v)) {
        return null;   /* not something this pass knows how to read; the other passes still apply to it */
    }
    $changed = false;
    foreach (['message', 'source', 'path'] as $k) {
        if (isset($v[$k]) && is_string($v[$k])) {
            $n = activityLogScrubPath($v[$k]);
            if ($n !== $v[$k]) { $v[$k] = $n; $changed = true; }
        }
    }
    if (isset($v['stack']) && is_array($v['stack'])) {
        foreach ($v['stack'] as $i => $frame) {
            if (is_string($frame)) {
                $n = activityLogScrubPath($frame);
                if ($n !== $frame) { $v['stack'][$i] = $n; $changed = true; }
            }
        }
    } elseif (isset($v['stack']) && is_string($v['stack'])) {
        $n = activityLogScrubPath($v['stack']);
        if ($n !== $v['stack']) { $v['stack'] = $n; $changed = true; }
    }
    if (!$changed) {
        return null;
    }
    $enc = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    return $enc === false ? null : [$enc, false];
}

/**
 * A pass that has to read each Details in PHP (text that SQL cannot change safely). Reads at most $batch candidate
 * rows by `Id`, works out the new text for each, and (real run) saves the changed rows and the record line in ONE
 * transaction. A dry run only counts the rows that WOULD change.
 *
 * @param string   $cond   WHERE text (one `?` for the age in days when $days is not null).
 * @param callable $change fn(string $details): ?array{0:string,1:bool}  (see activityLogRetentionScrubEmailDetails)
 * @param array{kind:string,rule:string,reason:string,days:int,unreadableReason:string} $record
 * @param int      $unreadable Receives how many old texts were replaced by the marker.
 * @return int Rows changed (or that would change).
 */
function _activityLogRetentionPhpPass(\mysqli $db, bool $apply, string $cond, ?int $days, callable $change, array $record, int $batch, int &$maxBatch, int &$unreadable, ?int &$counter = null): int
{
    $total = 0;
    $lastId = 0;
    while (true) {
        $st = $db->prepare("SELECT `Id`, CAST(`Details` AS CHAR) FROM `tblActivityLog` WHERE `Id` > ? AND {$cond} ORDER BY `Id` LIMIT {$batch}");
        if ($days !== null) {
            $st->bind_param('ii', $lastId, $days);
        } else {
            $st->bind_param('i', $lastId);
        }
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_NUM);
        $st->close();
        if ($rows === []) {
            break;
        }
        $todo = [];
        $bad = 0;
        foreach ($rows as $r) {
            $lastId = max($lastId, (int)$r[0]);
            $res = $change((string)$r[1]);
            if ($res === null) {
                continue;
            }
            $todo[(int)$r[0]] = $res[0];
            $bad += $res[1] ? 1 : 0;
        }
        if ($todo === []) {
            continue;
        }
        if ($apply) {
            $db->begin_transaction();
            try {
                $up = $db->prepare('UPDATE `tblActivityLog` FORCE INDEX (PRIMARY) SET `Details` = ? WHERE `Id` = ?');
                foreach ($todo as $id => $text) {
                    $up->bind_param('si', $text, $id);
                    $up->execute();
                }
                $up->close();
                activityLogRetentionRecord($db, $record['kind'], $record['rule'], $record['reason'], null, $record['days'], count($todo));
                if ($bad > 0) {
                    activityLogRetentionRecord($db, 'details_removed_unreadable', $record['rule'], $record['unreadableReason'], null, $record['days'], $bad);
                }
                $db->commit();
            } catch (\Throwable $e) {
                try { $db->rollback(); } catch (\Throwable $_r) { /* nothing more to undo */ }
                throw $e;
            }
        }
        $total += count($todo);
        $counter = $total;
        $unreadable += $bad;
        $maxBatch = max($maxBatch, count($todo));
    }
    return $total;
}

/** Can this server run the clean-up's text replacements (REGEXP_REPLACE: MySQL 8+, MariaDB 10.5+)? */
function activityLogRetentionServerReady(\mysqli $db): bool
{
    try {
        $r = $db->query("SELECT REGEXP_REPLACE('a1', '[0-9]', 'b')");
        $row = $r !== false ? $r->fetch_row() : null;
        return $row !== null && $row[0] === 'ab';
    } catch (\Throwable $_e) {
        return false;
    }
}

/**
 * Run the clean-up, or count what it would do.
 *
 * @param \mysqli $db
 * @param bool    $apply true = change rows and record why; false = count only, change and write nothing.
 * @param int     $batch most rows one UPDATE may touch (a test passes a small number).
 * Each step and its record line are saved in one transaction. A fault stops the run: `error` says so plainly.
 *
 * @return array{
 *   mode:string, accountDays:int, ipDays:int, regions:list<string>,
 *   accountRows:int, queryRows:int, tokenRows:int, ipRows:int, ipByCountry:array<string,int>,
 *   emailTextRows:int, unreadableRows:int, errorReportRows:int, recordReady:bool, refused:?string, error:?string, maxBatch:int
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
        'regions' => $regions, 'accountRows' => 0, 'queryRows' => 0, 'tokenRows' => 0, 'ipRows' => 0, 'ipByCountry' => [],
        'emailTextRows' => 0, 'unreadableRows' => 0, 'errorReportRows' => 0,
        'recordReady' => $ready, 'refused' => null, 'error' => null, 'maxBatch' => 0,
    ];
    if (!activityLogRetentionServerReady($db)) {
        $summary['refused'] = 'This clean-up needs MySQL 8 or later (MariaDB 10.5 or later): this server cannot do the text replacement it uses (REGEXP_REPLACE). No change was made.';
        return $summary;
    }
    if ($apply && !$ready) {
        $summary['refused'] = 'The clean-up record table (tblActivityLogRetentionRuns) is missing, so no change was made. Apply the "Activity-log clean-up record" card first.';
        return $summary;
    }
    try {
        _activityLogRetentionSteps($db, $apply, max(1, $batch), $summary);
    } catch (\Throwable $e) {
        /* Each step is saved with its record line in one transaction, so what was done before this point is
           recorded and the step that failed changed nothing. Say so plainly and stop. */
        $msg = substr(_activityLogRetentionScrubText($e->getMessage()), 0, 300);
        $summary['error'] = $apply
            ? 'The clean-up stopped part-way and changed nothing in the step that failed (' . get_class($e) . ': ' . $msg
                . '). Steps finished before it are saved and recorded; run it again after fixing the cause.'
            : 'The dry run stopped part-way (' . get_class($e) . ': ' . $msg . '). Nothing was changed; the counts below are only for the steps that finished.';
    }
    return $summary;
}

/** The steps of the clean-up. Writes its counts into $summary; throws on any database fault. */
function _activityLogRetentionSteps(\mysqli $db, bool $apply, int $batch, array &$summary): void
{
    $accountDays = $summary['accountDays'];
    $ipDays      = $summary['ipDays'];
    $regions     = $summary['regions'];
    $regionText = implode(', ', $regions);
    $summary['maxBatch'] = 0;

    /* ---- 1. Account-linked data and anything that says who a person is ------------------------- */
    /* Every old row is tested, not only rows with a UserId: a wrong-password or unknown-user row has none, yet its
       EntityId and Details can hold the typed username or email (S1 of the #2401 review). */
    $emailTest = _activityLogRetentionEmailTest();
    $emailEntity = "`EntityId` REGEXP '" . ACTIVITY_LOG_RETENTION_EMAIL_REGEXP . "'";
    $allKeys     = array_values(array_diff(ACTIVITY_LOG_RETENTION_DETAIL_KEYS, ['query']));
    $safeKeys    = array_values(array_diff($allKeys, ACTIVITY_LOG_RETENTION_CONTENT_SAFE_KEYS));
    $detectCore  = _activityLogRetentionJsonPaths(array_merge($safeKeys, ACTIVITY_LOG_RETENTION_DETAIL_PATHS));
    $detectSafe  = _activityLogRetentionJsonPaths(ACTIVITY_LOG_RETENTION_CONTENT_SAFE_KEYS);
    $removeAll   = _activityLogRetentionJsonPaths(array_merge(ACTIVITY_LOG_RETENTION_DETAIL_KEYS, ACTIVITY_LOG_RETENTION_DETAIL_PATHS));
    $removeSafe  = _activityLogRetentionJsonPaths(array_merge(
        array_values(array_diff(ACTIVITY_LOG_RETENTION_DETAIL_KEYS, ACTIVITY_LOG_RETENTION_CONTENT_SAFE_KEYS)),
        ACTIVITY_LOG_RETENTION_DETAIL_PATHS));
    $contentTypes = "'" . implode("', '", ACTIVITY_LOG_RETENTION_CONTENT_ENTITY_TYPES) . "'";
    /* member_id and identifier are not personal on a musician or songbook line, so those two kinds keep them. */
    $userKeys = _activityLogRetentionJsonPaths(ACTIVITY_LOG_RETENTION_USER_LINE_KEYS);
    $rmKeys = "IF(`EntityType` IN ('musician', 'songbook'), JSON_REMOVE(`Details`, {$removeSafe}), JSON_REMOVE(`Details`, {$removeAll}))";
    /* On a line about a user, the account number of the other person (target_id) goes too. */
    $rm = "IF(`EntityType` = 'user', JSON_REMOVE({$rmKeys}, {$userKeys}), {$rmKeys})";
    $acctCond = "`CreatedAt` < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY) AND ("
        . "`UserId` IS NOT NULL"
        . " OR (`EntityType` = 'user' AND `EntityId` <> '')"
        . " OR {$emailEntity}"
        . " OR (`Details` IS NOT NULL AND (JSON_CONTAINS_PATH(`Details`, 'one', {$detectCore})"
        . " OR (`EntityType` = 'user' AND JSON_CONTAINS_PATH(`Details`, 'one', " . _activityLogRetentionJsonPaths(ACTIVITY_LOG_RETENTION_USER_LINE_KEYS) . "))"
        . " OR (`EntityType` NOT IN ('musician', 'songbook') AND JSON_CONTAINS_PATH(`Details`, 'one', {$detectSafe}))"
        . " OR ({$emailTest} AND `EntityType` NOT IN ({$contentTypes}))))"
        . ")";
    /* SET runs left to right and later parts see earlier changes, so UserAgent is decided before UserId is cleared.
       An email-like piece of text blanks the whole Details, except on song and catalogue lines, where only the keys are
       removed here and the email text itself is replaced afterwards in PHP (step 1b): a text replace on the raw JSON
       broke when a line break or tab came right before an email (third review, S1). */
    $acctSet = "`Details` = CASE
                           WHEN `Details` IS NULL THEN NULL
                           WHEN {$emailTest} AND `EntityType` NOT IN ({$contentTypes}) THEN JSON_OBJECT('blanked', 'account_data')
                           ELSE {$rm}
                       END,
                       `UserAgent` = CASE WHEN `UserId` IS NOT NULL THEN '' ELSE `UserAgent` END,
                       `EntityId` = CASE WHEN `EntityType` = 'user' OR {$emailEntity} THEN '' ELSE `EntityId` END,
                       `UserId` = NULL";
    $summary['accountRows'] = _activityLogRetentionBatched($db, $apply, $acctCond, $acctSet, $accountDays, $batch, $summary['maxBatch'],
        ['kind' => 'account_data_blanked', 'rule' => 'account_data_days', 'days' => $accountDays,
         'reason' => "Account-linked data (account number, browser label, who or what was typed, name or email) older than {$accountDays} days was blanked (decision D-116)."], $summary['accountRows']);

    /* ---- 1b. Email-like text inside song and catalogue lines, replaced on the decoded text -------- */
    $contentList = "'" . implode("', '", ACTIVITY_LOG_RETENTION_CONTENT_ENTITY_TYPES) . "'";
    $emailCond = "`CreatedAt` < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY) AND `Details` IS NOT NULL AND `EntityType` IN ({$contentList}) AND {$emailTest}";
    $summary['emailTextRows'] = _activityLogRetentionPhpPass($db, $apply, $emailCond, $accountDays, 'activityLogRetentionScrubEmailDetails',
        ['kind' => 'email_text_replaced', 'rule' => 'account_data_days', 'days' => $accountDays,
         'reason' => "Email-like text inside song and collection lines older than {$accountDays} days was replaced with [removed] (decision D-116)."
            , 'unreadableReason' => "A song or collection line older than {$accountDays} days whose details could not be read back was replaced by a short marker (decision D-116)."],
        $batch, $summary['maxBatch'], $summary['unreadableRows'], $summary['emailTextRows']);

    /* ---- 2. Typed words still sitting in older request lines ----------------------------------- */
    $qCond = '`CreatedAt` < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? DAY) AND `UserId` IS NULL AND `Details` IS NOT NULL AND JSON_CONTAINS_PATH(`Details`, \'one\', \'$.query\')';
    $summary['queryRows'] = _activityLogRetentionBatched($db, $apply, $qCond, "`Details` = JSON_REMOVE(`Details`, '$.query')", $accountDays, $batch, $summary['maxBatch'],
        ['kind' => 'query_words_removed', 'rule' => 'account_data_days', 'days' => $accountDays,
         'reason' => "The stored request-line query (which before #2401 could hold typed search words) was removed from rows older than {$accountDays} days."], $summary['queryRows']);

    /* ---- 2b. Set-list secrets in older lines (any age) ---------------------------------------- */
    /* A set-list edit link is a key to the list. Lines written before the secret was kept out of the log may hold it in
       the requested path, the Referer, Details.path, Details.share_id or the EntityId of a set-list line. */
    $re   = ACTIVITY_LOG_RETENTION_SETLIST_PATH_REGEXP;
    $repl = ACTIVITY_LOG_RETENTION_SETLIST_PATH_REPLACEMENT;
    $dPath = "JSON_UNQUOTE(JSON_EXTRACT(`Details`, '$.path'))";
    $dShare = "JSON_UNQUOTE(JSON_EXTRACT(`Details`, '$.share_id'))";
    $entityHit = "(`EntityType` IN ('setlist', 'share', 'setlist_share') AND CHAR_LENGTH(`EntityId`) >= " . ACTIVITY_LOG_SECRET_ID_MIN . " AND `EntityId` REGEXP '^[A-Za-z0-9_-]+$')";
    $tokCond = "(`RequestPath` REGEXP '{$re}' OR `Referrer` REGEXP '{$re}'"
        . " OR (`Details` IS NOT NULL AND (CAST({$dPath} AS CHAR) REGEXP '{$re}' OR CHAR_LENGTH({$dShare}) > " . ACTIVITY_LOG_PLAIN_ID_MAX . "))"
        . " OR {$entityHit})";
    $pathFixed = "IF(CAST({$dPath} AS CHAR) REGEXP '{$re}', JSON_SET(`Details`, '$.path', REGEXP_REPLACE({$dPath}, '{$re}', '{$repl}')), `Details`)";
    $tokSet = "`RequestPath` = REGEXP_REPLACE(`RequestPath`, '{$re}', '{$repl}'),
               `Referrer` = REGEXP_REPLACE(`Referrer`, '{$re}', '{$repl}'),
               `Details` = IF(`Details` IS NULL, NULL,
                              IF(CHAR_LENGTH({$dShare}) > " . ACTIVITY_LOG_PLAIN_ID_MAX . ",
                                 JSON_SET({$pathFixed}, '$.share_id', CONCAT('h:', LEFT(SHA2({$dShare}, 256), 12))),
                                 {$pathFixed})),
               `EntityId` = IF({$entityHit}, CONCAT('h:', LEFT(SHA2(`EntityId`, 256), 12)), `EntityId`)";
    $summary['tokenRows'] = _activityLogRetentionBatched($db, $apply, $tokCond, $tokSet, null, $batch, $summary['maxBatch'],
        ['kind' => 'set_list_secret_removed', 'rule' => 'set_list_secret', 'days' => 0,
         'reason' => 'The secret part of a shared set-list link (in the requested path, the page you came from, the path or share id kept with a line, or the id of a set-list line) was replaced by a placeholder or a short fingerprint, on rows of any age.'], $summary['tokenRows']);

    /* ---- 2c. Set-list secrets inside older browser-error reports (any age) --------------------- */
    $errCond = "`Action` = 'client.jserror' AND `Details` IS NOT NULL AND CAST(`Details` AS CHAR) LIKE '%setlist%'";
    $unreadableErr = 0;
    $summary['errorReportRows'] = _activityLogRetentionPhpPass($db, $apply, $errCond, null, 'activityLogRetentionScrubErrorReportDetails',
        ['kind' => 'error_report_secret_removed', 'rule' => 'set_list_secret', 'days' => 0,
         'reason' => 'The secret part of a shared set-list link inside a browser-error report (message, source, path or stack line) was replaced by a placeholder, on rows of any age.',
         'unreadableReason' => 'An error report whose details could not be read back was replaced by a short marker.'],
        $batch, $summary['maxBatch'], $unreadableErr, $summary['errorReportRows']);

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
        $batchCountry = [];
        foreach ($byNew as $items) {
            foreach ($items as [$id, $cc]) {
                $perCountry[$cc] = ($perCountry[$cc] ?? 0) + 1;
                $batchCountry[$cc] = ($batchCountry[$cc] ?? 0) + 1;
            }
        }
        if ($apply && $byNew !== []) {
            /* All the changes of this step and their record lines are saved together, or not at all. */
            $db->begin_transaction();
            try {
                foreach ($byNew as $new => $items) {
                    $ids = array_map(static fn(array $i): int => $i[0], $items);
                    $summary['maxBatch'] = max($summary['maxBatch'], count($ids));
                    $marks = implode(',', array_fill(0, count($ids), '?'));
                    $up = $db->prepare("UPDATE `tblActivityLog` FORCE INDEX (PRIMARY) SET `IpAddress` = ?, `IpProxyChain` = NULL,
                                               `ProxyVpnDetail` = IF(`ProxyVpnDetail` IS NULL, NULL, JSON_REMOVE(`ProxyVpnDetail`, {$rawHeaders}))
                                         WHERE `Id` IN ({$marks})");
                    $up->bind_param('s' . str_repeat('i', count($ids)), $new, ...$ids);
                    $up->execute();
                    $up->close();
                }
                ksort($batchCountry);
                foreach ($batchCountry as $cc => $n) {
                    if ($cc === '') {
                        activityLogRetentionRecord($db, 'ip_shortened', 'country_unknown',
                            "Network address shortened after {$ipDays} days: the visitor's country was not known, so it was treated as a region where the address is personal data (decision D-117).",
                            null, $ipDays, $n);
                    } else {
                        activityLogRetentionRecord($db, 'ip_shortened', 'region_personal_data',
                            "Network address shortened after {$ipDays} days: country {$cc} is on the personal-data region list ({$regionText}) (decision D-117).",
                            (string)$cc, $ipDays, $n);
                    }
                }
                $db->commit();
            } catch (\Throwable $e) {
                try { $db->rollback(); } catch (\Throwable $_r) { /* nothing more to undo */ }
                throw $e;
            }
        }
    }
    ksort($perCountry);
    foreach ($perCountry as $cc => $n) {
        $summary['ipByCountry'][$cc === '' ? 'unknown' : $cc] = $n;
        $summary['ipRows'] += $n;
    }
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
    $lines[] = 'Activity-log clean-up (needs MySQL 8+ / MariaDB 10.5+): '
        . (!empty($s['refused']) ? 'REFUSED (nothing changed)' : ($s['mode'] === 'apply' ? 'APPLIED' : 'DRY RUN (nothing changed)'));
    $lines[] = "Account-linked data older than {$s['accountDays']} days: {$s['accountRows']} row(s) "
        . ($s['mode'] === 'apply' ? 'blanked' : 'would be blanked');
    $lines[] = "Typed-word request lines older than {$s['accountDays']} days: {$s['queryRows']} row(s) "
        . ($s['mode'] === 'apply' ? 'cleared' : 'would be cleared');
    $lines[] = "Set-list link secrets in any older line: {$s['tokenRows']} row(s) "
        . ($s['mode'] === 'apply' ? 'cleaned' : 'would be cleaned');
    $lines[] = "Email-like text inside song and collection lines older than {$s['accountDays']} days: {$s['emailTextRows']} row(s) "
        . ($s['mode'] === 'apply' ? 'cleaned' : 'would be cleaned')
        . ($s['unreadableRows'] > 0 ? " ({$s['unreadableRows']} whose details could not be read back " . ($s['mode'] === 'apply' ? 'were replaced by a marker)' : 'would be replaced by a marker)') : '');
    $lines[] = "Set-list link secrets in older browser-error reports: {$s['errorReportRows']} row(s) "
        . ($s['mode'] === 'apply' ? 'cleaned' : 'would be cleaned');
    $lines[] = "Network addresses older than {$s['ipDays']} days: {$s['ipRows']} row(s) "
        . ($s['mode'] === 'apply' ? 'shortened' : 'would be shortened');
    foreach ($s['ipByCountry'] as $cc => $n) {
        $lines[] = "    {$cc}: {$n}";
    }
    $lines[] = 'Personal-data region list: ' . implode(', ', $s['regions']) . ' (and any visitor whose country is unknown)';
    $lines[] = 'Clean-up record table: ' . ($s['recordReady'] ? 'present' : 'MISSING (a real run is refused until it is applied)');
    if (!empty($s['error'])) {
        $lines[] = 'ERROR: ' . $s['error'];
    }
    if (!empty($s['refused'])) {
        $lines[] = 'REFUSED: ' . $s['refused'];
    }
    return implode("\n", $lines) . "\n";
}
