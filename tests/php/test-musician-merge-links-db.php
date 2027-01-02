<?php

declare(strict_types=1);

/**
 * iHymns — a musician merge loses no link (#2599)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: two made-up musicians are given a row in every table that points at a
 * musician, then merged. Every row must now point at the one that was kept. Where
 * both had a row that cannot both be kept, the kept one's stays and the other is
 * listed in the merge report.
 *
 * DETAILED: the tables come from the foreign keys of the database built from
 * schema.sql, so a new table that points at a musician and is not filled here
 * FAILS.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-musician-merge-links-db.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$dsn  = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']); define('DB_PASS', $o['pass']);
define('DB_NAME', 'ihymns_t2599_merge_' . getmypid()); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/musician_helpers.php';

$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$admin->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static function () use ($admin): void {
    $admin->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
});

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$db = getDbMysqli();
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$one = static fn(string $sql): int => (int)($db->query($sql)->fetch_row()[0] ?? 0);
$add = static function (string $sql) use ($db): int { $db->query($sql); return (int)$db->insert_id; };
$musician = static fn(string $n): int => $add("INSERT INTO `tblMusicians` (`Name`, `Slug`) VALUES ('{$n}', REPLACE('{$n}', ' ', '-'))");

$book  = $add("INSERT INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('ZZ', 'Made up')");
$book2 = $add("INSERT INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('YY', 'Made up two')");
$tune  = $add("INSERT INTO `tblTunes` (`Name`, `Slug`) VALUES ('Made tune', 'made-tune')");
$type  = $add("INSERT INTO `tblExternalLinkTypes` (`Slug`, `Name`) VALUES ('made-up', 'Made up')");

$src   = $musician('Jo Source');
$tgt   = $musician('Joe Target');
$third = $musician('Third Person');

/* One row of every kind on the source. */
$pub  = $add("INSERT INTO `tblPublishers` (`Name`, `Slug`, `MusicianId`) VALUES ('Jo Press', 'jo-press', {$src})");
$tc   = $add("INSERT INTO `tblTuneCredits` (`TuneId`, `Role`, `Name`, `MusicianId`) VALUES ({$tune}, 'composer', 'Jo Source', {$src})");
$comp = $add("INSERT INTO `tblSongbookCompilers` (`SongbookId`, `MusicianId`, `Note`) VALUES ({$book}, {$src}, 'only source')");
$add("INSERT INTO `tblSongbookCompilers` (`SongbookId`, `MusicianId`, `Note`) VALUES ({$book2}, {$src}, 'source wording')");
$add("INSERT INTO `tblSongbookCompilers` (`SongbookId`, `MusicianId`, `Note`) VALUES ({$book2}, {$tgt}, 'target wording')");
$add("INSERT INTO `tblMusicianLinks` (`MusicianId`, `LinkType`, `Url`) VALUES ({$src}, 'web', 'https://example.test/old')");
$add("INSERT INTO `tblMusicianIPI` (`MusicianId`, `IPINumber`) VALUES ({$src}, '111')");
$link = $add("INSERT INTO `tblMusicianExternalLinks` (`MusicianId`, `LinkTypeId`, `Url`) VALUES ({$src}, {$type}, 'https://example.test/kept')");
$unticked = $add("INSERT INTO `tblMusicianExternalLinks` (`MusicianId`, `LinkTypeId`, `Url`) VALUES ({$src}, {$type}, 'https://example.test/unticked')");
$ipiMove  = $add("INSERT INTO `tblMusicianIdentifiers` (`MusicianId`, `IdentifierType`, `IdentifierValue`) VALUES ({$src}, 'ipi', '222')");
$ipiBoth  = $add("INSERT INTO `tblMusicianIdentifiers` (`MusicianId`, `IdentifierType`, `IdentifierValue`, `Notes`) VALUES ({$src}, 'ipi', '333', 'source note')");
$add("INSERT INTO `tblMusicianIdentifiers` (`MusicianId`, `IdentifierType`, `IdentifierValue`) VALUES ({$tgt}, 'ipi', '333')");
$alias = $add("INSERT INTO `tblMusicianAliases` (`MusicianId`, `Name`) VALUES ({$src}, 'Joey')");
/* Same name in another case: the database counts these as one. */
$add("INSERT INTO `tblMusicianAliases` (`MusicianId`, `Name`, `Note`) VALUES ({$src}, 'jojo', 'source spelling')");
$add("INSERT INTO `tblMusicianAliases` (`MusicianId`, `Name`) VALUES ({$tgt}, 'JoJo')");
$rel = $add("INSERT INTO `tblMusicianRelations` (`SubjectMusicianId`, `ObjectMusicianId`) VALUES ({$third}, {$src})");
$add("INSERT INTO `tblMusicianRelations` (`SubjectMusicianId`, `ObjectMusicianId`, `Note`) VALUES ({$src}, {$tgt}, 'between the two')");
$add("INSERT INTO `tblMusicianDuplicatesDismissed` (`MusicianIdA`, `MusicianIdB`, `Reason`) VALUES (" . min($src, $third) . ', ' . max($src, $third) . ", 'not the same')");
$song = 'ZZ-1';
$db->query("INSERT INTO `tblSongs` (`SongId`, `Number`, `Title`, `SongbookAbbr`) VALUES ('ZZ-1', 1, 'Made', 'ZZ')");
$lyr  = $add("INSERT INTO `tblLyrics` (`SongId`) VALUES ('ZZ-1')");
$part = $add("INSERT INTO `tblVocalParts` (`LyricsId`, `PartKind`, `SingerName`, `MusicianId`) VALUES ({$lyr}, 'lead', 'Jo Source', {$src})");

/* Every column that points at a musician has a row on the source. */
$fks = $db->query("SELECT `TABLE_NAME` t, `COLUMN_NAME` c FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
    WHERE `TABLE_SCHEMA` = DATABASE() AND LOWER(`REFERENCED_TABLE_NAME`) = 'tblmusicians'")->fetch_all(MYSQLI_ASSOC);
chk('the database has foreign keys to check', count($fks) >= 11);
$filled = [];
foreach ($fks as $f) { $filled[$f['t']] = ($filled[$f['t']] ?? 0) + $one("SELECT COUNT(*) FROM `{$f['t']}` WHERE `{$f['c']}` = {$src}"); }
foreach ($filled as $t => $n) { chk("{$t} is filled by this test", $n > 0); }

try {
    $report = musicianMergeExecute($db, $src, $tgt, ['keepLinkIds' => [$link], 'keepIpiIds' => [$ipiMove, $ipiBoth]]);
} catch (\Throwable $e) {
    chk('the merge runs', false, $e->getMessage());
    echo "\n  {$pass} passed, {$fail} failed\n";
    exit(1);
}

$at = static fn(string $t, int $id, string $c = 'MusicianId'): int => $one("SELECT `{$c}` FROM `{$t}` WHERE `Id` = {$id}");
chk('the publisher link moved', $at('tblPublishers', $pub) === $tgt);
chk('the tune credit link moved', $at('tblTuneCredits', $tc) === $tgt);
chk('the songbook compiler moved', $at('tblSongbookCompilers', $comp) === $tgt);
chk('the kept book keeps the kept record\'s compiler row', $one("SELECT COUNT(*) FROM `tblSongbookCompilers` WHERE `SongbookId` = {$book2} AND `Note` = 'target wording'") === 1);
chk('the older link table moved', $one("SELECT COUNT(*) FROM `tblMusicianLinks` WHERE `MusicianId` = {$tgt}") === 1);
chk('the older IPI table moved', $one("SELECT COUNT(*) FROM `tblMusicianIPI` WHERE `MusicianId` = {$tgt}") === 1);
chk('the ticked link moved', $at('tblMusicianExternalLinks', $link) === $tgt);
chk('the unticked link is removed, as chosen', $one("SELECT COUNT(*) FROM `tblMusicianExternalLinks` WHERE `Id` = {$unticked}") === 0);
chk('the identifier moved', $at('tblMusicianIdentifiers', $ipiMove) === $tgt);
chk('an identifier both have stays once', $one("SELECT COUNT(*) FROM `tblMusicianIdentifiers` WHERE `IdentifierValue` = '333'") === 1);
chk('the alias moved', $at('tblMusicianAliases', $alias) === $tgt);
chk('the relation moved', $at('tblMusicianRelations', $rel, 'ObjectMusicianId') === $tgt);
chk('nobody is a member of themselves', $one('SELECT COUNT(*) FROM `tblMusicianRelations` WHERE `SubjectMusicianId` = `ObjectMusicianId`') === 0);
chk('a "not the same person" answer moved', $one('SELECT COUNT(*) FROM `tblMusicianDuplicatesDismissed` WHERE `MusicianIdA` = ' . min($tgt, $third) . ' AND `MusicianIdB` = ' . max($tgt, $third) . " AND `Reason` = 'not the same'") === 1);
chk('the sung part moved', $at('tblVocalParts', $part) === $tgt);
chk('counts are still reported', $report['linksKept'] === 1 && $report['linksDropped'] === 1 && $report['ipiKept'] === 1 && $report['ipiDropped'] === 1 && $report['aliasesMoved'] === 1 && $report['relationsMoved'] === 1, json_encode($report));

/* Everything that was not moved can be read back from the report. */
$gone = json_encode($report['removedRows'] ?? []);
foreach (['source wording', 'source note', 'source spelling', 'between the two', 'unticked'] as $words) {
    chk("the report lists the removed row: {$words}", str_contains($gone, $words));
}
chk('the report holds the removed musician', ($report['removedRecord']['Name'] ?? '') === 'Jo Source');

echo "\n  {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
