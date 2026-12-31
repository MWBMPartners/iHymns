<?php

declare(strict_types=1);

/**
 * iHymns — what a language tag rename says about song requests (#2553)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a song request keeps the words a person typed, so a rename never changes it. The rename
 * only says so when some request actually carries the old tag, and says it in plain words.
 * Without IHYMNS_TEST_DSN this prints SKIP: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/language_tag_audit.php';

$db = importTestDb('remapnote');
$note = static function (string $from, string $to) use ($db): array {
    $r = languageTagRemap($db, $from, $to);
    foreach ($r['perSource'] as $label => $source) {
        if (str_contains((string)$source['note'], 'request')) { return [$r['ok'], (string)$source['note']]; }
    }
    return [$r['ok'], ''];
};

[$ok, $said] = $note('de', 'de-CH');
chk('with no request carrying the old tag, nothing is said about requests', $ok && $said === '', $said);
$db->query("INSERT INTO `tblSongRequests` (`Title`, `Language`) VALUES ('Made up', 'fr'), ('Made up too', 'fr')");
[$ok, $said] = $note('fr', 'fr-CH');
chk('with two, it says how many, in plain words', $ok && $said === '2 song requests use the old tag. They are what people typed, so they were not changed.', $said);
chk('...and they are not changed', (int)$db->query("SELECT COUNT(*) FROM `tblSongRequests` WHERE `Language` = 'fr'")->fetch_row()[0] === 2);

importTestDone();
