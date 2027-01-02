<?php

declare(strict_types=1);

/**
 * iHymns — the "Songbook code capitals" database card, with a real database (#2598, D-260)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: stores "MISC" where the book is called "Misc", runs the card, and checks
 * only the capitals changed: same songs, same ids, and a second run does nothing.
 *
 * Needs IHYMNS_TEST_DSN. Without it, says NOT RUN.
 *   php tests/php/test-songbook-code-capitals-db.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, mixed $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : ' - ' . (is_string($detail) ? $detail : json_encode($detail))) . "\n";
}

$ctx = lh_boot('ihymns_t2598_caps_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$repo = $ctx['repo'];
$db = $ctx['db'];
$d = $ctx['dsn'];

/* A throwaway copy of the script beside its own credentials file; never one in the repository. */
$tmp = sys_get_temp_dir() . '/ihymns-capscard-' . bin2hex(random_bytes(6));
mkdir($tmp . '/.sql', 0700, true);
mkdir($tmp . '/.auth', 0700);
$script = $repo . '/appWeb/.sql/migrate-songbook-code-capitals.php';
if (is_file($script)) { copy($script, $tmp . '/.sql/card.php'); }
$creds = "<?php\n";
foreach (['DB_HOST' => $d['h'], 'DB_PORT' => $d['p'], 'DB_USER' => $d['u'], 'DB_PASS' => $d['w'], 'DB_NAME' => $ctx['dbName']] as $k => $v) {
    $creds .= 'define(' . var_export($k, true) . ', ' . var_export($v, true) . ");\n";
}
file_put_contents($tmp . '/.auth/db_credentials.php', $creds);
register_shutdown_function(static function () use ($ctx, $tmp): void {
    @unlink($tmp . '/.sql/card.php');
    @unlink($tmp . '/.auth/db_credentials.php');
    @rmdir($tmp . '/.sql');
    @rmdir($tmp . '/.auth');
    @rmdir($tmp);
    lh_stop($ctx);
});
/* IHYMNS_INCLUDES_DIR is what the setup page defines; the copy has no public_html beside it. */
$code = 'define("IHYMNS_INCLUDES_DIR", ' . var_export($repo . '/appWeb/public_html/includes', true) . '); require '
      . var_export($tmp . '/.sql/card.php', true) . ';';
$run = static fn(): string => (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');

$hasCredentials = true; /* the registry reads it */
$registry = require $repo . '/appWeb/public_html/manage/includes/migration-registry.php';
$entry = $registry['songbook-code-capitals'] ?? null;
chk('the card is in the registry', $entry !== null);
chk('it is run by hand, not by "Apply all"', ($entry['manual'] ?? false) === true);
$pending = static fn(): bool => $entry !== null && $entry['probe']($db);

$db->query("INSERT IGNORE INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('Misc', 'Miscellaneous'), ('CP', 'Carol Praise')");
chk('nothing is pending on a tidy database', !$pending());

$db->query("INSERT INTO `tblSongs` (`SongId`, `SongbookAbbr`, `Title`, `Number`) VALUES
    ('MISC-000005', 'MISC', 'One', NULL), ('Misc-000006', 'misc', 'Two', NULL), ('Misc-000007', 'Misc', 'Three', NULL), ('CP-0001', 'cp', 'Four', 1)");
$db->query("INSERT INTO `tblSongbookEntries` (`SongbookAbbr`, `SongId`, `IsHome`) VALUES ('MISC', 'MISC-000005', 1), ('Misc', 'Misc-000007', 1)");
$db->query("INSERT INTO `tblIaImportCandidates` (`Identifier`, `SongbookAbbr`, `RunSha`, `SegmentIndex`, `SegmentFingerprint`, `Verdict`)
    VALUES ('item', 'MISC', REPEAT('a', 64), 0, REPEAT('b', 64), 'gap')");
$db->query("INSERT INTO `tblSongUsageEvents` (`SongId`, `UsedAt`, `KeptSongId`, `KeptSongbookAbbr`) VALUES
    ('MISC-000005', UTC_TIMESTAMP(), 'MISC-000005', 'MISC'), (NULL, UTC_TIMESTAMP(), 'GONE-0001', 'GONE')");
$db->query("INSERT INTO `tblContentRestrictions` (`EntityType`, `EntityId`, `RestrictionType`) VALUES
    ('songbook', 'MISC', 'require_licence'), ('song', 'MISC-000005', 'require_licence'), ('feature', 'misc', 'require_licence'), ('songbook', '*', 'require_licence')");

$col = static fn(string $sql): array => array_column($db->query($sql)->fetch_all(), 0);
$idsBefore = $col('SELECT CONCAT(`Id`, ":", `SongId`, ":", COALESCE(`Number`, "-")) FROM `tblSongs` ORDER BY `Id`');

chk('wrong capitals make it pending', $pending());
$out = $run();
chk('it reports no error and finishes', !str_contains($out, 'ERROR') && str_contains($out, 'Done'), $out);
chk('songs carry the book\'s spelling', $col('SELECT `SongbookAbbr` FROM `tblSongs` ORDER BY `Id`') === ['Misc', 'Misc', 'Misc', 'CP'], $col('SELECT `SongbookAbbr` FROM `tblSongs` ORDER BY `Id`'));
chk('ids and numbers are unchanged', $col('SELECT CONCAT(`Id`, ":", `SongId`, ":", COALESCE(`Number`, "-")) FROM `tblSongs` ORDER BY `Id`') === $idsBefore);
chk('songbook entries too', $col('SELECT `SongbookAbbr` FROM `tblSongbookEntries` ORDER BY `Id`') === ['Misc', 'Misc']);
chk('import candidates too', $col('SELECT `SongbookAbbr` FROM `tblIaImportCandidates`') === ['Misc']);
chk('kept usage records too, a deleted book is left', $col('SELECT `KeptSongbookAbbr` FROM `tblSongUsageEvents` ORDER BY `Id`') === ['Misc', 'GONE']);
chk('the usage record\'s song ids are unchanged', $col('SELECT `KeptSongId` FROM `tblSongUsageEvents` ORDER BY `Id`') === ['MISC-000005', 'GONE-0001']);
chk('songbook rules only, never a song or feature rule', $col('SELECT `EntityId` FROM `tblContentRestrictions` ORDER BY `Id`') === ['Misc', 'MISC-000005', 'misc', '*']);
chk('it says how many rows changed', str_contains($out, 'Rows changed in all: 7'), $out);
chk('nothing is pending afterwards', !$pending());

$out = $run();
chk('a second run changes nothing', !str_contains($out, 'ERROR') && str_contains($out, 'Rows changed in all: 0'), $out);

echo "With the song-count triggers present\n";
require_once $repo . '/appWeb/.sql/lib/songcount-triggers.php';
$made = ihymnsSongCountTriggersInstall($db, static function (string $line): void {});
chk('the three triggers are installed', $made['created'] === 3 && !$made['denied'], $made);
ihymnsSongCountRecompute($db, static function (string $line): void {}); /* as the triggers card does */
$counts = static fn(): array => $col('SELECT CONCAT(`Abbreviation`, ":", `SongCount`) FROM `tblSongbooks` WHERE `Abbreviation` IN ("Misc", "CP") ORDER BY `Abbreviation`');
$db->query("UPDATE `tblSongs` SET `SongbookAbbr` = 'MISC' WHERE `SongbookAbbr` = 'Misc'");
$db->query("UPDATE `tblSongbookEntries` SET `SongbookAbbr` = 'MISC' WHERE `SongbookAbbr` = 'Misc'");
$idsBefore = $col('SELECT CONCAT(`Id`, ":", `SongId`, ":", COALESCE(`Number`, "-")) FROM `tblSongs` ORDER BY `Id`');
$out = $run();
chk('the card still runs cleanly', !str_contains($out, 'ERROR') && str_contains($out, 'Done') && !$pending(), $out);
chk('songs and entries carry the book\'s spelling', $col('SELECT DISTINCT BINARY `SongbookAbbr` FROM `tblSongs` WHERE `SongbookAbbr` = "Misc"') === ['Misc']
    && $col('SELECT `SongbookAbbr` FROM `tblSongbookEntries` ORDER BY `Id`') === ['Misc', 'Misc']);
chk('ids and numbers are unchanged with triggers', $col('SELECT CONCAT(`Id`, ":", `SongId`, ":", COALESCE(`Number`, "-")) FROM `tblSongs` ORDER BY `Id`') === $idsBefore);
chk('the song counts are right', $counts() === ['CP:1', 'Misc:3'], $counts());

echo "Re-spelling one song\n";
require_once $repo . '/appWeb/public_html/includes/song_relocate.php';
$home = static fn(): array => $col('SELECT `SongbookAbbr` FROM `tblSongbookEntries` WHERE `SongId` = "Misc-000006"');
$db->query("INSERT INTO `tblSongbookEntries` (`SongbookAbbr`, `SongId`, `IsHome`) VALUES ('CP', 'Misc-000006', 1)");
songRelocateRespell($db, 'Misc-000006', 'Misc');
chk('a home row for another book is left alone', $home() === ['CP'], $home());
$db->query("UPDATE `tblSongbookEntries` SET `SongbookAbbr` = 'MISC' WHERE `SongId` = 'Misc-000006'");
songRelocateRespell($db, 'Misc-000006', 'Misc');
chk('a home row for this book gets its spelling', $home() === ['Misc'], $home());
$db->query("DELETE FROM `tblSongbookEntries` WHERE `SongId` = 'Misc-000006'");

echo "An install without the optional tables\n";
$db->query('DROP TABLE `tblIaImportCandidates`');
$db->query("UPDATE `tblSongs` SET `SongbookAbbr` = 'MISC' WHERE `SongId` = 'MISC-000005'");
chk('still pending', $pending());
$out = $run();
chk('it skips the missing table and does the rest', !str_contains($out, 'ERROR') && str_contains($out, 'Rows changed in all: 1') && !$pending(), $out);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
