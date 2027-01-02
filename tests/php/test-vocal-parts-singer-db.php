<?php

declare(strict_types=1);

/**
 * iHymns — a sung part takes a role, a musician, or both (#2597, D-253, D-255)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: on a real database, this saves each of the three cases, checks that an
 * empty one is refused, that naming a singer never changes other lines, that a
 * musician merge, delete or rename never loses the singer, and that a typed
 * name joins Musicians when asked to.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-vocal-parts-singer-db.php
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
define('DB_NAME', 'ihymns_t2597_singer_' . getmypid()); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/line_enrichment.php';
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/vocal_parts.php';
require_once $web . '/includes/lyric_rounds.php';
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
function refused(callable $fn): string
{
    try { $fn(); } catch (\InvalidArgumentException $e) { return $e->getMessage(); }
    return '';
}

$db = getDbMysqli();
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$db->query("INSERT INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('ZZ', 'Made up')");

$songs = 0;
$newSong = static function () use ($db, &$songs): array {
    $songs++;
    $id = "ZZ-{$songs}";
    $db->query("INSERT INTO `tblSongs` (`SongId`, `Number`, `Title`, `SongbookAbbr`) VALUES ('{$id}', {$songs}, 'Made up {$songs}', 'ZZ')");
    $db->query("INSERT INTO `tblLyrics` (`SongId`, `Source`, `IsPrimary`) VALUES ('{$id}', 'ihymns', 1)");
    lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => ['One made up line', 'Two made up line']]]);
    $lines = array_map(
        static fn(array $r): int => (int)$r[0],
        $db->query("SELECT l.`Id` FROM `tblLyricLines` l JOIN `tblLyrics` y ON y.`Id` = l.`LyricsId` WHERE y.`SongId` = '{$id}' ORDER BY l.`SortOrder`")->fetch_all()
    );
    return [$id, $lines];
};
$musician = static function (string $name) use ($db): int {
    return registerMusicianByName($db, $name);
};
$row = static fn(int $partId): array => $db->query("SELECT * FROM `tblVocalParts` WHERE `Id` = {$partId}")->fetch_assoc();
$count = static fn(string $t): int => (int)$db->query("SELECT COUNT(*) FROM `{$t}`")->fetch_row()[0];

/* 1 - the three cases, and neither */
[$s, $l] = $newSong();
$anna = $musician('Anna Smith');
$role = vocalPartsUpsert($db, $s, ['kind' => 'female']);
chk('role only is stored with no person', $role['kind'] === 'female' && $role['musicianId'] === null && $role['singerName'] === null);
chk('role only reads as the role', $role['displayLabel'] === 'Women' && $role['roleLabel'] === 'Women' && $role['personName'] === '', json_encode($role));
$mus = vocalPartsUpsert($db, $s, ['musicianId' => $anna]);
chk('musician only is a named-singer part', $mus['kind'] === 'named-singer' && $mus['musicianId'] === $anna);
chk('the linked name is copied onto the part', $row($mus['id'])['SingerName'] === 'Anna Smith');
chk('musician only reads as the name', $mus['displayLabel'] === 'Anna Smith' && $mus['roleLabel'] === '' && $mus['personName'] === 'Anna Smith', json_encode($mus));
$both = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $anna]);
chk('both are stored', $both['kind'] === 'lead' && $both['musicianId'] === $anna && $both['id'] !== $mus['id']);
chk('both read as "Lead: Anna Smith"', $both['displayLabel'] === 'Lead: Anna Smith' && $both['roleLabel'] === 'Lead', $both['displayLabel']);
$typed = vocalPartsUpsert($db, $s, ['singerName' => 'Ben Jones', 'kind' => null]);
chk('a typed name with no role is a named-singer part', $typed['kind'] === 'named-singer' && $typed['musicianId'] === null && $typed['displayLabel'] === 'Ben Jones');
$msg = 'Choose a role, a musician, or both.';
chk('neither is refused', refused(static fn() => vocalPartsUpsert($db, $s, [])) === $msg);
chk('named-singer with no person is refused', refused(static fn() => vocalPartsUpsert($db, $s, ['kind' => 'named-singer'])) === $msg);
chk('an unknown role is still refused', refused(static fn() => vocalPartsUpsert($db, $s, ['kind' => 'nope', 'singerName' => 'X'])) !== '');

$kept = vocalPartsUpsert($db, $s, ['id' => $role['id'], 'label' => 'Ladies of the choir']);
$hit = vocalPartsUpsert($db, $s, ['kind' => 'female', 'label' => 'Ladies of the choir']);
chk('choosing an existing part again keeps its details', $hit['id'] === $kept['id'] && $hit['label'] === 'Ladies of the choir');
vocalPartsUpsert($db, $s, ['id' => $role['id'], 'label' => null]);

/* 2 - add and remove each half on an edit */
$e = vocalPartsUpsert($db, $s, ['id' => $role['id'], 'musicianId' => $anna]);
chk('a musician can be added to a role later', $e['kind'] === 'female' && $e['displayLabel'] === 'Women: Anna Smith', $e['displayLabel']);
$e = vocalPartsUpsert($db, $s, ['id' => $role['id'], 'musicianId' => null, 'singerName' => null]);
chk('the musician can be removed, keeping the role', $e['kind'] === 'female' && $e['musicianId'] === null && $e['singerName'] === null);
$e = vocalPartsUpsert($db, $s, ['id' => $both['id'], 'label' => 'Worship leader']);
chk('its own wording replaces the role word', $e['displayLabel'] === 'Worship leader: Anna Smith', $e['displayLabel']);
$e = vocalPartsUpsert($db, $s, ['id' => $both['id'], 'label' => 'anna smith']);
chk('a label equal to the name never shows the name twice', $e['displayLabel'] === 'Anna Smith', $e['displayLabel']);
$e = vocalPartsUpsert($db, $s, ['id' => $both['id'], 'singerName' => 'Carol Brown']);
chk('a different typed name removes the old link', $e['musicianId'] === null && $e['singerName'] === 'Carol Brown');
$dana = $musician('Dana Role');
$e = vocalPartsUpsert($db, $s, ['id' => $both['id'], 'musicianId' => $dana]);
$e = vocalPartsUpsert($db, $s, ['id' => $both['id'], 'kind' => null]);
chk('the role can be removed, keeping the person', $e['kind'] === 'named-singer' && $e['musicianId'] === $dana && $e['label'] === null, json_encode($e));
chk('removing both is refused', refused(static fn() => vocalPartsUpsert($db, $s, ['id' => $typed['id'], 'singerName' => null])) === $msg);
chk('removing the role of a role-only part is refused', refused(static fn() => vocalPartsUpsert($db, $s, ['id' => $role['id'], 'kind' => null])) === $msg);
chk('an edit that makes two parts identical is refused', refused(static fn() => vocalPartsUpsert($db, $s, ['id' => $typed['id'], 'musicianId' => $anna])) !== '', 'musician-only Anna already exists twice');

/* 3 - naming a singer never changes other lines */
[$s, $l] = $newSong();
$lead = vocalPartsUpsert($db, $s, ['kind' => 'lead']);
vocalPartsAssignLines($db, $s, [$l[0]], [$lead['id']]);
$leadAnna = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $anna]);
vocalPartsAssignLines($db, $s, [$l[1]], [$leadAnna['id']]);
chk('plain Lead and Lead + Anna are two parts', $leadAnna['id'] !== $lead['id']);
chk('line 1 still says plain Lead', vocalPartsForSong($db, $s)['lineAssignments'][$l[0]][0]['partId'] === $lead['id'] && $row($lead['id'])['MusicianId'] === null);
$again = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $anna]);
chk('the same again makes no third part', $again['id'] === $leadAnna['id'] && count(vocalPartsForSong($db, $s)['parts']) === 2);
chk('a typed name that matches the linked one reuses it', vocalPartsUpsert($db, $s, ['kind' => 'lead', 'singerName' => 'Anna Smith'])['id'] === $leadAnna['id']);
chk('an import with no person matches only the part with no person', vocalPartsFindOrCreate($db, (int)$row($lead['id'])['LyricsId'], 'lead') === $lead['id']);
[$s2] = $newSong();
$only = vocalPartsUpsert($db, $s2, ['kind' => 'lead', 'musicianId' => $anna]);
$imported = vocalPartsFindOrCreate($db, (int)$row($only['id'])['LyricsId'], 'lead');
chk('an import never reuses a part that names somebody', $imported !== $only['id']);
$named = vocalPartsFindOrCreate($db, (int)$row($only['id'])['LyricsId'], 'named-singer', singerName: 'Dee');
chk('two different typed names stay two parts on import', vocalPartsFindOrCreate($db, (int)$row($only['id'])['LyricsId'], 'named-singer', singerName: 'Eve') !== $named);

/* 4 - a typed name joins Musicians when registered (D-255) */
[$s, $l] = $newSong();
$p = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'singerName' => 'Fay Newname']);
vocalPartsAssignLines($db, $s, [$l[0]], [$p['id']]);
$before = $count('tblMusicians');
chk('assigning a typed name creates nothing in Musicians', $db->query("SELECT COUNT(*) FROM `tblMusicians` WHERE `Name` = 'Fay Newname'")->fetch_row()[0] === '0');
$r = vocalPartsRegisterSinger($db, $s, $p['id']);
chk('registering adds the musician and links the part', $count('tblMusicians') === $before + 1 && (int)$row($p['id'])['MusicianId'] === $r['musicianId'] && $r['musicianId'] > 0);
vocalPartsRegisterSinger($db, $s, $p['id']);
chk('registering twice adds nothing more', $count('tblMusicians') === $before + 1);
$q = vocalPartsUpsert($db, $s, ['kind' => 'choir', 'singerName' => 'anna smith']);
$r = vocalPartsRegisterSinger($db, $s, $q['id']);
chk('a name already in Musicians is linked, not added again', $r['musicianId'] === $anna && $count('tblMusicians') === $before + 1 && $row($q['id'])['SingerName'] === 'Anna Smith');
$r = vocalPartsRegisterSinger($db, $s, 999999);
chk('a part deleted before Save is skipped quietly', $r['musicianId'] === 0);

/* 5 - never lose a singer */
[$s] = $newSong();
$gus = $musician('Gus Old');
$hal = $musician('Hal Keep');
$p = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $gus]);
musicianMergeExecute($db, $gus, $hal);
chk('a merge keeps the link, on the surviving musician', (int)$row($p['id'])['MusicianId'] === $hal && $row($p['id'])['SingerName'] === 'Hal Keep');
$db->query("UPDATE `tblMusicians` SET `Name` = 'Hal Renamed' WHERE `Id` = {$hal}");
chk('a rename shows the new name', vocalPartsForSong($db, $s)['parts'][0]['displayLabel'] === 'Lead: Hal Renamed');
musicianKeepSingerNames($db, $hal);
$db->query("DELETE FROM `tblMusicians` WHERE `Id` = {$hal}");
chk('a delete keeps the name', $row($p['id'])['MusicianId'] === null && vocalPartsForSong($db, $s)['parts'][0]['displayLabel'] === 'Lead: Hal Renamed');

/* 6 - faults found by the independent check of #2597 */
$parts = static fn(string $s): array => vocalPartsForSong($db, $s)['parts'];

/* A - one comparison; a match is reused unchanged */
[$s, $l] = $newSong();
$jose = $musician('José Díaz');
$p = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $jose]);
$q = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'singerName' => 'Jose Diaz']);
chk('a name without its accents reuses the linked part', $q['id'] === $p['id'] && count($parts($s)) === 1);
chk('and leaves its name and link alone', (int)$row($p['id'])['MusicianId'] === $jose && $row($p['id'])['SingerName'] === 'José Díaz');
$z = vocalPartsUpsert($db, $s, ['singerName' => 'Zoë Brown']);
$z2 = vocalPartsUpsert($db, $s, ['singerName' => 'zoe brown']);
chk('a typed-only part is not rewritten by another spelling', $z2['id'] === $z['id'] && $row($z['id'])['SingerName'] === 'Zoë Brown');
$g = vocalPartsUpsert($db, $s, ['kind' => 'choir', 'label' => 'Ladies']);
vocalPartsUpsert($db, $s, ['kind' => 'choir', 'label' => 'ladies']);
chk('a role wording is not rewritten by another spelling', $row($g['id'])['Label'] === 'Ladies');
$e = vocalPartsUpsert($db, $s, ['id' => $p['id'], 'singerName' => 'Jose Diaz']);
chk('an edit by id treats that spelling as the same person', $e['musicianId'] === $jose && $e['singerName'] === 'José Díaz');

/* B - linked parts match on the musician's current name */
[$s] = $newSong();
$ren = $musician('Ria Before');
$p = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $ren]);
$db->query("UPDATE `tblMusicians` SET `Name` = 'Ria After' WHERE `Id` = {$ren}");
$q = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'singerName' => 'Ria After']);
chk('the new name reuses the renamed person\'s part', $q['id'] === $p['id'] && count($parts($s)) === 1);
chk('and refreshes the stored safety copy', $row($p['id'])['SingerName'] === 'Ria After');
$db->query("UPDATE `tblMusicians` SET `Name` = 'Ria Third' WHERE `Id` = {$ren}");
$old = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'singerName' => 'Ria After']);
chk('the old name does not reuse the renamed person\'s part', $old['id'] !== $p['id'] && $old['musicianId'] === null);
foreach (['manage/musicians.php', 'api.php'] as $f) {
    $src = (string)file_get_contents("$web/$f");
    chk("$f: a rename refreshes the stored singer names", preg_match_all('/UPDATE tblMusicians SET Name = \? WHERE Id = \?.{0,400}?musicianKeepSingerNames\(/s', $src) === 1);
}

/* C - only a singer on a line joins Musicians */
[$s, $l] = $newSong();
$typo = vocalPartsUpsert($db, $s, ['singerName' => 'Typpo Name']);
vocalPartsAssignLines($db, $s, [$l[0]], [$typo['id']]);
$good = vocalPartsUpsert($db, $s, ['singerName' => 'Typo Name']);
vocalPartsAssignLines($db, $s, [$l[0]], [$good['id']]);
$before = $count('tblMusicians');
$r = vocalPartsRegisterSinger($db, $s, $typo['id']);
vocalPartsRegisterSinger($db, $s, $good['id']);
chk('a corrected typo creates no musician', $r['musicianId'] === 0 && $count('tblMusicians') === $before + 1);
$spanOnly = vocalPartsUpsert($db, $s, ['singerName' => 'Span Singer']);
vocalPartsSpanUpsert($db, $s, ['lineId' => $l[1], 'partId' => $spanOnly['id'], 'start' => 0, 'end' => 3]);
chk('a singer on part of a line counts as being on a line', vocalPartsRegisterSinger($db, $s, $spanOnly['id'])['linked']);

/* E - repeated spaces and aliases */
[$s, $l] = $newSong();
$fan = $musician('Fanny Crosby');
$before = $count('tblMusicians');
$p = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'singerName' => "  Fanny \u{00A0} Crosby\u{00A0}"]);
chk('repeated spaces are collapsed before storing', $row($p['id'])['SingerName'] === 'Fanny Crosby', json_encode($row($p['id'])['SingerName']));
chk('and before matching', vocalPartsUpsert($db, $s, ['kind' => 'lead', 'singerName' => 'Fanny  Crosby'])['id'] === $p['id']);
chk('and link to the existing musician', vocalPartsRegisterSinger($db, $s, $p['id'])['musicianId'] === $fan && $count('tblMusicians') === $before);
$db->query("INSERT INTO `tblMusicianAliases` (`MusicianId`, `Name`) VALUES ({$fan}, 'Frances van Alstyne')");
chk('an alias reuses the linked part', vocalPartsUpsert($db, $s, ['kind' => 'lead', 'singerName' => 'Frances  van Alstyne'])['id'] === $p['id']);
$q = vocalPartsUpsert($db, $s, ['kind' => 'choir', 'singerName' => 'Frances van Alstyne']);
vocalPartsAssignLines($db, $s, [$l[0]], [$q['id']]);
chk('an alias links that musician, not a second one', vocalPartsRegisterSinger($db, $s, $q['id'])['musicianId'] === $fan && $count('tblMusicians') === $before);
$two = $musician('Other Person');
$db->query("INSERT INTO `tblMusicianAliases` (`MusicianId`, `Name`) VALUES ({$fan}, 'Shared Alias'), ({$two}, 'Shared Alias')");
$before = $count('tblMusicians');
$a = vocalPartsUpsert($db, $s, ['kind' => 'duet', 'singerName' => 'Shared Alias']);
vocalPartsAssignLines($db, $s, [$l[1]], [$a['id']]);
chk('an alias two musicians share links neither and adds nobody', !vocalPartsRegisterSinger($db, $s, $a['id'])['linked'] && $count('tblMusicians') === $before);

/* 7 - smaller points (#2606) */
/* a merge combines the two identical parts it would otherwise leave */
[$s, $l] = $newSong();
$ann = $musician('Merge Source');
$bea = $musician('Merge Target');
$pa = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $ann]);
$pb = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $bea]);
vocalPartsAssignLines($db, $s, [$l[0]], [$pa['id']]);
vocalPartsAssignLines($db, $s, [$l[1]], [$pb['id']]);
vocalPartsSpanUpsert($db, $s, ['lineId' => $l[1], 'partId' => $pa['id'], 'start' => 0, 'end' => 3]);
lyricRoundUpsert($db, $s, ['startLineId' => $l[0], 'endLineId' => $l[1], 'voices' => [['number' => 1, 'partId' => $pa['id']], ['number' => 2, 'partId' => $pb['id'], 'entryLines' => 1]]]);
musicianMergeExecute($db, $ann, $bea);
$after = vocalPartsForSong($db, $s);
chk('a merge leaves one part, not two identical ones', count($after['parts']) === 1 && $after['parts'][0]['id'] === $pb['id'], json_encode(array_column($after['parts'], 'id')));
chk('and that part is still on both lines', ($after['lineAssignments'][$l[0]][0]['partId'] ?? 0) === $pb['id'] && ($after['lineAssignments'][$l[1]][0]['partId'] ?? 0) === $pb['id']);
chk('and keeps the part of a line', (int)$db->query("SELECT COUNT(*) FROM `tblLyricLineVocalSpans` WHERE `VocalPartId` = {$pb['id']}")->fetch_row()[0] === 1);
chk('and both round voices', (int)$db->query("SELECT COUNT(*) FROM `tblLyricRoundVoices` WHERE `VocalPartId` = {$pb['id']}")->fetch_row()[0] === 2);
/* kept apart when combining would lose something: the same line sung and echoed */
[$s, $l] = $newSong();
$cy = $musician('Echo Source');
$di = $musician('Echo Target');
$pa = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $cy]);
$pb = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $di]);
vocalPartsAssignLines($db, $s, [$l[0]], [$pa['id']]);
vocalPartsAssignLines($db, $s, [$l[0]], [$pb['id']], 'add', true);
musicianMergeExecute($db, $cy, $di);
chk('parts that sing and echo the same line stay two', count($parts($s)) === 2);
/* kept apart when the wording differs */
[$s] = $newSong();
$ed = $musician('Word Source');
$fi = $musician('Word Target');
vocalPartsUpsert($db, $s, ['musicianId' => $ed, 'label' => 'Narrator']);
vocalPartsUpsert($db, $s, ['musicianId' => $fi]);
musicianMergeExecute($db, $ed, $fi);
chk('parts with different wording stay two', count($parts($s)) === 2);

/* nothing the removed part held is lost, and the report says what went */
[$s, $l] = $newSong();
$gi = $musician('Keep Source');
$ha = $musician('Keep Target');
$pa = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $gi, 'gender' => 'female']);
$pb = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $ha]);
$db->query("UPDATE `tblVocalParts` SET `MetaJson` = '{\"from\": \"part\"}' WHERE `Id` = {$pa['id']}");
vocalPartsAssignLines($db, $s, [$l[0]], [$pa['id']]);
vocalPartsAssignLines($db, $s, [$l[0]], [$pb['id']], 'add');
vocalPartsSpanUpsert($db, $s, ['lineId' => $l[1], 'partId' => $pa['id'], 'start' => 0, 'end' => 3]);
vocalPartsSpanUpsert($db, $s, ['lineId' => $l[1], 'partId' => $pb['id'], 'start' => 0, 'end' => 3]);
$db->query("UPDATE `tblLyricLineVocalSpans` SET `MetaJson` = '{\"from\": \"span\"}' WHERE `VocalPartId` = {$pa['id']}");
$report = musicianMergeExecute($db, $gi, $ha);
$kept = $row($pb['id']);
chk('the kept part takes the gender it did not have', $kept['Gender'] === 'female', (string)$kept['Gender']);
chk('and the extra import details', str_contains((string)$kept['MetaJson'], 'part'), (string)$kept['MetaJson']);
chk('and keeps its own source', $kept['Source'] === 'ihymns');
$meta = (string)$db->query("SELECT `MetaJson` FROM `tblLyricLineVocalSpans` WHERE `VocalPartId` = {$pb['id']}")->fetch_row()[0];
chk('a duplicate part-line hands over its details', str_contains($meta, 'span'), $meta);
chk('the report counts the combined part', ($report['partsCombined'] ?? null) === 1);
$gone = $report['removedRows'];
chk('and lists the removed part', ($gone['tblVocalParts'][0]['Id'] ?? 0) == $pa['id'], json_encode(array_keys($gone)));
chk('and the removed line row and part-line row', count($gone['tblLyricLineVocalParts'] ?? []) === 1 && count($gone['tblLyricLineVocalSpans'] ?? []) === 1);

/* both parts are locked, so neither can be deleted half way through */
[$s] = $newSong();
$io = $musician('Lock Source');
$ju = $musician('Lock Target');
vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $io]);
$pb = vocalPartsUpsert($db, $s, ['kind' => 'lead', 'musicianId' => $ju]);
$dropId = (int)$db->query("SELECT `Id` FROM `tblVocalParts` WHERE `MusicianId` = {$io}")->fetch_row()[0];
$db->query("UPDATE `tblVocalParts` SET `MusicianId` = {$ju}, `SingerName` = 'Lock Target' WHERE `Id` = {$dropId}");
$other = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT);
$other->query('SET SESSION innodb_lock_wait_timeout = 1');
$db->begin_transaction();
vocalPartsCombineAfterMerge($db, [$dropId], $ju, 'Lock Target');
try { $other->query("DELETE FROM `tblVocalParts` WHERE `Id` = {$pb['id']}"); $held = false; } catch (\mysqli_sql_exception $e) { $held = $e->getCode() === 1205; }
$db->rollback();
$other->close();
chk('the kept part cannot be deleted while it is being combined', $held);

/* a singer used only as a round voice joins Musicians */
[$s, $l] = $newSong();
$rv = vocalPartsUpsert($db, $s, ['singerName' => 'Round Only']);
lyricRoundUpsert($db, $s, ['startLineId' => $l[0], 'endLineId' => $l[1], 'voices' => [['number' => 1, 'partId' => $rv['id']]]]);
chk('a singer who is only a round voice is added', vocalPartsRegisterSinger($db, $s, $rv['id'])['linked']);

/* a shared other name is said to be shared */
[$s] = $newSong();
vocalPartsUpsert($db, $s, ['kind' => 'duet', 'singerName' => 'Shared Alias']);
vocalPartsUpsert($db, $s, ['singerName' => 'Nobody Yet']);
$byName = array_column($parts($s), null, 'personName');
chk('a name two musicians share is marked', ($byName['Shared Alias']['nameShared'] ?? false) === true);
chk('any other name is not', !isset($byName['Nobody Yet']['nameShared']));

/* a list where one value belongs is refused, with no warning */
[$s, $l] = $newSong();
$ok = vocalPartsUpsert($db, $s, ['kind' => 'lead']);
$warnings = 0;
set_error_handler(static function () use (&$warnings): bool { $warnings++; return true; });
$bad = [
    'part name'    => static fn() => vocalPartsUpsert($db, $s, ['singerName' => ['a']]),
    'part wording' => static fn() => vocalPartsUpsert($db, $s, ['kind' => 'lead', 'label' => ['a']]),
    'part role'    => static fn() => vocalPartsUpsert($db, $s, ['kind' => ['a']]),
    'part gender'  => static fn() => vocalPartsUpsert($db, $s, ['kind' => 'lead', 'gender' => ['a']]),
    'line id'      => static fn() => vocalPartsAssignLines($db, $s, [[$l[0]]], [$ok['id']]),
    'part id'      => static fn() => vocalPartsAssignLines($db, $s, [$l[0]], [[$ok['id']]]),
    'span start'   => static fn() => vocalPartsSpanUpsert($db, $s, ['lineId' => $l[0], 'partId' => $ok['id'], 'start' => [0], 'end' => 3]),
    'round wording' => static fn() => lyricRoundUpsert($db, $s, ['label' => ['a'], 'startLineId' => $l[0], 'voices' => [['number' => 1]]]),
    'round voices' => static fn() => lyricRoundUpsert($db, $s, ['startLineId' => $l[0], 'voices' => 'x']),
    'voice wording' => static fn() => lyricRoundUpsert($db, $s, ['startLineId' => $l[0], 'voices' => [['number' => 1, 'label' => ['a']]]]),
];
foreach ($bad as $what => $fn) {
    try { $said = refused($fn); } catch (\Throwable $e) { $said = ''; }
    chk("a list as {$what} is refused", $said !== '');
}
restore_error_handler();
chk('and none of it raises a PHP warning', $warnings === 0, (string)$warnings);
chk('and nothing was stored', count($parts($s)) === 1);
$api = (string)file_get_contents("$web/manage/editor/api2.php");
chk('the voice and round actions check their plain values first', str_contains($api, 'vocalPartsRequirePlainFields($body'));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
