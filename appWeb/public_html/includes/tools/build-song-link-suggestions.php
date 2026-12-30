<?php

declare(strict_types=1);

/* @pd-scope-exempt-file: a staff batch tool that scores every song pair for curators (#2280). */

/**
 * iHymns — Similar-titled-song suggestion builder (#808)
 *
 * Runs the rebuild in includes/song_match_index.php (#2441): songs that share a
 * match key are compared, and the pairs are written to
 * tblSongLinkSuggestions for /manage/duplicate-songs and the editor. A run that
 * fails leaves the earlier list. Needs the "linked song details" migration.
 *
 * USAGE:
 *   php appWeb/public_html/includes/tools/build-song-link-suggestions.php           # default 0.60 threshold
 *   php appWeb/public_html/includes/tools/build-song-link-suggestions.php 0.75      # custom threshold
 *
 *   Web entry: /manage/duplicate-songs?action=rebuild
 *
 * NOTE: Lives under appWeb/public_html/includes/ rather than the project-root
 * tools/ directory because the deploy pipeline only mirrors public_html to the
 * remote — a project-root tools/ would be missing on the server (#937). The
 * includes/ tree is web-blocked by the parent .htaccess (Deny from all on
 * `includes/`), so this script is reachable only via PHP require, never as
 * a direct HTTP GET.
 */

if (PHP_SAPI === 'cli') {
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'db_mysql.php';
    $isCli = true;
} else {
    /* Web callers must have already set up auth before requiring this file. */
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'db_mysql.php';
    $isCli = false;
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'song_match_index.php';

function _bsls_out(string $line): void
{
    global $isCli;
    echo $line . ($isCli ? "\n" : "<br>\n");
    if ($isCli) flush();
}

/* Weak pairs (0.60 to 0.80) are stored; screens leave them out until they have a list of their own. */
$threshold = 0.60;
if ($isCli && isset($argv[1]) && is_numeric($argv[1])) {
    $threshold = max(0.0, min(1.0, (float)$argv[1]));
}

$db = getDbMysqli();
if (!songMatchReady($db)) {
    _bsls_out('Nothing changed: run the "Linked song details" card on the database setup page first.');
    return;
}
@set_time_limit(0);
@ini_set('memory_limit', '512M');

$r = songMatchRebuild($db, $threshold);
if (!$r['ran']) {
    _bsls_out('Another rebuild is already running. Nothing changed.');
    return;
}
_bsls_out("Compared {$r['pairs']} pair(s) from {$r['songs']} song(s); {$r['refreshed']} song(s) had changed.");
_bsls_out("Stored {$r['high']} strong, {$r['medium']} likely and {$r['low']} possible suggestion(s); removed {$r['removed']} old one(s).");
_bsls_out("Skipped {$r['skippedKeys']} match key(s) shared by too many songs.");
if ($r['titlesTooCommon'] > 0) {
    _bsls_out("{$r['titlesTooCommon']} title(s) are shared by more than " . SONG_MATCH_TITLE_LIMIT . " songs, too many to compare by title.");
}
_bsls_out('Done.');
