<?php

declare(strict_types=1);

/**
 * iHymns — the import inbox tables, on a real database (#1766 step 3a)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a site that runs the migration card must end up with the same eight
 * tables as a new install; a run that stopped half way must finish later; and
 * renaming, merging or removing a song or a person must never lose an item.
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-import-inbox-schema-db.php
 */

require __DIR__ . '/fixtures/import_db.php';
$db = importTestDb('schema');
$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
define('IHYMNS_SETUP_DASHBOARD', true);

$new = ['tblImportSources', 'tblImportChecks', 'tblImportRuns', 'tblImportFiles', 'tblImportPages',
        'tblImportPageTexts', 'tblImportItems', 'tblImportItemEvents'];
/* Columns, keys and links, without the order the server happens to list keys in. */
$shape = static function () use ($db, $new): array {
    $out = [];
    foreach ($new as $t) {
        $sql = (string)$db->query("SHOW CREATE TABLE `{$t}`")->fetch_row()[1];
        $lines = array_map(static fn($l) => rtrim(trim($l), ','), explode("\n", preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql)));
        sort($lines);
        $out[$t] = implode("\n", $lines);
    }
    return $out;
};
$fresh = $shape();
foreach (array_reverse($new) as $t) { $db->query("DROP TABLE `{$t}`"); }

$setup = (string)file_get_contents($web . '/manage/setup-database.php');
foreach (['_migProbe_tableExists', '_migProbe_columnExists'] as $helper) {
    if (!preg_match('/^function ' . $helper . '\(.*?^}$/ms', $setup, $m)) { chk("setup-database.php has {$helper}", false); exit(1); }
    eval($m[0]);
}
$hasCredentials = false;
$registry = require $web . '/manage/includes/migration-registry.php';
$entry = $registry['import-inbox'] ?? null;
chk('the registry has the card', $entry !== null && $entry['script'] === 'migrate-import-inbox.php');
chk('the card is pending before it runs', $entry !== null && $entry['probe']($db) === true);

$run = static function () use ($repo): string {
    ob_start();
    (static function () use ($repo) { $isCli = true; require $repo . '/appWeb/.sql/migrate-import-inbox.php'; })();
    return (string)ob_get_clean();
};
$first = $run();
chk('the first run reports no error', !str_contains($first, 'ERROR'), $first);
$second = $run();
chk('a second run changes nothing', !str_contains($second, 'ERROR') && !str_contains($second, '[OK]'), $second);
chk('the card is applied after it runs', $entry['probe']($db) === false);
foreach ($shape() as $t => $sql) { chk("{$t} is the same as on a new install", $sql === $fresh[$t], "\n" . $sql . "\n-- expected --\n" . $fresh[$t]); }

/* A run that stopped half way: the last table is missing. Then each table on its own. */
foreach (array_reverse($new) as $t) {
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    $db->query("DROP TABLE `{$t}`");
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
    chk("missing only {$t}, the card is pending", $entry['probe']($db) === true);
    $out = $run();
    chk("…and another run puts {$t} back", !str_contains($out, 'ERROR') && $entry['probe']($db) === false, $out);
}

echo "\nsongs and people\n";
$_SERVER['HTTP_HOST'] = 'example.test'; $_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/song_relocate.php';
require_once $web . '/includes/duplicate_song_admin.php';
require_once __DIR__ . '/lib/duplicate_merge_answers.php';
$GLOBALS['_mysqliConnection'] = $db;

$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('TST', 'Test', 0, 0), ('OTH', 'Other', 0, 0)");
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES
    ('TST-1', 1, 'Invented One', 'TST', 'en'), ('TST-2', 2, 'Invented Two', 'TST', 'en')");
$db->query("INSERT INTO tblUsers (Username, DisplayName, PasswordHash, Role) VALUES ('curator', 'Curator', 'x', 'admin')");
$uid = (int)$db->insert_id;
$db->query("INSERT INTO tblImportSources (Kind, SourceKey, CreatedBy) VALUES ('pdf', 'k1', {$uid})");
$src = (int)$db->insert_id;
$db->query("INSERT INTO tblImportRuns (SourceId, Route, ClientRef, StartedBy) VALUES ({$src}, 'pdf_text', 'r1', {$uid})");
$run1 = (int)$db->insert_id;
$db->query("INSERT INTO tblImportItems (SourceId, RunId, PieceKey, SortOrder, MachineText, SongId, MatchSongId, DecidedBy)
            VALUES ({$src}, {$run1}, '1', 1000, 'invented words', 'TST-1', 'TST-1', {$uid})");
$item = static fn(): array => $db->query('SELECT SongId, MatchSongId, DecidedBy FROM tblImportItems')->fetch_assoc() ?? [];

$db->begin_transaction();
$moved = songRelocate($db, 'TST-1', 'OTH', null);
$db->commit();
$newId = (string)$db->query("SELECT SongId FROM tblSongs WHERE Title = 'Invented One'")->fetch_row()[0];
chk('a song moved to another book is followed by the item', str_starts_with($newId, 'OTH-') && $item()['SongId'] === $newId && $item()['MatchSongId'] === $newId,
    json_encode($item()) . ' ' . $newId);

$r = mergeAnswering($db, false, 'TST-2', $newId, true);
chk('merging the songs moves the item to the survivor', ($r['ok'] ?? false) && $item()['SongId'] === 'TST-2' && $item()['MatchSongId'] === 'TST-2',
    json_encode($r) . json_encode($item()));

$db->query("DELETE FROM tblSongs WHERE SongId = 'TST-2'");
chk('removing the song blanks the link and keeps the item', count($item()) === 3 && $item()['SongId'] === null && $item()['MatchSongId'] === null);
$db->query("DELETE FROM tblUsers WHERE Id = {$uid}");
chk('removing the person blanks who decided and keeps the item', count($item()) === 3 && $item()['DecidedBy'] === null);

$refused = false;
try { $db->query("DELETE FROM tblImportSources WHERE Id = {$src}"); } catch (\mysqli_sql_exception) { $refused = true; }
chk('a source with contents cannot be deleted', $refused);

/* A merge on a site that has not run the migration still works. */
$db->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ($new as $t) { $db->query("DROP TABLE `{$t}`"); }
$db->query('SET FOREIGN_KEY_CHECKS = 1');
$db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES
    ('TST-3', 3, 'Invented Three', 'TST', 'en'), ('TST-4', 4, 'Invented Four', 'TST', 'en')");
$r = mergeAnswering($db, false, 'TST-3', 'TST-4', true);
chk('a merge without the inbox tables still works', $r['ok'] ?? false, json_encode($r));

importTestDone();
