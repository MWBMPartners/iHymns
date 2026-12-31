<?php

declare(strict_types=1);

/**
 * iHymns — removing the empty copies of sections an old merge left (#2506, D-224)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: made-up songs are damaged in the way the old merge damaged them, and in
 * ways that look similar. Only an empty section that exactly repeats one with
 * words, in the same place, may go.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-empty-section-cleanup.php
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
define('IHYMNS_DATA_SHARE_DIR', sys_get_temp_dir() . '/ihymns-empty-sections-' . getmypid());
mkdir(IHYMNS_DATA_SHARE_DIR, 0700);
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2506_empty_' . getmypid()); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$admin->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static function () use ($admin): void {
    $admin->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
});

require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/activity_log.php';
require_once $web . '/includes/empty_section_cleanup.php';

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

$db->query("INSERT INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('ZZ', 'Made up')");

/* A made-up song; its sections are added one at a time. */
$song = static function (string $id) use ($db): int {
    $db->query("INSERT INTO `tblSongs` (`SongId`, `Number`, `Title`, `SongbookAbbr`, `ArrangementJson`) VALUES ('{$id}', 1, 'Made up {$id}', 'ZZ', '[0,0]')");
    $db->query("INSERT INTO `tblLyrics` (`SongId`, `Source`, `IsPrimary`) VALUES ('{$id}', 'ihymns', 1)");
    return (int)$db->insert_id;
};
$section = static function (string $id, int $sort, array $lines = [], array $extra = [], string $type = 'verse', int $number = 1) use ($db): int {
    $row = ['SongId' => $id, 'Type' => $type, 'Number' => $number, 'SortOrder' => $sort] + $extra;
    $stmt = $db->prepare('INSERT INTO `tblSongComponents` (`' . implode('`, `', array_keys($row)) . '`) VALUES ('
        . implode(',', array_fill(0, count($row), '?')) . ')');
    $stmt->execute(array_values($row));
    $cid = (int)$db->insert_id;
    foreach (array_values($lines) as $i => $text) {
        $stmt = $db->prepare('INSERT INTO `tblLyricLines` (`LyricsId`, `ComponentId`, `SortOrder`, `LineText`)
            SELECT `Id`, ?, ?, ? FROM `tblLyrics` WHERE `SongId` = ?');
        $order = $sort * 100 + $i;
        $stmt->execute([$cid, $order, $text, $id]);
    }
    return $cid;
};
$exists = static fn(int $cid): bool => $db->query("SELECT 1 FROM `tblSongComponents` WHERE `Id` = {$cid}")->num_rows === 1;
$count  = static fn(string $table): int => (int)$db->query("SELECT COUNT(*) FROM `{$table}`")->fetch_row()[0];
$words  = ['Made up first line', 'Made up second line'];

/* A fresh install has no old text column: an exact empty copy goes. */
$song('ZZ-1');
$kept  = $section('ZZ-1', 0, $words);
$gone  = $section('ZZ-1', 0);
$scan = emptySectionScan($db);
chk('without the old text columns the empty copy is found', array_column($scan['remove'], 'componentId') === [$gone], json_encode($scan));

/* An older install keeps the old text on the section. */
$db->query('ALTER TABLE `tblSongComponents` ADD `LinesJson` JSON NULL, ADD `ChordsJson` JSON NULL, ADD `NotesJson` JSON NULL, ADD `LanguagesJson` JSON NULL');
$json = json_encode($words);

$song('ZZ-2');
$section('ZZ-2', 0, $words);
$gone2 = $section('ZZ-2', 0, [], ['LinesJson' => $json, 'NotesJson' => '[null,null]']);

$song('ZZ-3');
$section('ZZ-3', 0, $words);
$keepText = $section('ZZ-3', 0, [], ['LinesJson' => json_encode(['Different words'])]);
$keepNote = $section('ZZ-3', 0, [], ['LinesJson' => $json, 'NotesJson' => json_encode(['Only note'])]);
$keepLabel = $section('ZZ-3', 0, [], ['Label' => 'Kyrie']);
$keepPlace = $section('ZZ-3', 1);
$keepType  = $section('ZZ-3', 0, [], [], 'chorus');
$keepNo    = $section('ZZ-3', 0, [], [], 'verse', 2);
$keepSlide = $section('ZZ-3', 0);
$db->query("INSERT INTO `tblSongPresentationCues` (`SongId`, `SortOrder`, `ComponentId`, `TriggerSeconds`) VALUES ('ZZ-3', 0, {$keepSlide}, 1)");

$song('ZZ-4');
$alone = $section('ZZ-4', 0);
$twin  = $section('ZZ-4', 0);
$song('ZZ-5');
$blank = $section('ZZ-5', 0, ['', ' ']);
$blankEmpty = $section('ZZ-5', 0);

$before = $count('tblSongComponents');
$lines  = $count('tblLyricLines');
$scan   = emptySectionScan($db);
chk('the dry run lists only the exact empty copies', array_column($scan['remove'], 'componentId') === [$gone, $gone2], json_encode(array_column($scan['remove'], 'componentId')));
chk('it counts the songs', $scan['songs'] === 2);
chk('look-alikes holding something of their own are reported as kept',
    array_column($scan['kept'], 'componentId') === [$keepText, $keepNote, $keepLabel, $keepSlide], json_encode($scan['kept']));
chk('the dry run changes nothing', $count('tblSongComponents') === $before);

$threw = false;
try { emptySectionRemove($db, emptySectionFingerprint([$gone])); } catch (\RuntimeException $e) { $threw = true; }
chk('a list that no longer matches what was shown removes nothing', $threw && $count('tblSongComponents') === $before);

$done = emptySectionRemove($db, $scan['fingerprint']);
chk('the two empty copies are removed', $done === ['songs' => 2, 'sections' => 2] && !$exists($gone) && !$exists($gone2), json_encode($done));
chk('nothing else is', $count('tblSongComponents') === $before - 2 && $exists($kept) && $exists($alone) && $exists($twin)
    && $exists($blank) && $exists($blankEmpty) && $exists($keepPlace) && $exists($keepType) && $exists($keepNo));
chk('no line of words is touched', $count('tblLyricLines') === $lines);
chk('the running order is untouched', $db->query("SELECT `ArrangementJson` FROM `tblSongs` WHERE `SongId` = 'ZZ-1'")->fetch_row()[0] === '[0, 0]'
    || $db->query("SELECT `ArrangementJson` FROM `tblSongs` WHERE `SongId` = 'ZZ-1'")->fetch_row()[0] === '[0,0]');
$log = $db->query("SELECT `EntityId`, `Details` FROM `tblActivityLog` WHERE `Action` = 'setup.empty_sections.remove' ORDER BY `EntityId`")->fetch_all(MYSQLI_ASSOC);
chk('each song changed has its own log line naming the section', array_column($log, 'EntityId') === ['ZZ-1', 'ZZ-2']
    && str_contains($log[0]['Details'], (string)$gone), json_encode($log));

$again = emptySectionScan($db);
chk('a second run finds nothing', $again['remove'] === [] && emptySectionRemove($db, $again['fingerprint']) === ['songs' => 0, 'sections' => 0]);

/* The card: it draws what would go, and it removes nothing when the backup cannot be made. */
require_once $web . '/manage/includes/empty-sections-card.php';
$song('ZZ-6');
$section('ZZ-6', 0, $words);
$later = $section('ZZ-6', 0);
ob_start();
emptySectionsCardRender($db, 'form-code', null);
$html = (string)ob_get_clean();
chk('the card counts and lists, with a button to back up and remove',
    str_contains($html, '<strong>1</strong> song(s)') && str_contains($html, 'ZZ-6') && str_contains($html, 'value="remove-empty-sections"') && $exists($later));
$answer = emptySectionsCardAction($db, emptySectionScan($db)['fingerprint'], IHYMNS_DATA_SHARE_DIR . '/no-backup-script');
chk('without a backup nothing is removed', !$answer['ok'] && str_contains($answer['message'], 'backup') && $exists($later), $answer['message']);

/* With the real backup script, run from a copy so its files land in a temporary folder. */
$copy = IHYMNS_DATA_SHARE_DIR . '/site';
mkdir($copy . '/.sql/lib', 0700, true);
mkdir($copy . '/.auth', 0700);
file_put_contents($copy . '/.auth/db_credentials.php', "<?php\n");
copy($repo . '/appWeb/.sql/backup.php', $copy . '/.sql/backup.php');
foreach (glob($repo . '/appWeb/.sql/lib/*.php') as $lib) { copy($lib, $copy . '/.sql/lib/' . basename($lib)); }
$answer = emptySectionsCardAction($db, emptySectionScan($db)['fingerprint'], $copy . '/.sql');
$made = glob($copy . '/data_share/backups/ihymns-backup-*') ?: [];
chk('a backup is made, then the listed section goes', $answer['ok'] && count($made) === 1 && !$exists($later)
    && str_contains($answer['message'], basename($made[0] ?? '?')), $answer['message']);
exec('rm -rf ' . escapeshellarg(IHYMNS_DATA_SHARE_DIR));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
