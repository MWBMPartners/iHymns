<?php

declare(strict_types=1);

/**
 * iHymns — may this answer be kept on the device? (#2613, D-266; same rule as D-264 for the apps)
 * ============================================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: someone following a church's live service holds a "room pass" cookie. If that pass is what
 * opens songs to them, nothing from the answer may be saved on their device. This file decides, and
 * says so in one response header the website and its service worker obey:
 *
 *     X-iHymns-Keep: yes | no      (left out when there is no room pass: nothing changes)
 *
 * Only the server can decide this: only it knows the church's licence and the person's own.
 * Neither rule is written a second time here: the public-domain rule is asked of pd_scope.php and
 * the content lock of access_context.php, once WITHOUT the pass. A failed check answers 'no'.
 *
 * The pass also opens more than the right to view copyrighted words: it satisfies a song's own
 * "needs a CCLI licence" rule and opens audio. So a person without their own licence is told 'no'
 * while any song has such a rule, and the media routes run their own two checks again without the
 * pass and hand the result in. Not added to `lockOpens`: that would stop people keeping words they
 * may already see.
 *
 * For 'no', Cache-Control is replaced with `private, no-store` just before the answer leaves, so a
 * header() call made later in the request cannot undo it.
 *
 * @see https://www.php.net/manual/en/function.header-register-callback.php
 * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Cache-Control
 * Plan: docs/plans/web-follow-service-saving-2613.md
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_scope.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_check_failure.php';

/**
 * api.php actions that answer about the PERSON, or whose answer the page stores: they are worked out
 * without the room pass, so joining or leaving a service never looks like gaining or losing a licence.
 */
const ROOM_BLIND_ACTIONS = ['app_status', 'auth_me', 'song_history'];

/**
 * PURE: the decision. Any missing fact counts as "no".
 *
 * @param array{pass?:bool,failed?:bool,churchLicensed?:bool,pdRuleOn?:bool,pdRestricted?:bool,lockOn?:bool,lockOpens?:bool,passOpens?:bool} $f
 *        pdRestricted / lockOpens describe the person WITHOUT the pass. passOpens: a check is already
 *        known to refuse them without it (a song rule, or this file).
 * @return ?string null (no pass: say nothing) | 'yes' | 'no'
 */
function roomKeepDecide(array $f): ?string
{
    if (empty($f['pass'])) { return null; }
    if (($f['failed'] ?? true) !== false || !empty($f['passOpens'])) { return 'no'; }
    if (($f['churchLicensed'] ?? true) === false) { return 'yes'; }   /* the pass opens nothing */
    $closedByPd   = ($f['pdRuleOn'] ?? true) !== false && ($f['pdRestricted'] ?? true) !== false;
    $closedByLock = ($f['lockOn'] ?? true) !== false && ($f['lockOpens'] ?? false) !== true;
    return ($closedByPd || $closedByLock) ? 'no' : 'yes';
}

/**
 * Gather the facts and send the header. Call it after the person is known, before any output.
 * Does nothing when there is no room pass. Never throws.
 *
 * @param ?\Closure $allowedWithoutPass for a route that sends one file: its own checks run with no pass,
 *        true when they still allow it. Only asked when there is a pass and the church is licensed.
 */
function roomKeepSend(?int $userId, ?\Closure $allowedWithoutPass = null): void
{
    try {
        $token = pdScopeRequestPresenceToken();
        if ($token === null) { return; }
        $facts = [
            'pass'           => true,
            'churchLicensed' => pdScopePresenceLicensed($token),
            'pdRuleOn'       => false,
            'pdRestricted'   => false,
            'lockOn'         => false,
            'lockOpens'      => false,
            'passOpens'      => false,
        ];
        if ($facts['churchLicensed']) {
            $facts['passOpens'] = $allowedWithoutPass !== null && $allowedWithoutPass() !== true;
            $facts['pdRuleOn'] = pdScopeRuleOn();
            if ($facts['pdRuleOn']) {
                $facts['pdRestricted'] = pdScopeViewerState($userId, null) === 'restricted';
            }
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_lock_sites.php';
            $facts['lockOn'] = contentLockEnabledHere();
            if ($facts['lockOn']) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'access_context.php';
                $viewer = accessViewerContext($userId, 'PWA', null);
                $facts['lockOpens'] = !empty($viewer['bypass']) || !empty($viewer['caps']['view_copyrighted']);
                if (!in_array('ccli', (array)($viewer['licences'] ?? []), true)) {   /* their own, never the church's */
                    require_once __DIR__ . DIRECTORY_SEPARATOR . 'content_access.php';
                    $facts['passOpens'] = $facts['passOpens'] || contentAccessAnySongNeedsCcli(getDbMysqli());
                }
            }
        }
        $facts['failed'] = accessCheckFailed();   /* the readers above note a failed question here (D-176) */
        $keep = roomKeepDecide($facts);
    } catch (\Throwable $e) {
        accessCheckFailed($e);
        error_log('[room-keep] could not decide, answering no: ' . $e->getMessage());
        $keep = 'no';
    }
    if ($keep === null || headers_sent()) { return; }
    header('X-iHymns-Keep: ' . $keep);
    if ($keep === 'no') {
        header_register_callback(static function (): void { header('Cache-Control: private, no-store'); });
    }
}

/**
 * Who is signed in, for the entry files that have no sign-in of their own (the page shell and the two
 * media routes): the Bearer header or the host-wide sign-in cookie. Only asked when there is a room
 * pass. Unknown or any error => null, which can only make the answer stricter.
 */
function roomKeepSignedInUserId(): ?int
{
    if (pdScopeRequestPresenceToken() === null) { return null; }
    $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $token  = preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $header, $m) === 1
        ? $m[1] : (string)($_COOKIE['ihymns_auth'] ?? '');
    if (preg_match('/^[a-f0-9]{64}$/i', $token) !== 1) { return null; }
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
        $hashed = hash('sha256', $token);
        $st = getDbMysqli()->prepare(
            'SELECT t.`UserId` FROM `tblApiTokens` t JOIN `tblUsers` u ON u.`Id` = t.`UserId`
              WHERE t.`Token` = ? AND t.`ExpiresAt` > UTC_TIMESTAMP() AND u.`IsActive` = 1 LIMIT 1'
        );
        $st->bind_param('s', $hashed);
        $st->execute();
        $row = $st->get_result()->fetch_row();
        $st->close();
        return $row ? (int)$row[0] : null;
    } catch (\Throwable $e) {
        accessCheckFailed($e);
        return null;
    }
}
