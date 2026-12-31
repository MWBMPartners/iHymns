<?php

declare(strict_types=1);

/**
 * iHymns — which web folder the command-line scripts load shared code from (#2534, #2536)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: the public folder is called public_html on the main site,
 * public_html_rc, public_html_beta or public_html_dev on the others. A script in .sql/ has to
 * work out which one to read.
 *
 * Detail (rule #41): only that name and public_html_rc (the planned
 * release-candidate site), public_html_beta and public_html_dev are looked at,
 * in that order (nearest to the main site first), so a leftover copy such as public_html-old is never read. The folder holding
 * the files the caller needs wins; between equals, the one holding the most of
 * the files the other scripts need, so one run does not load shared code from
 * two folders (which would declare the same function twice).
 *
 * NOT named migrate-*: it is not a migration.
 */

if (!function_exists('ihymnsSiteFolder')) {
    /**
     * @param string       $appWeb the folder that holds .sql/ and the web folder
     * @param list<string> $needed files the caller needs, relative to the web folder
     * @return string the web folder; when none of them holds any such file,
     *                public_html, so that the require that follows names it
     */
    function ihymnsSiteFolder(string $appWeb, array $needed = []): string
    {
        if (defined('IHYMNS_INCLUDES_DIR')) {
            return dirname(IHYMNS_INCLUDES_DIR);   /* the Setup page says where it is */
        }
        $usual = ['includes/db_mysql.php', 'includes/request_log_start.php', 'includes/account_erasure_record.php',
            'includes/account_deletion.php', 'includes/activity_log_keep.php'];
        $best = $appWeb . '/public_html';
        $bestScore = [0, 0];
        foreach (['public_html', 'public_html_rc', 'public_html_beta', 'public_html_dev'] as $name) {
            $folder = $appWeb . '/' . $name;
            $held = static fn(array $files): int => count(array_filter($files, static fn(string $f): bool => is_file($folder . '/' . $f)));
            $score = [$held($needed), $held($usual)];
            if ($score > $bestScore) {
                $best = $folder;
                $bestScore = $score;
            }
        }
        return $best;
    }
}
