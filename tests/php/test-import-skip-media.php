<?php

declare(strict_types=1);

/**
 * tests/php/test-import-skip-media.php — a bundle's music is not attached to a
 * song whose words could not be compared (#2441, D-188).
 *
 * ELI5: the same title does not mean the same song, so a file left out only
 * because the title matched does not hand its picture or sound to that song.
 *
 * Detail: runs against a throwaway database built from schema.sql
 * (IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass="); without it
 * everything SKIPs (a gap, not a pass). The import stores media under
 * appWeb/uploads/ (a fixed place), so what this run adds there is removed.
 *
 * @see appWeb/public_html/includes/song_importers.php _bulkImport_processProbundle()
 */

$repoRoot = dirname(__DIR__, 2);
$fixtures = $repoRoot . '/tests/fixtures/propresenter';
$passed = 0;
$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok) { $passed++; echo "  PASS  {$label}\n"; }
    else     { $failed++; echo "  FAIL  {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n"; }
};
echo "tests/php/test-import-skip-media.php — no music for a song that could not be compared\n";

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
if ($dsn !== '' && class_exists('ZipArchive')) {
    try {
        mysqli_report(MYSQLI_REPORT_OFF);
        $admin = @new mysqli($host, $user, $pass, '', $port);
        if ($admin->connect_errno) { $admin = null; }
    } catch (\Throwable $e) {
        $admin = null;
    }
}
if ($admin === null) {
    echo "  SKIP  no database (or no ZipArchive) — nothing here ran. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo "\n  0 passed, 0 failed\n";
    exit(0);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2441_media_' . getmypid();
$admin->query("DROP DATABASE IF EXISTS `{$name}`");
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->select_db($name);
$logFile = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2296-');
ini_set('error_log', $logFile);
$tmpZip = null;

/* The media store, and what was in it before: only what this run adds is removed. */
$store = $repoRoot . '/appWeb/uploads';
$listStore = static function () use ($store): array {
    if (!is_dir($store)) { return []; }
    $out = [$store];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) { $out[] = $f->getPathname(); }
    return $out;
};
$before = $listStore();
$mine = [];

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
    require_once $inc . 'propresenter7_zip.php';
    require_once $inc . 'propresenter7_decode.php';
    require_once $inc . 'song_importers.php';

    $db = getDbMysqli();
    $db->query("INSERT INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('SDAH', 'Test Hymnal')");
    $db->query("INSERT INTO `tblUsers` (`Username`, `PasswordHash`, `Role`) VALUES ('t2296', 'x', 'global_admin')");
    $userId = (int)$db->insert_id;

    /* Turned on before anything reads it: the setting is remembered per process. */
    $db->query("INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`) VALUES ('pp7_media_ingest_enabled', '1')
                ON DUPLICATE KEY UPDATE `SettingValue` = '1'");
    $bundle = (string)file_get_contents($fixtures . '/owner-v21-001-media-sanitised.probundle');
    $entries = [];
    foreach (pp7ZipListEntries($bundle) as $e) { $entries[$e['name']] = pp7ZipReadEntry($bundle, $e); }
    foreach ($entries as $bytes) { $mine[] = hash('sha256', $bytes); }
    $media = static fn(): int => (int)$db->query('SELECT COUNT(*) FROM `tblSongMedia`')->fetch_row()[0];

    /* First, the ordinary way, so we know this bundle's music does attach. */
    $r = _bulkImport_processProbundle($bundle, 'upload.probundle', $userId);
    $check('the fixture\'s media attaches to a newly imported song', $media() > 0, (string)json_encode($r));
    $title = (string)$db->query('SELECT `Title` FROM `tblSongs` LIMIT 1')->fetch_row()[0];

    /* A song with that title and no words: cannot be compared. It goes in the
       book the file name points at: SDAH for the bundle, else the import book. */
    $reset = static function (string $book = 'SDAH') use ($db, $title): void {
        $db->query('DELETE FROM `tblSongs`');
        _bulkImport_dedupeMode('off');
        _bulkImport_upsertSongbook($db, $book, $book, null);
        _bulkImport_saveSong($db, _bulkImport_assembleSong(['title' => $title, 'components' => []], $book, $book, 50));
        _bulkImport_dedupeMode('skip-title');
    };
    $reset();
    $r = _bulkImport_processProbundle($bundle, 'upload.probundle', $userId);
    $check('the bundle song is left out', ($r['songs_skipped_existing'] ?? 0) === 1 && ($r['songs_created'] ?? -1) === 0, (string)json_encode($r));
    $check('bundle: nothing is attached to a song that could not be compared', $media() === 0, (string)$media());
    $check('bundle: and the report says so', str_contains((string)json_encode($r['warnings'] ?? []), 'could not be compared'), (string)json_encode($r['warnings'] ?? []));

    /* The same through a playlist. */
    $src = (string)file_get_contents($fixtures . '/bussnet-testplaylist.proplaylist');
    $list = [];
    foreach (pp7ZipListEntries($src) as $e) { $list[$e['name']] = pp7ZipReadEntry($src, $e); }
    $proNames = array_values(array_filter(array_keys($list), static fn(string $n): bool => str_ends_with($n, '.pro')));
    $songName = array_values(array_filter(array_keys($entries), static fn(string $n): bool => str_ends_with($n, '.pro')))[0];
    $list[$proNames[0]] = $entries[$songName];
    foreach ($entries as $n => $bytes) {
        if ($n !== $songName) { $list[$n] = $bytes; }
    }
    $tmpZip = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2441-zip-');
    $z = new ZipArchive();
    $z->open($tmpZip, ZipArchive::OVERWRITE);
    foreach ($list as $n => $bytes) { $z->addFromString($n, $bytes); $z->setCompressionName($n, ZipArchive::CM_STORE); }
    $z->close();
    $playlist = (string)file_get_contents($tmpZip);
    unlink($tmpZip);

    $db->query('DELETE FROM `tblSongs`');
    _bulkImport_dedupeMode('off');
    $r = _bulkImport_processProplaylist($userId, $playlist, 'upload.proplaylist');
    $check('playlist: the media attaches to a newly imported song', $media() > 0, (string)json_encode($r));
    $reset('PP7');
    $r = _bulkImport_processProplaylist($userId, $playlist, 'upload.proplaylist');
    $check('the playlist song is left out', ($r['songs_skipped_existing'] ?? 0) >= 1, (string)json_encode($r));
    $check('playlist: nothing is attached to a song that could not be compared', $media() === 0, (string)$media());
    $check('playlist: and the report says so', str_contains((string)json_encode($r['warnings'] ?? []), 'media not attached'), (string)json_encode($r['warnings'] ?? []));
    $linesOf = static fn(): array => array_column($db->query('SELECT `LineText` FROM `tblLyricLines` ORDER BY `LyricsId`, `SortOrder`')->fetch_all(MYSQLI_ASSOC), 'LineText');
    $inSetlist = static function (string $id) use ($db): bool {
        return str_contains((string)($db->query('SELECT `SongsJson` FROM `tblUserSetlists` ORDER BY `Id` DESC LIMIT 1')->fetch_row()[0] ?? ''), $id);
    };

    /* The fixture's words are too few to be compared as "only some": put longer
       invented ones into a copy of its .pro, rewriting the protobuf lengths. */
    $words = ['Quindle the morrow lamp beside the water', 'Brannel and thistle keep the silver door',
        'Vellory morning over meadow gather', 'Sorrel the lanterns on the wooden floor', 'Tamber and willow call the drover homeward',
        'Plover above the granite and the tide', 'Cobble the pathway where the elders wandered', 'Marrow of summer on the mountain side',
        'Gossamer engines hum within the harbour', 'Copper the signal on a paper kite'];
    $varint = static function (int $v): string {
        $o = '';
        do { $b = $v & 0x7f; $v >>= 7; $o .= chr($v ? $b | 0x80 : $b); } while ($v);
        return $o;
    };
    $read = static function (string $b, int &$i): int {
        $v = 0; $shift = 0;
        do { $c = ord($b[$i++]); $v |= ($c & 0x7f) << $shift; $shift += 7; } while ($c & 0x80);
        return $v;
    };
    $n = 0;
    $rewrite = static function (string $b) use (&$rewrite, $read, $varint, $words, &$n): string {
        $out = '';
        for ($i = 0, $len = strlen($b); $i < $len;) {
            $from = $i;
            $tag = $read($b, $i);
            if (($tag & 7) === 0) { $read($b, $i); $out .= substr($b, $from, $i - $from); continue; }
            if (($tag & 7) !== 2) { $i += ($tag & 7) === 1 ? 8 : 4; $out .= substr($b, $from, $i - $from); continue; }
            $size = $read($b, $i);
            $part = substr($b, $i, $size);
            $i += $size;
            if (str_contains($part, 'Sanitised line ')) {
                $part = str_starts_with($part, '{\rtf')
                    ? (string)preg_replace_callback('/Sanitised line \d/', static function () use ($words, &$n): string { return $words[$n++ % count($words)]; }, $part)
                    : $rewrite($part);
            }
            $out .= $varint($tag) . $varint(strlen($part)) . $part;
        }
        return $out;
    };
    $zip = static function (array $files) use (&$tmpZip): string {
        $tmpZip = (string)tempnam(sys_get_temp_dir(), 'ihymns-t2441-zip-');
        $z = new ZipArchive();
        $z->open($tmpZip, ZipArchive::OVERWRITE);
        foreach ($files as $n => $bytes) { $z->addFromString($n, $bytes); $z->setCompressionName($n, ZipArchive::CM_STORE); }
        $z->close();
        $out = (string)file_get_contents($tmpZip);
        unlink($tmpZip);
        return $out;
    };
    $longPro = $rewrite($entries[$songName]);
    $longBundle = $zip([$songName => $longPro] + $entries);
    $longList = $zip([$proNames[0] => $longPro] + $list);

    /* A song holding only part, or only some, of the bundle's words. */
    $db->query('DELETE FROM `tblSongs`');
    _bulkImport_dedupeMode('off');
    _bulkImport_processProbundle($longBundle, 'upload.probundle', $userId);
    $full = $linesOf();
    $partial = array_merge($full, array_map(static fn(int $i): string => "Fennel orchard ribbon cedar lattice {$i} ember juniper {$i}", range(1, 40)));
    $some = $full;
    foreach ($some as $i => $line) {
        if (array_search($line, $words, true) % 3 === 0) { $some[$i] = 'Zephyr pennies in the quarry under nimble drums'; }
    }
    foreach (['part' => [$partial, 'only part'], 'altered' => [$some, 'only some of the words']] as $why => [$lines, $phrase]) {
        foreach (['bundle' => 'SDAH', 'playlist' => 'PP7'] as $kind => $book) {
            $db->query('DELETE FROM `tblSongs`');
            _bulkImport_dedupeMode('off');
            _bulkImport_saveSong($db, _bulkImport_assembleSong(['title' => $title, 'components' => [['type' => 'verse', 'number' => 1, 'lines' => $lines]]], $book, $book, 50));
            _bulkImport_dedupeMode('skip-title');
            $r = $kind === 'bundle' ? _bulkImport_processProbundle($longBundle, 'upload.probundle', $userId)
                : _bulkImport_processProplaylist($userId, $longList, 'upload.proplaylist');
            $said = (string)json_encode([_bulkImport_skipReport(), $r['warnings'] ?? []]);
            $check("{$kind}, {$why}: left out as expected", ($r['songs_skipped_existing'] ?? 0) >= 1 && str_contains($said, $phrase), $said);
            $check("{$kind}, {$why}: nothing is attached", $media() === 0, (string)$media());
            if ($kind === 'playlist') {
                $check("playlist, {$why}: the set list keeps the song, to be checked", $inSetlist(sprintf('%s-%04d', $book, 50)), $said);
            }
        }
    }

    /* The set list never points at a song that could not be compared, or a removed one. */
    $reset('PP7');
    _bulkImport_processProplaylist($userId, $playlist, 'upload.proplaylist');
    $check('playlist: no set-list slot for a song that could not be compared', !$inSetlist('PP7-0050'));
    $db->query('DELETE FROM `tblSongs`');
    _bulkImport_dedupeMode('off');
    _bulkImport_processProplaylist($userId, $playlist, 'upload.proplaylist');
    $id = (string)$db->query('SELECT `SongId` FROM `tblSongs` LIMIT 1')->fetch_row()[0];
    $db->query('UPDATE `tblSongs` SET `IsDeleted` = 1');
    $db->query('DELETE FROM `tblSongMedia`');
    _bulkImport_dedupeMode('skip-title');
    $r = _bulkImport_processProplaylist($userId, $playlist, 'upload.proplaylist');
    $check('playlist: no set-list slot for a removed song', !$inSetlist($id), $id . ' ' . json_encode($r['warnings'] ?? []));

    /* A song moved into the book keeps its ID with no number: a different hymn there. */
    $db->query('DELETE FROM `tblSongs`');
    $db->query("INSERT INTO `tblSongs` (`SongId`, `Number`, `Title`, `SongbookAbbr`, `LyricsText`) VALUES ('PP7-0001', NULL, 'Harbour Engines', 'PP7', '')");
    _bulkImport_dedupeMode('off');
    _bulkImport_processProplaylist($userId, $playlist, 'upload.proplaylist');
    $on = (int)$db->query("SELECT COUNT(*) FROM `tblSongMedia` WHERE `SongId` = 'PP7-0001'")->fetch_row()[0];
    $check('a different hymn holding the song ID gets no media and no set-list slot', $on === 0 && !$inSetlist('PP7-0001'), (string)$on);
    _bulkImport_dedupeMode('off');

    /* A songbook whose code is not all capitals: the save step records it in
       capitals, the caller holds the stored spelling. File names point at it. */
    $miscName = str_replace('(SDAH)', '(Misc)', $songName);
    $miscEntries = [$miscName => $longPro] + array_diff_key($entries, [$songName => 1]);
    $miscBundle = $zip($miscEntries);
    $miscList = $list;
    foreach ($miscList as $n => $bytes) {
        $miscList[$n] = str_replace('Embedded%20Song%20One.pro', 'Embedded%20[Misc]%20S.pro', $bytes);
    }
    unset($miscList[$proNames[0]]);
    $miscList['Embedded [Misc] S.pro'] = $longPro;
    $miscList = $zip($miscList);
    $db->query("INSERT IGNORE INTO `tblSongbooks` (`Abbreviation`, `Name`) VALUES ('Misc', 'Miscellany')");
    $mediaOn = static fn(): array => array_column($db->query('SELECT DISTINCT `SongId` FROM `tblSongMedia`')->fetch_all(MYSQLI_ASSOC), 'SongId');
    $setlist = static fn(): string => (string)($db->query('SELECT CONCAT_WS(\' \', `SongsJson`, `SlotsJson`) FROM `tblUserSetlists` ORDER BY `Id` DESC LIMIT 1')->fetch_row()[0] ?? '');
    $run = static fn(string $kind): array => $kind === 'bundle'
        ? _bulkImport_processProbundle($miscBundle, 'upload.probundle', $userId)
        : _bulkImport_processProplaylist($userId, $miscList, 'upload.proplaylist');

    foreach (['bundle', 'playlist'] as $kind) {
        $reset('Misc');
        $db->query('DELETE FROM `tblUserSetlists`');
        $r = $run($kind);
        $said = (string)json_encode($r['warnings'] ?? []);
        $check("Misc {$kind}, words not comparable: left out", ($r['songs_skipped_existing'] ?? 0) === 1 && ($r['songs_created'] ?? -1) === ($kind === 'playlist' ? 1 : 0), (string)json_encode($r)); /* the playlist's other song is new */
        $check("Misc {$kind}, words not comparable: nothing is attached", $media() === 0, (string)json_encode($mediaOn()));
        $check("Misc {$kind}, words not comparable: said", str_contains($said, 'could not be compared'), $said);
        if ($kind === 'playlist') {
            $check('Misc playlist: the set list holds a placeholder, not the song', !str_contains($setlist(), 'MISC-0050') && str_contains($setlist(), 'was not added'), $setlist());
        }

        /* Two songs share the title; the save step matches the second. */
        $db->query('DELETE FROM `tblSongs`');
        $db->query('DELETE FROM `tblUserSetlists`');
        _bulkImport_dedupeMode('off');
        foreach ([10 => ['Zephyr pennies in the quarry', 'Nimble drums beneath the pier', 'Walnut kettles and a scarlet lorry', 'Tinsel rivers disappear',
                         'Puffin ledgers count the thunder', 'Velvet ladders climb the rain', 'Biscuit comets tumble under', 'Jasper engines ring again'], 50 => $full] as $num => $lines) {
            _bulkImport_saveSong($db, _bulkImport_assembleSong(['title' => $title, 'components' => [['type' => 'verse', 'number' => 1, 'lines' => $lines]]], 'Misc', 'Miscellany', $num));
        }
        _bulkImport_dedupeMode('skip-title');
        $r = $run($kind);
        $check("Misc {$kind}, two share the title: media goes only to the matched one", $mediaOn() === ['MISC-0050'], (string)json_encode([$mediaOn(), $r]));
        if ($kind === 'playlist') {
            $check('Misc playlist, two share the title: so does the set list', str_contains($setlist(), 'MISC-0050') && !str_contains($setlist(), 'MISC-0010'), $setlist());
        }
    }

    /* No record of what was matched, on every path a caller takes. */
    $db->query('DELETE FROM `tblSongs`');
    _bulkImport_dedupeMode('off');
    _bulkImport_saveSong($db, _bulkImport_assembleSong(['title' => $title, 'components' => []], 'Misc', 'Miscellany', 900));
    foreach (['MISC-0900', 'MISC-0901', ''] as $attempted) {
        $hit = _bulkImport_proplaylistResolveSkippedSong($db, 'Misc', $title, $attempted);
        $check('no record, asked for "' . $attempted . '": the answer is unknown', ($hit['why'] ?? null) === 'unknown', (string)json_encode($hit));
    }

    /* A preview's repeat inside one upload is "skipped" with no record. */
    $twice = $zip(['(Misc) one.pro' => $longPro, '(Misc) two.pro' => $longPro] + array_diff_key($entries, [$songName => 1]));
    $twiceList = $list;
    foreach ($proNames as $n) { $twiceList[$n] = $longPro; }
    $db->query("UPDATE `tblSongs` SET `SongbookAbbr` = 'PP7', `SongId` = 'PP7-0900' WHERE `SongId` = 'MISC-0900'");
    $twiceList = $zip($twiceList);
    foreach (['bundle' => 'MISC-0900', 'playlist' => 'PP7-0900'] as $kind => $held) {
        $db->query('DELETE FROM `tblSongs`');
        $db->query('DELETE FROM `tblUserSetlists`');
        _bulkImport_dedupeMode('off');
        _bulkImport_saveSong($db, _bulkImport_assembleSong(['title' => $title, 'components' => []], $kind === 'bundle' ? 'Misc' : 'PP7', 'x', 900));
        _bulkImport_dryRun(true);
        $r = $kind === 'bundle' ? _bulkImport_processProbundle($twice, 'upload.probundle', $userId)
            : _bulkImport_processProplaylist($userId, $twiceList, 'upload.proplaylist');
        _bulkImport_dryRun(false);
        $check("no record, {$kind}: the repeat is skipped", ($r['songs_skipped_existing'] ?? 0) === 1, (string)json_encode($r));
        $check("no record, {$kind}: nothing is attached to the song with that title", !in_array($held, $mediaOn(), true), (string)json_encode($mediaOn()));
    }

    /* A song that failed to save was matched with nothing. */
    $db->query('DELETE FROM `tblSongs`');
    $db->query('DELETE FROM `tblUserSetlists`');
    $db->query("CREATE TRIGGER `t2441_refuse` BEFORE INSERT ON `tblSongs` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'");
    foreach (['bundle', 'playlist'] as $kind) {
        $r = $run($kind);
        $check("failed save, {$kind}: counted and nothing attached", ($r['songs_failed'] ?? 0) >= 1 && $media() === 0, (string)json_encode($r));
    }
    $check('failed save, playlist: the set list does not name the song', !str_contains($setlist(), 'MISC-'), $setlist());
    $db->query('DROP TRIGGER `t2441_refuse`');

    /* A presentation the file does not hold is never matched by its title. */
    $db->query('DELETE FROM `tblUserSetlists`');
    _bulkImport_dedupeMode('off');
    $item = 'Embedded Song One';
    _bulkImport_saveSong($db, _bulkImport_assembleSong(['title' => $item, 'components' => [['type' => 'verse', 'number' => 1, 'lines' => $full]]], 'Misc', 'Miscellany', 7));
    $r = _bulkImport_processProplaylist($userId, $zip(array_diff_key($list, array_flip($proNames))), 'upload.proplaylist');
    $check('not in the file: a placeholder, not the song with that title', !str_contains($setlist(), 'MISC-0007') && str_contains($setlist(), $item)
        && str_contains((string)json_encode($r['warnings'] ?? []), 'placeholder'), $setlist() . ' ' . json_encode($r['warnings'] ?? []));

} catch (\Throwable $e) {
    $check('no unexpected error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    try { $admin->query("DROP DATABASE IF EXISTS `{$name}`"); } catch (\Throwable $_) {}
    /* Deepest first; rmdir() leaves any folder that still holds something. */
    foreach (array_reverse(array_values(array_diff($listStore(), $before))) as $path) {
        if (is_dir($path)) { @rmdir($path); }
        elseif (in_array(pathinfo($path, PATHINFO_FILENAME), $mine, true)) { @unlink($path); }
    }
    @unlink($logFile);
}

echo "\n  {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
