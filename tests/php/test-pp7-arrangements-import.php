<?php

declare(strict_types=1);

/**
 * tests/php/test-pp7-arrangements-import.php — what a ProPresenter 7 import
 * keeps of a song's running orders and unusual sections (#2296).
 *
 * ELI5: a wordless Interlude is not saved (the person is told), every named
 * running order is kept, our own "Title" slide is not a section, and normal things do not
 * produce warnings.
 *
 * Detail: the file is built here, field by field, with a small protobuf writer
 * and invented words, so the input does not come from our own exporter. The
 * database part runs against a throwaway database built from schema.sql
 * (IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass="); without it
 * that part SKIPs (a gap, not a pass).
 *
 * @see appWeb/public_html/includes/song_importers.php _bulkImport_parsePro7()
 */

$repoRoot = dirname(__DIR__, 2);
require_once $repoRoot . '/appWeb/public_html/includes/song_importers.php';

$passed = 0;
$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) { $passed++; echo "  PASS  {$label}\n"; }
    else     { $failed++; echo "  FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};
echo "tests/php/test-pp7-arrangements-import.php — PP7 running orders and sections\n";

/* Protobuf wire format: https://protobuf.dev/programming-guides/encoding/ */
$varint = static function (int $v): string {
    $out = '';
    do {
        $b = $v & 0x7F;
        $v >>= 7;
        $out .= chr($v !== 0 ? ($b | 0x80) : $b);
    } while ($v !== 0);
    return $out;
};
$len  = static fn(int $field, string $bytes): string => $varint(($field << 3) | 2) . $varint(strlen($bytes)) . $bytes;
$num  = static fn(int $field, int $v): string => $varint($field << 3) . $varint($v);
$uuid = static fn(int $n): string => sprintf('00000000-0000-4000-8000-%012d', $n);
$id   = static fn(int $n): string => $len(1, $uuid($n));

/* A cue with one slide; `$text === ''` is a slide with nothing on it. */
$cue = static function (int $n, string $text, string $note = '') use ($len, $num, $id): string {
    $slide = '';
    if ($text !== '') {
        $element = $len(1, $len(13, $len(5, '{\\rtf1\\ansi ' . $text . '}'))) . $num(4, 2);
        $slide   = $len(1, $element);
    }
    /* PresentationSlide { base_slide = 1, notes = 2 { rtf_data = 1 } } */
    $presentationSlide = $len(1, $slide);
    if ($note !== '') { $presentationSlide .= $len(2, $len(1, '{\\rtf1\\ansi ' . $note . '}')); }
    $action = $num(9, 11) . $len(23, $len(2, $presentationSlide));
    return $len(1, $id($n)) . $len(10, $action);
};

/**
 * @param list<array{string,string}> $groups group name and slide text
 * @param array<string,list<int>>    $orders arrangement name => group positions
 */
$pro = static function (array $groups, array $orders, string $selected) use ($len, $id, $cue): string {
    $out = $len(3, 'Invented Lantern Song');
    /* Presentation { ccli = 14 { artist_credits = 2 } }, one name with a comma. */
    $out .= $len(14, $len(2, 'The Lamp Makers, Invented'));
    $aNo = 900;
    foreach ($orders as $name => $positions) {
        $aNo++;
        $body = $len(1, $id($aNo)) . $len(2, $name);
        foreach ($positions as $p) { $body .= $len(3, $id(100 + $p)); }
        $out .= $len(11, $body);
        if ($name === $selected) { $out .= $len(10, $id($aNo)); }
    }
    foreach ($groups as $i => $group) {
        [$name, $text] = $group;
        $out .= $len(12, $len(1, $len(1, $id(100 + $i)) . $len(2, $name)) . $len(2, $id(200 + $i)));
        $out .= $len(13, $cue(200 + $i, $text, $group[2] ?? ''));
    }
    return $out;
};

$groups = [
    ['Title', 'Invented Lantern Song'],
    ['Verse 1', 'Quiet lanterns glow', 'Start softly'],
    ['Interlude', ''],
    ['Final Chorus', 'Carry the lantern home'],
    ['Romans 7:24-25', 'A pretend reading'],
    ['Other', ''],
];
$bytes = $pro($groups, ['Full' => [0, 1, 2, 1, 3, 4, 5], 'Short' => [0, 1]], 'Full');

$named = [];
[$parsed, $reason] = _bulkImport_parsePro7($bytes, $named);
$check('the file parses', $parsed !== null, (string)$reason);
$parsed ??= ['components' => [], 'arrangement' => null, 'warnings' => []];
$c = $parsed['components'];
$types = array_map(static fn(array $x): string => $x['type'] . ':' . $x['number'] . ':' . count($x['lines']), $c);
$check('neither "Title" nor the wordless Interlude is a section', $types === ['verse:1:1', 'chorus:0:1', 'refrain:0:1'], implode(' ', $types));
$check('the artist is read as one name', ($parsed['artists'] ?? null) === ['The Lamp Makers, Invented'], json_encode($parsed['artists'] ?? null));
$check('a slide\'s notes are kept against its line', ($c[0]['notes'] ?? null) === ['Start softly'], json_encode($c[0]['notes'] ?? null));
$check('a section whose slides have no notes gets none', !array_key_exists('notes', $c[1] ?? []));
$check('"Final Chorus" is a chorus that keeps its name', ($c[1]['label'] ?? null) === 'Final Chorus');
$check('a Bible passage keeps its name and gets no number', ($c[2]['label'] ?? null) === 'Romans 7:24-25');
$check('the selected running order leaves the Interlude out', $parsed['arrangement'] === [0, 0, 1, 2], json_encode($parsed['arrangement']));
$warnings = implode(' | ', $parsed['warnings']);
$check('no "unresolved group" warning for parts left out on purpose', !str_contains($warnings, 'unresolved'), $warnings);
$check('the Interlude is reported as not kept', str_contains($warnings, 'group "Interlude" had no lyric text'), $warnings);
$check('a wordless group that is not music is still reported', str_contains($warnings, 'group "Other" had no lyric text'), $warnings);
$check('both running orders are kept, the selected one marked', $named === [
    ['name' => 'Full', 'indexes' => [0, 0, 1, 2], 'isDefault' => true],
    ['name' => 'Short', 'indexes' => [0], 'isDefault' => false],
], json_encode($named));

$one = [];
_bulkImport_parsePro7($pro($groups, ['Full' => [0, 1]], 'Full'), $one);
$check('a single running order is not stored a second time', $one === [], json_encode($one));
[$none, $why] = _bulkImport_parsePro7($pro([['Interlude', '']], [], ''));
$check('a file with only wordless parts is still refused', $none === null && str_contains((string)$why, 'no lyric text'));

/* A note on a slide with no words is lost with its section, so say so. */
foreach (['Interlude', 'Blank'] as $wordless) {
    [$noted] = _bulkImport_parsePro7($pro([['Verse 1', 'Quiet lanterns glow'], [$wordless, '', 'Band only']], [], ''));
    $w = implode(' | ', $noted['warnings'] ?? []);
    $check("a note on a wordless \"{$wordless}\" slide is reported", str_contains($w, "notes in group \"{$wordless}\" were not kept"), $w);
}
[$plain] = _bulkImport_parsePro7($pro([['Verse 1', 'Quiet lanterns glow'], ['Interlude', '']], [], ''));
$check('no note warning when there was no note', !str_contains(implode(' | ', $plain['warnings'] ?? []), 'notes'));

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
$host = '127.0.0.1'; $port = 3306; $user = 'root'; $pass = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $host = $v; }
    if ($k === 'port') { $port = (int)$v; }
    if ($k === 'user') { $user = $v; }
    if ($k === 'pass') { $pass = $v; }
}
$admin = null;
if ($dsn !== '') {
    try {
        mysqli_report(MYSQLI_REPORT_OFF);
        $admin = @new mysqli($host, $user, $pass, '', $port);
        if ($admin->connect_errno) { $admin = null; }
    } catch (\Throwable $e) {
        $admin = null;
    }
}
if ($admin === null) {
    echo "  SKIP  no database — nothing here ran. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo "\n  {$passed} passed, {$failed} failed\n";
    exit($failed > 0 ? 1 : 0);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2296_arr_' . getmypid();
$admin->query("DROP DATABASE IF EXISTS `{$name}`");
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->select_db($name);
$logFile = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2296-');
ini_set('error_log', $logFile);

try {
    /* Build the schema the same way test-schema-installs.php does. */
    foreach (preg_split('/;\s*\n/', (string)file_get_contents($repoRoot . '/appWeb/.sql/schema.sql')) as $chunk) {
        $keep = [];
        foreach (explode("\n", $chunk) as $l) {
            if ($keep === [] && (trim($l) === '' || str_starts_with(trim($l), '--'))) { continue; }
            $keep[] = $l;
        }
        $stmt = trim(implode("\n", $keep));
        if ($stmt !== '') { $admin->query($stmt); }
    }
    $admin->query("INSERT INTO `tblIlyricsIdSequence` (`EntityType`, `Prefix`, `NextValue`) VALUES ('song', 'ILS', 1), ('tune', 'ILT', 1), ('publisher', 'ILP', 1)");

    define('DB_HOST', $host);
    define('DB_USER', $user);
    define('DB_PASS', $pass);
    define('DB_NAME', $name);
    define('DB_PORT', $port);
    $inc = $repoRoot . '/appWeb/public_html/includes/';
    require_once $inc . 'db_mysql.php';

    $db = getDbMysqli();
    $r = _bulkImport_processPro7($bytes, 'Invented Lantern Song.pro');
    $sid = (string)($r['song_id'] ?? '');
    $check('the song is created', ($r['songs_created'] ?? 0) === 1, json_encode($r));
    $rows = [];
    $q = $db->query('SELECT `Type` FROM `tblSongComponents` WHERE `SongId` = \'' . $db->real_escape_string($sid) . '\' ORDER BY `SortOrder`');
    while ($row = $q->fetch_row()) { $rows[] = (string)$row[0]; }
    $check('no empty section is saved', $rows === ['verse', 'chorus', 'refrain'], implode(' ', $rows));
    /* Read it back the way the public page does: every position in the running
       order must exist and point at the section the file meant. */
    require_once $inc . 'SongData.php';
    $song = (new SongData())->getSongById($sid);
    $sung = array_map(
        static fn($i): string => (string)($song['components'][$i]['type'] ?? 'MISSING'),
        (array)($song['arrangement'] ?? [])
    );
    $check('the song reads back in the file\'s running order', $sung === ['verse', 'verse', 'chorus', 'refrain'], implode(' ', $sung));
    $artists = $db->query('SELECT `Name` FROM `tblSongArtists` WHERE `SongId` = \'' . $db->real_escape_string($sid) . '\'')->fetch_all();
    $check('the artist is saved', $artists === [['The Lamp Makers, Invented']], json_encode($artists));
    $note = $db->query('SELECT l.`Note` FROM `tblLyricLines` l JOIN `tblSongComponents` c ON c.`Id` = l.`ComponentId` WHERE c.`SongId` = \'' . $db->real_escape_string($sid) . '\' AND l.`Note` IS NOT NULL')->fetch_all();
    $check('the note is saved on the line', $note === [['Start softly']], json_encode($note));
    $rows = [];
    $q = $db->query('SELECT `Name`, `IsDefault`, `ComponentOrderJson` FROM `tblSongArrangements` WHERE `SongId` = \'' . $db->real_escape_string($sid) . '\' ORDER BY `Name`');
    while ($row = $q->fetch_row()) { $rows[] = [(string)$row[0], (int)$row[1], json_decode((string)$row[2], true)]; }
    $check('both running orders are saved', $rows === [['Full', 1, [0, 0, 1, 2]], ['Short', 0, [0]]], json_encode($rows));

    /* The same file inside a ZIP keeps its running orders too. */
    $zipPath = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2296-zip');
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::OVERWRITE);
    $zip->addFromString('Zipped Lantern.pro', $bytes);
    $zip->close();
    $count = static fn(): int => (int)$db->query('SELECT COUNT(*) FROM `tblSongArrangements`')->fetch_row()[0];
    $before = $count();
    $z = _bulkImport_processZip($zipPath);
    @unlink($zipPath);
    $check('the song in the ZIP is created', ($z['songs_created'] ?? 0) === 1, json_encode($z));
    $check('its running orders are saved', $count() === $before + 2, (string)($count() - $before));
    /* A preview writes nothing, so it must not even try (the song row it
       would point at does not exist). INSERT IGNORE hides such a failure, so
       a trigger counts the attempts. */
    $db->query('CREATE TABLE `t_attempts` (`n` INT)');
    $db->query('CREATE TRIGGER `t_attempt` BEFORE INSERT ON `tblSongArrangements` FOR EACH ROW INSERT INTO `t_attempts` VALUES (1)');
    _bulkImport_dryRun(true);
    $p = _bulkImport_processPro7($bytes, 'Previewed Lantern.pro');
    _bulkImport_dryRun(false);
    $check('the preview says the song would be created', ($p['songs_created'] ?? 0) === 1, json_encode($p));
    $tried = (int)$db->query('SELECT COUNT(*) FROM `t_attempts`')->fetch_row()[0];
    $check('the preview does not try to save running orders', $tried === 0, "{$tried} attempts");

} catch (\Throwable $e) {
    $check('no unexpected error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); } catch (\Throwable $_) {}
    @unlink($logFile);
}

echo "\n  {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
