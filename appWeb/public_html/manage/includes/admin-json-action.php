<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'request_log_start.php'; /* activityLogOutcome(), #2497 */

/**
 * iHymns — Admin "answer a script in JSON" helper (#2289, P11)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5:
 * The musician, tune and publisher pages used to answer a Delete by reloading
 * the whole page with a green or red banner. Deleting now waits ten seconds so
 * the person can press Undo, and the page's own script sends the delete in the
 * background when the time is up. A script cannot read a banner, so for that
 * one request the page answers with a few words of JSON instead: it worked,
 * the thing was not found, or it is still in use.
 *
 * DETAILED / WHY:
 *  - The check for "is a script asking?" is the one already in
 *    admin-error.php (adminRequestWantsJson(): the exact X-Requested-With
 *    value our own scripts send, or an Accept that asks only for JSON). This
 *    file adds no second copy of it (rule #22); it only wraps it, with a plain
 *    fallback so the helper still works when admin-error.php is not loaded.
 *  - The caller decides the HTTP status, never the wording (rule #35): 200 for
 *    done, 404 not found, 409 "still cited, needs the override", 400 for a bad
 *    request and 500 for an unexpected failure. The browser branches on that
 *    number; the message is only for showing to a person.
 *  - Nothing here decides who may delete. The page's own sign-in, entitlement
 *    and CSRF checks run first, exactly as before; adminDenyCsrf() already
 *    answers JSON on its own.
 *  - The pure status picker is separate from the part that ends the request so
 *    a test can check it without running a web request.
 *
 * @see docs/plans/editor-safety-and-timezones-2286.md  section 2.6
 * @see docs/decisions/025-editor-safety-and-save-feedback.md  item 9
 */

/**
 * Is a script (not a person with a browser page) waiting for this answer?
 *
 * @return bool
 */
function adminActionWantsJson(): bool
{
    if (function_exists('adminRequestWantsJson')) {
        return adminRequestWantsJson();
    }
    return strcasecmp((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest') === 0;
}

/**
 * The HTTP status to answer with. Pure: no output, no globals.
 *
 * Success is always 200. A failure uses the status the caller picked when it
 * detected the problem, if that is a real client or server error code;
 * anything else becomes 400 so a failure never looks like a success.
 *
 * @param bool $ok          Did the action work?
 * @param int  $errorStatus The status chosen where the problem was detected.
 * @return int
 */
function adminActionStatusFor(bool $ok, int $errorStatus): int
{
    if ($ok) {
        return 200;
    }
    return ($errorStatus >= 400 && $errorStatus <= 599) ? $errorStatus : 400;
}

/**
 * Answer a script and end the request.
 *
 * @param bool   $ok          Did the action work?
 * @param string $message     A short sentence for a person to read (plain text).
 * @param int    $errorStatus Used only when $ok is false (see adminActionStatusFor()).
 * @return never
 */
function adminActionRespondJson(bool $ok, string $message, int $errorStatus = 400): never
{
    $status = adminActionStatusFor($ok, $errorStatus);
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo activityLogJsonEncode(
        ['ok' => $ok, 'message' => $message],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
    );
    exit;
}
