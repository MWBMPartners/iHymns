<?php

declare(strict_types=1);

/**
 * iHymns — keep set-list secrets out of every log (#2401, second Opus review R1-R3, R2)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * A shared set-list "edit link" ends in a long secret (43 characters). Whoever holds it can change the list.
 * These small functions swap that secret for a placeholder or a short one-way fingerprint before anything is
 * written to a log. They need no database, so the request log, the error-report beacon and the tests can all
 * use the same copy.
 *
 * DETAIL
 * ------
 *   - activityLogScrubPath():     `/setlist/shared/<secret>` becomes `/setlist/shared/[token]`. Also catches an
 *                                 encoded slash (`/setlist/shared%2F<secret>` or `/setlist%2Fshared/<secret>`) and doubled slashes.
 *   - activityLogScrubEntityId(): a secret-looking id is hashed ONLY when the row is about a set list (or a
 *                                 share) and the value is 40 or more characters. Long names such as
 *                                 `content_gating_enabled` on settings rows stay readable.
 *   - activityLogCleanDetails():  walks a Details array; `share_id` / `shareId` values and anything shaped like
 *                                 an edit token are hashed, and every string loses a set-list path secret.
 *
 * @link https://www.php.net/manual/en/function.preg-replace.php
 */

/** A normal id (a song id, an 8-character view link) is shorter than this; a secret edit link is 43 characters. */
const ACTIVITY_LOG_PLAIN_ID_MAX = 20;

/** An edit link's secret is 43 characters; the id of such a row is hashed from this length up (R3). */
const ACTIVITY_LOG_SECRET_ID_MIN = 40;

/** EntityType values whose EntityId can be a set-list or share secret. */
const ACTIVITY_LOG_SECRET_ENTITY_TYPES = ['setlist' => 1, 'share' => 1, 'setlist_share' => 1];

/** Detail keys (lower-case) that hold a share id; their long values are hashed. */
const ACTIVITY_LOG_SHARE_ID_KEYS = ['share_id' => 1, 'shareid' => 1];

/**
 * Replace the secret in a set-list share path with a placeholder. Works on a bare path, a whole address, or a
 * piece of text (an error message or a stack line) that contains one.
 */
function activityLogScrubPath(string $path): string
{
    /* Starts at a fixed word (never a repeating part), so a long run of slashes cannot make it slow. Any slash between
       the words may be written %2F, including the one before the first word (m6 of the #2401 sixth check). Extra leading slashes are
       left where they are. */
    $out = preg_replace('~((?:/|%2[fF])setlists?(?:/|%2[fF])++shared(?:/|%2[fF])++)[^/?#\s]++~i', '$1[token]', $path);
    /* null = the matcher gave up (never seen with the possessive repeats): drop the whole text rather than keep a possible secret */
    return $out ?? '[removed]';
}

/**
 * The value stored as EntityId. A long secret-looking id on a set-list or share row becomes a short one-way
 * hash, so rows about the same list still match each other but the key is not kept. Any other row (a setting
 * name, a database script name) is kept exactly as written.
 */
function activityLogScrubEntityId(string $entityId, string $entityType = ''): string
{
    if (isset(ACTIVITY_LOG_SECRET_ENTITY_TYPES[strtolower($entityType)])
        && strlen($entityId) >= ACTIVITY_LOG_SECRET_ID_MIN
        && preg_match('/^[A-Za-z0-9_-]+$/', $entityId) === 1) {
        return 'h:' . substr(hash('sha256', $entityId), 0, 12);
    }
    return $entityId;
}

/**
 * Clean a Details array before it is stored: hash `share_id` / `shareId` values that are longer than a plain
 * id, hash any value that is exactly the shape of an edit token (43 characters of letters, digits, `-`, `_`),
 * and remove the secret from any set-list path inside a string. Nested arrays are cleaned too.
 *
 * @param array<mixed> $details
 * @return array<mixed>
 */
function activityLogCleanDetails(array $details): array
{
    foreach ($details as $k => $v) {
        if (is_array($v)) {
            $details[$k] = activityLogCleanDetails($v);
            continue;
        }
        if (!is_string($v)) {
            continue;
        }
        $v = activityLogScrubPath($v);
        if (is_string($k) && isset(ACTIVITY_LOG_SHARE_ID_KEYS[strtolower($k)])
            && strlen($v) > ACTIVITY_LOG_PLAIN_ID_MAX && preg_match('/^[A-Za-z0-9_-]+$/', $v) === 1) {
            $v = 'h:' . substr(hash('sha256', $v), 0, 12);
        } elseif (preg_match('/^[A-Za-z0-9_-]{43}$/', $v) === 1) {
            $v = 'h:' . substr(hash('sha256', $v), 0, 12);
        }
        $details[$k] = $v;
    }
    return $details;
}
