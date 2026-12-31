<?php

declare(strict_types=1);

/**
 * iHymns — pause the admin pages while a database restore runs (#2524, D-225)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a restore replaces all the data, so anything somebody saves while it
 * runs is lost. Until it finishes, the admin pages and the song editor show a
 * short notice instead. Database setup stays open, because the restore is run
 * from there and that is where a stuck one is put right.
 *
 * auth.php calls this first, so every admin page and the editor's save API are
 * covered without each one asking. The same file in data_share/ that pauses
 * the public site decides (isRestorePause()); no database is read, and it is
 * ignored after two hours. The pages left open never look at it, so a file
 * left behind cannot lock anyone out of Database setup.
 *
 * @see appWeb/public_html/includes/maintenance.php  isRestorePause()
 * @see appWeb/.sql/lib/restore-marker.php           writes and removes the file
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'maintenance.php';

/* Database setup, and what is needed to get into it: a restore signs everybody
   out, so signing in has to work. */
const ADMIN_PAGES_OPEN_DURING_RESTORE = ['setup-database.php', 'setup.php', 'login.php', 'logout.php'];

const ADMIN_RESTORE_PAUSE_MESSAGE = 'A database restore is running, so the admin pages and the song editor are paused. '
    . 'Nothing can be saved until it finishes. Keep any unsaved work open and try again in a few minutes.';

/** Stop this request with the notice if it is a paused admin page. Returns otherwise. */
function adminEnforceRestorePause(): void
{
    /* Only scripts inside manage/: api.php and index.php load auth.php too and pause themselves. */
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $manage = realpath(dirname(__DIR__));
    if ($script === false || $manage === false || !str_starts_with($script, $manage . DIRECTORY_SEPARATOR)) {
        return;
    }
    if ((dirname($script) === $manage && in_array(basename($script), ADMIN_PAGES_OPEN_DURING_RESTORE, true))
        || !isRestorePause()) {
        return;
    }

    /* A script wants data it can read; a person wants a page. */
    if (adminRequestWantsJson() || adminSignedOutDecision($_SERVER) === 'json' || isset($_SERVER['HTTP_AUTHORIZATION'])) {
        maintenanceSend503Headers();
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
        }
        echo activityLogJsonEncode(['ok' => false, 'error' => ADMIN_RESTORE_PAUSE_MESSAGE, 'maintenance' => true], JSON_UNESCAPED_SLASHES);
        exit;
    }

    require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'error_page.php';
    renderErrorPage(503, [
        'title'      => 'Paused for a restore',
        'message'    => ADMIN_RESTORE_PAUSE_MESSAGE,
        'code'       => '',
        'retryAfter' => 120,
        'actions'    => [
            ['label' => 'Database setup', 'href' => '/manage/setup-database'],
            ['label' => 'Try again', 'href' => adminSelfPath(), 'primary' => true],
        ],
    ]);
    exit;
}
