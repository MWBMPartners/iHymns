<?php

declare(strict_types=1);

/**
 * iHymns - screenshot and recording protection: who may capture, and which songs are protected (#2418, D-127/D-129/D-131/D-136)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the apps (later) hide copyrighted words and sheet music from screenshots and recordings. They need two
 * facts from the server, and this ONE file works both out:
 *   1. For a SONG: are its words protected, is its music protected? (Only a song whose words / music a person has
 *      CONFIRMED as public domain is free; everything else is protected.)
 *   2. For a PERSON: may they take captures anyway (a tester, a developer, a global admin)? Until when?
 * Nothing in the server blocks anything: it only says. The website shows a notice; the apps do the hiding.
 *
 * Detailed:
 *  - Song facts come from pdScopeSongFactsMany() in pd_scope.php (rule #57): no second copy of the public-domain rule.
 *    Words protected = words not confirmed. Music protected = music not confirmed. Any error or missing column means
 *    PROTECTED (fail safe). It is a fact about the SONG, never about the person, so it is safe in shared copies.
 *  - A person is allowed when their account is ACTIVE and one of these holds (D-131, D-136):
 *      a) they are a global admin (all three sites, no end date);
 *      b) they are in a group that carries CanCaptureProtected for this site and their membership has not ended
 *         (includes/user_groups.php; membership end dates and the removal of the membership both end it);
 *      c) a global admin gave them the exception DIRECTLY, for this site, with an END DATE that has not passed
 *         (tblCaptureExceptions; the end date is required, D-136).
 *    Any yes is enough; the LATEST end date counts. Every error, missing table or unreadable value means NO.
 *  - captureAllowedUntil() is what the app is told: the exception's own end date, or three days ahead, whichever is
 *    sooner (CAPTURE_MAX_OFFLINE_SECONDS), so a device that stays offline loses it by itself.
 *  - The emergency pause (capture_protection_paused_channels, default none) is read through channel_switch.php.
 *    It is a brake for faults, not a way to give people exceptions.
 *  - Writes to tblCaptureExceptions go through captureExceptionSet() / captureExceptionRemove() HERE and nowhere
 *    else, and callers must hold `manage_capture_exceptions` (a guard checks it, rules #22 and #48).
 *
 * @see docs/plans/screenshot-protection-2418.md  sections 3, 4, 5
 * @see appWeb/.sql/migrate-capture-exceptions.php
 * @see tests/php/test-capture-protection-core.php
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'entitlements.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'user_groups.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_scope.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'channel_switch.php';

/** The longest an app may rely on an exception without hearing from the server again: three days. */
const CAPTURE_MAX_OFFLINE_SECONDS = 259200;

/** The setting holding the sites where protection is paused (default: none). */
const CAPTURE_PAUSE_SETTING_KEY = 'capture_protection_paused_channels';

/** The sites a direct exception may name. `all` = every site. App-validated, never an ENUM (rule #20). */
const CAPTURE_EXCEPTION_SITES = ['alpha', 'beta', 'production', 'all'];

/** The longest reason text we keep. */
const CAPTURE_REASON_MAX = 255;

/* ===================== songs ===================== */

/** Facts read once per request for songs the batch primed (see captureSongFlagsPrime). */
function &captureSongFlagCache(): array
{
    static $cache = [];
    return $cache;
}

/**
 * PURE: the flag for one song from its confirmed facts. Words protected unless confirmed; music protected unless
 * confirmed. A missing fact means protected.
 *
 * @param array{lyrics?:bool,music?:bool}|null $facts
 * @return array{words:bool,music:bool}
 */
function captureSongFlagFromFacts(?array $facts): array
{
    return [
        'words' => !(($facts['lyrics'] ?? false) === true),
        'music' => !(($facts['music'] ?? false) === true),
    ];
}

/**
 * Look the facts up for ALL the songs of a batch in ONE query and remember them for this request, so the per-song
 * builder does not ask again (plan section 3: not one query per song).
 *
 * @param list<string> $songIds
 */
function captureSongFlagsPrime(\mysqli $db, array $songIds): void
{
    $cache = &captureSongFlagCache();
    $need  = [];
    foreach ($songIds as $id) {
        $id = (string)$id;
        if ($id !== '' && !array_key_exists($id, $cache)) { $need[$id] = $id; }
    }
    if ($need === []) { return; }
    foreach (pdScopeSongFactsMany($db, array_values($need)) as $id => $facts) {
        $cache[(string)$id] = captureSongFlagFromFacts($facts);
    }
}

/**
 * The flag for ONE song: ['words' => bool, 'music' => bool], true = protected. Any error means protected.
 *
 * @return array{words:bool,music:bool}
 */
function captureSongFlag(\mysqli $db, string $songId): array
{
    $cache = &captureSongFlagCache();
    if (!array_key_exists($songId, $cache)) {
        captureSongFlagsPrime($db, [$songId]);
    }
    return $cache[$songId] ?? ['words' => true, 'music' => true];
}

/**
 * Put `captureProtection` on each song of a list that carries its words (songbook export, random pick): the facts of
 * ALL the songs are asked for in ONE query, and an error means protected (both parts). A song with no id is left as
 * it is. The apps read this flag to decide what to hide, so every reply that hands over words must carry it.
 *
 * @param list<array<string,mixed>> $songs
 * @return list<array<string,mixed>>
 */
function captureAttachFlags(\mysqli $db, array $songs): array
{
    $ids = [];
    foreach ($songs as $s) {
        $id = is_array($s) ? (string)($s['id'] ?? '') : '';
        if ($id !== '') { $ids[] = $id; }
    }
    try {
        captureSongFlagsPrime($db, $ids);
    } catch (\Throwable $e) {
        /* @lock-check-ignore: fails closed: protection stays on; no words are added or copies removed. */
        /* any error: captureSongFlag() below answers protected for what it cannot read */
    }
    foreach ($songs as $i => $s) {
        $id = is_array($s) ? (string)($s['id'] ?? '') : '';
        if ($id === '') { continue; }
        try {
            $songs[$i]['captureProtection'] = captureSongFlag($db, $id);
        } catch (\Throwable $e) {
            /* @lock-check-ignore: fails closed: protection stays on; no words are added or copies removed. */
            $songs[$i]['captureProtection'] = ['words' => true, 'music' => true];
        }
    }
    return $songs;
}

/** The plain words shown on the website under protected words (#2418, plan section 6). */
const CAPTURE_NOTICE_WORDS = 'These words are under copyright. Please don\'t copy or share them without permission.';

/** The plain words shown beside protected sheet music. */
const CAPTURE_NOTICE_MUSIC = 'This sheet music is under copyright. Please don\'t copy or share it without permission.';

/**
 * The website notices for one song: ['words' => ?string, 'music' => ?string]; null = no notice. A notice only; the
 * website blocks nothing (copying and right-click blocking do not work and harm people who use assistive tools).
 * It depends ONLY on the song, so it is safe in the shared copy of the song page.
 *
 * @return array{words:?string,music:?string}
 */
function captureNoticesFor(\mysqli $db, string $songId): array
{
    $f = captureSongFlag($db, $songId);
    return [
        'words' => $f['words'] ? CAPTURE_NOTICE_WORDS : null,
        'music' => $f['music'] ? CAPTURE_NOTICE_MUSIC : null,
    ];
}

/* ===================== people ===================== */

/**
 * Is direct-exception storage in place (the table)? Cached for the request; tests reset it.
 */
function captureExceptionsReady(?\mysqli $db, bool $reset = false): bool
{
    static $ready = null;
    if ($reset) { $ready = null; return false; }
    if ($ready !== null) { return $ready; }
    if ($db === null) { return false; }
    try {
        $r = $db->query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblCaptureExceptions'"
        );
        $ready = (int)$r->fetch_row()[0] === 1;
    } catch (\Throwable $e) {
        /* @lock-check-ignore: fails closed: protection stays on; no words are added or copies removed. */
        $ready = false;
    }
    return $ready;
}

/** Parse a UTC "Y-m-d H:i:s" text into a timestamp; anything unreadable gives null. */
function captureParseUtc(?string $raw): ?int
{
    if ($raw === null || $raw === '') { return null; }
    $d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, new \DateTimeZone('UTC'));
    return $d === false ? null : $d->getTimestamp();
}

/**
 * Is this person allowed to take captures of protected songs on this site, and until when?
 *
 * @param string|null $site alpha|beta|production (default: this site)
 * @param int|null    $now  test hook: the current UNIX time
 * @return array{allowed:bool,until:?int,forever:bool,why:string,sources:list<string>}
 *         `until` = the latest end date (UNIX time) of the sources, null when there is none (no end date);
 *         `why` = a plain sentence for admins only (never sent to an app); `sources` = admin, group, person
 */
function captureExceptionFor(\mysqli $db, int $userId, ?string $site = null, ?int $now = null): array
{
    $no = ['allowed' => false, 'until' => null, 'forever' => false, 'why' => 'No exception applies.', 'sources' => []];
    $site ??= ihymns_environment();
    $now  ??= time();
    if ($userId <= 0 || !in_array($site, USER_GROUP_SITES, true)) {
        return $no;
    }
    try {
        $st = $db->prepare('SELECT `Role`, `IsActive` FROM `tblUsers` WHERE `Id` = ? LIMIT 1');
        $st->bind_param('i', $userId);
        $st->execute();
        $u = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$u || (int)$u['IsActive'] !== 1) {
            return ['allowed' => false, 'until' => null, 'forever' => false, 'why' => 'The account is not active.', 'sources' => []];
        }

        $sources = [];
        $untils  = [];     /* UNIX end dates */
        $forever = false;  /* a source with no end date */
        $why     = [];

        /* a) every global admin (D-131) */
        if ((string)$u['Role'] === 'global_admin') {
            $sources[] = 'admin';
            $forever   = true;
            $why[]     = 'they are a global admin';
        }

        /* b) a group with the ability, on this site, membership not ended (the ONE group core reads the table) */
        foreach (userGroupCapabilityGrants($db, $userId, 'CanCaptureProtected', $site) as $g) {
            $end = captureParseUtc($g['endsAt']);
            if ($g['endsAt'] !== null && ($end === null || $end <= $now)) { continue; }   /* an unreadable end date counts as ended */
            $sources[] = 'group';
            $why[]     = 'they are in the group "' . $g['name'] . '"';
            if ($end === null) { $forever = true; } else { $untils[] = $end; }
        }

        /* c) a direct exception with an end date that has not passed */
        if (captureExceptionsReady($db)) {
            $ps = $db->prepare(
                'SELECT `EndsAt` FROM `tblCaptureExceptions`
                  WHERE `UserId` = ? AND `Site` IN (?, \'all\') AND `EndsAt` > UTC_TIMESTAMP()'
            );
            $ps->bind_param('is', $userId, $site);
            $ps->execute();
            $prow = $ps->get_result()->fetch_all(MYSQLI_ASSOC);
            $ps->close();
            foreach ($prow as $r) {
                $end = captureParseUtc((string)$r['EndsAt']);
                if ($end === null || $end <= $now) { continue; }
                $sources[] = 'person';
                $untils[]  = $end;
                $why[]     = 'an admin gave them the exception directly';
            }
        }

        if ($sources === []) {
            return $no;
        }
        return [
            'allowed' => true,
            'until'   => $forever ? null : max($untils),
            'forever' => $forever,
            'why'     => ucfirst(implode('; ', array_values(array_unique($why)))) . '.',
            'sources' => array_values(array_unique($sources)),
        ];
    } catch (\Throwable $e) {
        /* @lock-check-ignore: fails closed: protection stays on; no words are added or copies removed. */
        return $no;   /* any error means no */
    }
}

/**
 * What an APP is told: the ISO time until which captures are allowed, or null (none). It is the exception's own end
 * date or three days ahead, whichever is SOONER, so an offline device loses the exception by itself.
 */
function captureAllowedUntil(\mysqli $db, int $userId, ?string $site = null, ?int $now = null): ?string
{
    $now ??= time();
    $r = captureExceptionFor($db, $userId, $site, $now);
    if (!$r['allowed']) { return null; }
    $cap   = $now + CAPTURE_MAX_OFFLINE_SECONDS;
    $until = $r['until'] === null ? $cap : min($r['until'], $cap);
    if ($until <= $now) { return null; }
    return gmdate('Y-m-d\TH:i:s\Z', $until);
}

/** Is screenshot protection paused on THIS site (the emergency brake)? Unreadable means NOT paused (protect). */
function capturePausedHere(?callable $reader = null, ?string $channel = null): bool
{
    return channelSwitchEnabledHere(CAPTURE_PAUSE_SETTING_KEY, 'none', false, $reader, $channel);
}

/* ===================== direct exceptions (writes) ===================== */

/**
 * Validate an end date given as YYYY-MM-DD (end of that UTC day) or "YYYY-MM-DD HH:MM[:SS]". It is REQUIRED (D-136),
 * must be in the future and at most one year ahead. Returns the stored UTC text, or an error sentence.
 *
 * @return array{ok:bool,value:string,error:string}
 */
function captureExceptionEndsAtParse(string $raw, ?int $now = null): array
{
    $now ??= time();
    $raw = trim($raw);
    if ($raw === '') {
        return ['ok' => false, 'value' => '', 'error' => 'An end date is required.'];
    }
    $utc = new \DateTimeZone('UTC');
    $d = null;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $utc);
        if ($d !== false && $d !== null) { $d = $d->setTime(23, 59, 59); }
    } elseif (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $raw) === 1) {
        $fmt = strlen($raw) === 16 ? '!Y-m-d H:i' : '!Y-m-d H:i:s';
        $d = \DateTimeImmutable::createFromFormat($fmt, str_replace('T', ' ', $raw), $utc);
    }
    /* createFromFormat() quietly rolls an impossible date (2026-02-31) forward; only the date as typed is accepted. */
    $typed = str_replace('T', ' ', $raw);
    /* The date AND the clock as typed must come back unchanged: "12:75" would otherwise roll into the next hour, and
       "24:30" into the next day, quietly giving a different end time from the one the admin meant. A time with no
       seconds has :00. */
    $expect = strlen($typed) === 10 ? $typed . ' 23:59:59' : (strlen($typed) === 16 ? $typed . ':00' : $typed);
    if ($d === null || $d === false || $d->format('Y-m-d H:i:s') !== $expect) {
        return ['ok' => false, 'value' => '', 'error' => 'The end date must be a real date and time, like 2026-12-31 or 2026-12-31 18:00.'];
    }
    $ts = $d->getTimestamp();
    if ($ts <= $now) {
        return ['ok' => false, 'value' => '', 'error' => 'The end date must be in the future.'];
    }
    if ($ts > $now + 366 * 86400) {
        return ['ok' => false, 'value' => '', 'error' => 'The end date must be within one year.'];
    }
    return ['ok' => true, 'value' => $d->format('Y-m-d H:i:s'), 'error' => ''];
}

/**
 * Give a person the exception directly, for one site (or all), until an end date. The CALLER must already have
 * checked `manage_capture_exceptions`. Giving it again for the same site replaces the end date and reason.
 *
 * @return array{ok:bool,status:int,error:string}
 */
function captureExceptionSet(\mysqli $db, int $userId, string $site, string $endsAtRaw, string $reason, ?int $addedBy): array
{
    if (!captureExceptionsReady($db)) {
        return ['ok' => false, 'status' => 409, 'error' => 'Direct exceptions are not set up yet (run the card on Database setup).'];
    }
    if (!in_array($site, CAPTURE_EXCEPTION_SITES, true)) {
        return ['ok' => false, 'status' => 400, 'error' => 'Choose alpha, beta, production or all sites.'];
    }
    $ends = captureExceptionEndsAtParse($endsAtRaw);
    if (!$ends['ok']) {
        return ['ok' => false, 'status' => 400, 'error' => $ends['error']];
    }
    $reason = trim($reason);
    if (mb_strlen($reason) > CAPTURE_REASON_MAX) {
        return ['ok' => false, 'status' => 400, 'error' => 'The reason must be ' . CAPTURE_REASON_MAX . ' characters or fewer.'];
    }
    try {
        $st = $db->prepare('SELECT 1 FROM `tblUsers` WHERE `Id` = ? LIMIT 1');
        $st->bind_param('i', $userId);
        $st->execute();
        $exists = $st->get_result()->fetch_row() !== null;
        $st->close();
        if (!$exists) {
            return ['ok' => false, 'status' => 404, 'error' => 'Person not found.'];
        }
        $by = $addedBy !== null && $addedBy > 0 ? $addedBy : null;
        $st = $db->prepare(
            'INSERT INTO `tblCaptureExceptions` (`UserId`, `Site`, `EndsAt`, `Reason`, `AddedBy`)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE `EndsAt` = VALUES(`EndsAt`), `Reason` = VALUES(`Reason`),
                                     `AddedBy` = VALUES(`AddedBy`), `AddedAt` = UTC_TIMESTAMP()'
        );
        $st->bind_param('isssi', $userId, $site, $ends['value'], $reason, $by);
        $st->execute();
        $st->close();
        return ['ok' => true, 'status' => 200, 'error' => ''];
    } catch (\Throwable $e) {
        error_log('[captureExceptionSet] ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'error' => 'Could not save the exception.'];
    }
}

/**
 * End a direct exception now (one site, or every site when $site is null). Removing only ever takes access away.
 *
 * @return array{ok:bool,status:int,error:string,removed:int}
 */
function captureExceptionRemove(\mysqli $db, int $userId, ?string $site = null): array
{
    if (!captureExceptionsReady($db)) {
        return ['ok' => false, 'status' => 409, 'error' => 'Direct exceptions are not set up yet.', 'removed' => 0];
    }
    if ($site !== null && !in_array($site, CAPTURE_EXCEPTION_SITES, true)) {
        return ['ok' => false, 'status' => 400, 'error' => 'Choose alpha, beta, production or all sites.', 'removed' => 0];
    }
    try {
        if ($site === null) {
            $st = $db->prepare('DELETE FROM `tblCaptureExceptions` WHERE `UserId` = ?');
            $st->bind_param('i', $userId);
        } else {
            $st = $db->prepare('DELETE FROM `tblCaptureExceptions` WHERE `UserId` = ? AND `Site` = ?');
            $st->bind_param('is', $userId, $site);
        }
        $st->execute();
        $n = $st->affected_rows;
        $st->close();
        return ['ok' => true, 'status' => 200, 'error' => '', 'removed' => max(0, (int)$n)];
    } catch (\Throwable $e) {
        error_log('[captureExceptionRemove] ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'error' => 'Could not remove the exception.', 'removed' => 0];
    }
}

/**
 * Everyone with a direct exception that has not ended, newest end date first (for the admin list).
 * Returns null when the list cannot be read, so the page can SAY so; [] means there really are none (or the storage is
 * not set up yet, which the page reports separately).
 *
 * @return list<array{userId:int,username:string,displayName:string,site:string,endsAt:string,reason:string,addedAt:string,addedBy:?int}>|null
 */
function captureExceptionList(\mysqli $db): ?array
{
    if (!captureExceptionsReady($db)) { return []; }
    try {
        $r = $db->query(
            'SELECT e.`UserId`, u.`Username`, u.`DisplayName`, e.`Site`, e.`EndsAt`, e.`Reason`, e.`AddedAt`, e.`AddedBy`, u.`IsActive`
               FROM `tblCaptureExceptions` e
               JOIN `tblUsers` u ON u.`Id` = e.`UserId`
              WHERE e.`EndsAt` > UTC_TIMESTAMP()
              ORDER BY e.`EndsAt` DESC, e.`UserId` ASC'
        );
        $out = [];
        foreach ($r->fetch_all(MYSQLI_ASSOC) as $row) {
            $out[] = [
                'userId' => (int)$row['UserId'], 'username' => (string)$row['Username'], 'displayName' => (string)$row['DisplayName'],
                'site' => (string)$row['Site'], 'endsAt' => (string)$row['EndsAt'], 'reason' => (string)$row['Reason'],
                'isActive' => (int)$row['IsActive'] === 1, 'addedAt' => (string)$row['AddedAt'], 'addedBy' => $row['AddedBy'] !== null ? (int)$row['AddedBy'] : null,
            ];
        }
        return $out;
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * EVERYONE who may take screenshots of protected songs right now, by every route, for the admin's read-only list
 * (#2418 review, plan 4.3: "the page lists everyone with an exception, through which group, since when and until when"):
 * global admins (active accounts), people in a group that carries the ability (memberships not ended), and direct
 * exceptions. Each person has one entry with every way they hold it. Null = the list could not be read (say so; do NOT
 * show "nobody").
 *
 * @return list<array{userId:int,username:string,displayName:string,ways:list<array{kind:string,label:string,sites:list<string>,since:?string,until:?string}>}>|null
 */
function captureExceptionHolders(\mysqli $db): ?array
{
    $people = [];
    $add = static function (int $id, string $user, string $display, array $way) use (&$people): void {
        $people[$id] ??= ['userId' => $id, 'username' => $user, 'displayName' => $display, 'ways' => []];
        $people[$id]['ways'][] = $way;
    };
    try {
        $r = $db->query("SELECT `Id`, `Username`, `DisplayName` FROM `tblUsers` WHERE `Role` = 'global_admin' AND `IsActive` = 1 ORDER BY `Username` ASC");
        foreach ($r->fetch_all(MYSQLI_ASSOC) as $u) {
            $add((int)$u['Id'], (string)$u['Username'], (string)$u['DisplayName'],
                 ['kind' => 'admin', 'label' => 'Global admin', 'sites' => USER_GROUP_SITES, 'since' => null, 'until' => null]);
        }
    } catch (\Throwable $e) {
        return null;
    }
    $groups = userGroupCapabilityHolders($db, 'CanCaptureProtected');
    if ($groups === null) { return null; }
    foreach ($groups as $g) {
        $add($g['userId'], $g['username'], $g['displayName'],
             ['kind' => 'group', 'label' => 'Group: ' . $g['groupName'], 'sites' => $g['sites'], 'since' => $g['addedAt'], 'until' => $g['endsAt']]);
    }
    $direct = captureExceptionList($db);
    if ($direct === null) { return null; }
    foreach ($direct as $x) {
        if (empty($x['isActive'])) { continue; } /* a deactivated account cannot sign in, so it holds nothing now */
        $add($x['userId'], $x['username'], $x['displayName'],
             ['kind' => 'person', 'label' => 'Given directly', 'sites' => $x['site'] === 'all' ? USER_GROUP_SITES : [$x['site']], 'since' => $x['addedAt'], 'until' => $x['endsAt']]);
    }
    uasort($people, static fn(array $a, array $b): int => strcasecmp($a['username'], $b['username']));
    return array_values($people);
}
