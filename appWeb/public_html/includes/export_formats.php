<?php

declare(strict_types=1);

/**
 * iHymns — the presentation-software export formats, by name (#2570)
 *
 * ELI5: the one list of "which programs can we make a file for, and what do we call them".
 *
 * Detail: read by the public Export menu (partials/export-menu.php) and the Collections page's Export
 * pop-up (manage/catalogues.php), so the two cannot come to name a program differently. The keys are the
 * exporter keys: window.iHymnsFormatExport in manage/editor/format-export.js, plus proPresenter7
 * (window.iHymnsProPresenter). The order is the menu's order.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

const IHYMNS_EXPORT_FORMATS = [
    'openSong'      => 'OpenSong',
    'openLyrics'    => 'OpenLyrics / OpenLP',
    'proPresenter6' => 'ProPresenter 6',
    'proPresenter7' => 'ProPresenter 7+',
    'videoPsalm'    => 'VideoPsalm',
    'freeShow'      => 'FreeShow',
    'proclaim'      => 'Proclaim',
    'chordPro'      => 'ChordPro',
];

/** Formats never yet opened in the real program: labelled "Experimental" wherever they are offered
 *  (D-029). The same keys as EXPERIMENTAL_FORMATS in manage/editor/v2/export.js. EasyWorship is not
 *  in the list above because only the staff screens offer it. */
const IHYMNS_EXPORT_UNPROVEN = ['proclaim', 'easyWorship'];
