<?php

declare(strict_types=1);

/**
 * iHymns — the old Song Editor address, /manage/editor/ (#1601, D-173)
 *
 * The old editor that lived here has been removed. This file stays only so that
 * bookmarks and links keep working: after the sign-in check it forwards to the
 * current editor (editor2.php).
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * @package    iHymns
 * @subpackage SongEditor
 * @license    Proprietary — All rights reserved
 * @requires   PHP 8.4+
 */

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
requireEditor();

/* #1601 / D-173 — the old editor is gone from this address: it ALWAYS forwards
 * to the current editor, keeping what the link asked for. Old bookmarks and six
 * other admin pages link here (?song=, ?songbook=#number=, &tab=). The browser
 * carries the #fragment across by itself. 302, not 301, so a browser does not
 * keep the answer for good. `legacy` is dropped: it asked for the old editor. */
$_qs = implode('&', array_filter(
    explode('&', (string)($_SERVER['QUERY_STRING'] ?? '')),
    static fn(string $part): bool => $part !== '' && !preg_match('/^legacy(=|$)/', $part)
));
header('Location: /manage/editor/editor2.php' . ($_qs !== '' ? '?' . $_qs : ''), true, 302);
exit;
