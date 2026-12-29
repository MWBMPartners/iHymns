<?php

declare(strict_types=1);

/**
 * iHymns — shared rules for saving songbooks for offline use (#2416)
 *
 * One place for the small decisions the offline-download replies share, so the
 * old `bulk_songs` reply and the new batch replies cannot drift apart.
 *
 * Plan: docs/plans/offline-background-download-2416.md
 * Decision record: docs/decisions/128-*.md
 */

/**
 * Cache-Control for the `bulk_songs` reply (#2416 S1, fault F1).
 *
 * The reply differs by reader once content gating is on, OR once the
 * public-domain rule is on (a restricted reader gets words-only songs, a
 * licensed reader gets everything). A shared cache keyed only on the address
 * could hand one kind of reader's copy to the other, so the reply is private
 * whenever either rule is in force. With both off the reply is identical for
 * everyone and stays shareable, as before.
 *
 * @param bool $gatingOn contentGatingEnabled()
 * @param bool $pdRuleOn pdScopeRuleOn()
 */
function offlineBulkCacheControl(bool $gatingOn, bool $pdRuleOn): string
{
    return ($gatingOn || $pdRuleOn)
        ? 'private, max-age=3600, must-revalidate'
        : 'public, max-age=3600, must-revalidate';
}

/** The most songs one `offline_songs` request may ask for. */
const OFFLINE_BATCH_MAX = 50;

/**
 * Read the `ids=` list of a batch request.
 *
 * Returns the cleaned, de-duplicated, upper-cased ids in the order asked, or
 * null when the request is not acceptable: empty, more than OFFLINE_BATCH_MAX,
 * or any id with characters a song id never has. (A null is a 400, not a
 * partial answer: a malformed list is a client fault, not a song result.)
 *
 * @return string[]|null
 */
function offlineParseSongIds(string $raw, int $max = OFFLINE_BATCH_MAX): ?array
{
    $raw = trim($raw);
    if ($raw === '') { return null; }
    $out = [];
    foreach (explode(',', $raw) as $part) {
        $id = strtoupper(trim($part));
        if ($id === '' || preg_match('/^[A-Z0-9_\-]{1,32}$/', $id) !== 1) { return null; }
        $out[$id] = true;
        if (count($out) > $max) { return null; }
    }
    return array_keys($out);
}

/**
 * The manifest reply: this reader's saveable songs for one songbook, each with
 * a version, and an ETag that is a fingerprint of the actual list PLUS the
 * reading scope — so swapping one song for another, or a change of reader
 * type, is noticed even when the count stays the same.
 *
 * @param array<int,array{id:string,version:int}> $rows in reading order
 * @param string                                  $scope the reader's content scope label
 * @return array{body:array,etag:string}
 */
function offlineManifestBuild(string $songbook, array $rows, string $scope): array
{
    $songs = [];
    foreach ($rows as $r) {
        $songs[] = ['id' => (string)$r['id'], 'version' => (int)$r['version']];
    }
    $etag = '"' . substr(hash('sha256', json_encode([$songbook, $scope, $songs], JSON_UNESCAPED_UNICODE)), 0, 32) . '"';
    return [
        'body' => ['songbook' => $songbook, 'scope' => $scope, 'count' => count($songs), 'songs' => $songs],
        'etag' => $etag,
    ];
}

/**
 * The result for one requested song that is NOT in this reader's list.
 *
 * Returns false when the id's prefix names a DIFFERENT songbook (the whole
 * request is then refused, 400). Otherwise one of:
 *   moved       — a permalink redirect points at a live song (`to`)
 *   gone        — removed (soft-deleted, or a redirect with no replacement)
 *   unavailable — anything else: never existed, or this reader may not have it
 *
 * Deliberately NO lookup of the song itself: a reader limited to public-domain
 * songs must not be able to tell "hidden from you" from "never existed", so
 * both are `unavailable`. The book check reads the id's own prefix
 * (`MP-0001` belongs to `MP`); a song moved to another book keeps answering
 * through its redirect.
 *
 * @param array $redirect songRedirectResolve() shape
 */
function offlineMissingResult(string $id, string $songbook, array $redirect, bool $softDeleted): array|false
{
    $dash = strpos($id, '-');
    if ($dash !== false && strcasecmp(substr($id, 0, $dash), $songbook) !== 0
        && empty($redirect['redirected'])) {
        return false;
    }
    if (!empty($redirect['redirected']) && !empty($redirect['target'])) {
        return ['id' => $id, 'status' => 'moved', 'to' => (string)$redirect['target']];
    }
    if (!empty($redirect['redirected']) || $softDeleted) {
        return ['id' => $id, 'status' => 'gone'];
    }
    return ['id' => $id, 'status' => 'unavailable'];
}


/* =========================================================================
 * The person's two download switches (#2416 W4, D-128 answers 4 and 5)
 *
 * ELI5: two optional choices sit beside the downloads. "Tell me when a download
 * finishes" is acted on by the device itself. "Let iHymns update the download card
 * on my phone's Lock Screen" is the one the SERVER must obey: until a person has
 * turned it on, nothing about their downloads may be sent to a card. Both start OFF.
 *
 * Detail: both are ordinary account settings (registry ids offline.finishAlert and
 * offline.progressPush), saved and read through the existing account settings sync
 * (`profile_sync`, listed by `profile_schema`) - that is their API twin; no separate
 * action exists. The server reads them here. Anything unreadable counts as OFF
 * (fail closed), so a database fault can never switch a push on.
 *
 * NOTHING SENDS YET. No code in this repository sends a download-progress push. Any
 * future sender (plan steps A5 and A6) MUST ask offlineProgressPushAllowed() first;
 * tests/php/test-offline-switches.php fails if a file that talks to Apple's push
 * service mentions download progress without asking it.
 * ========================================================================= */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'profile_sync.php';   /* profileItemRead() */

const OFFLINE_SWITCH_SECTION = 'offline';

/**
 * Is one of the person's offline switches on? Only a stored `true` counts.
 *
 * @param string $key 'finishAlert' or 'progressPush'
 */
function offlineSwitchOn(\mysqli $db, int $userId, string $key): bool
{
    if ($key !== 'finishAlert' && $key !== 'progressPush') {
        return false;
    }
    try {
        return profileItemRead($db, $userId, OFFLINE_SWITCH_SECTION, $key) === true;
    } catch (\Throwable $e) {
        /* @lock-check-ignore: a download alert switch; reading it as off removes nothing. */
        error_log('[offline_download] could not read a download switch: ' . $e->getMessage());
        return false;
    }
}

/** May the server update this person's download progress card? Off unless they turned it on. */
function offlineProgressPushAllowed(\mysqli $db, int $userId): bool
{
    return offlineSwitchOn($db, $userId, 'progressPush');
}
