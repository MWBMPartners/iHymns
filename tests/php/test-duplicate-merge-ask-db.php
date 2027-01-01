<?php

declare(strict_types=1);

/**
 * iHymns — a merge asks about the details it is unsure of (#2508, D-238, D-239)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: two copies of a made-up hymn are merged. Where it is not certain a detail
 * belongs on the kept song, nothing happens until somebody answers; yes copies it,
 * no leaves it on the hidden copy and lists it.
 *
 * DETAILED: a database built from schema.sql, duplicateSongMergeExecute() with its
 * `detailsShown` / `detailsCopy` arguments, and duplicateMergePreview().
 *
 * Without IHYMNS_TEST_DSN it prints SKIP loudly: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-duplicate-merge-ask-db.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
/* The last log line is written after the database is dropped, so it is kept in a file (#2497):
   not in the repository's own folder. Child runs reach this too. */
define('IHYMNS_DATA_SHARE_DIR', sys_get_temp_dir() . '/ihymns-dup-merge-ask-' . getmypid());
mkdir(IHYMNS_DATA_SHARE_DIR, 0700);
register_shutdown_function(static function (): void {
    @rmdir(IHYMNS_DATA_SHARE_DIR);
});
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2508_ask'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
$_SERVER = ['HTTP_HOST' => 'example.test', 'SCRIPT_FILENAME' => 'test'] + $_SERVER;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/duplicate_song_admin.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$db->query("INSERT INTO tblUsers (Id, Username, Role, DisplayName) VALUES (1, 'chk', 'global_admin', 'chk')");
require_once $web . '/includes/duplicate_merge_music.php';
require_once $web . '/manage/includes/auth.php';

$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;
$v1 = ['one lantern by the door', 'two kettles on the floor', 'three ribbons in the rain', 'four buttons on a chain',
    'nine thimbles in a drawer', 'ten candles on a shelf'];
$v2 = ['five pebbles in a row', 'six candles burning low', 'seven sparrows on the wall', 'eight apples in the hall',
    'eleven saucers by the sink', 'twelve marbles made of ink'];
$sec = static fn(array $lines, array $more = [], int $n = 1): array => ['type' => 'verse', 'number' => $n, 'lines' => $lines] + $more;
$two = static fn(array $a = [], array $b = []): array => [$sec($v1, $a), $sec($v2, $b, 2)];
$next = 0;
$pair = static function (array $kept, array $going, array $keptSong = [], array $goingSong = []) use ($db, &$next): array {
    $next++;
    $ids = ["AAA-{$next}", "BBB-{$next}"];
    foreach ($ids as $i => $id) {
        $book = substr($id, 0, 3);
        $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$next}, 'Wicker lantern', '{$book}', 'en')");
        lyricLinesWriteComponents($db, $id, $i === 0 ? $kept : $going);
        foreach ($i === 0 ? $keptSong : $goingSong as $column => $value) {
            $db->query("UPDATE tblSongs SET `{$column}` = " . ($value === null ? 'NULL' : "'" . $db->real_escape_string((string)$value) . "'")
                . " WHERE SongId = '{$id}'");
        }
    }
    return $ids;
};
$add = static function (string $table, array $row) use ($db): int {
    $cols = implode('`, `', array_keys($row));
    $vals = implode(', ', array_map(static fn($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string)$v) . "'", $row));
    $db->query("INSERT INTO `{$table}` (`{$cols}`) VALUES ({$vals})");
    return (int)$db->insert_id;
};
$lineId = static fn(string $song, int $at = 0): int => (int)$one("SELECT l.Id FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId
    WHERE y.SongId = '{$song}' AND y.Source = 'ihymns' ORDER BY l.SortOrder, l.Id LIMIT {$at}, 1");
$lyrics = static fn(string $song): int => (int)$one("SELECT Id FROM tblLyrics WHERE SongId = '{$song}' AND Source = 'ihymns'");
$section = static fn(string $song, int $at = 0): int => (int)$one("SELECT Id FROM tblSongComponents WHERE SongId = '{$song}' ORDER BY SortOrder, Id LIMIT {$at}, 1");

$merge = static fn(string $a, string $b, ?array $shown = null, array $copy = []): array
    => duplicateSongMergeExecute($db, $a, $b, true, 1, true, true, null, true, $shown, $copy);
$kinds = static fn(array $r): array => array_column($r['details']['ask'] ?? [], 'kind');
$keysFor = static fn(array $r, string ...$want): array => array_column(array_filter($r['details']['ask'] ?? [],
    static fn(array $q): bool => $want === [] || in_array($q['kind'], $want, true)), 'key');
$value = static fn(string $song, string $column) => $one("SELECT `{$column}` FROM tblSongs WHERE SongId = '{$song}'");
$hidden = static fn(string $id): bool => (string)$value($id, 'DeletedReason') === 'merged';
$listed = static fn(array $r, string $what): bool => array_filter($r['leftOnRemoved'] ?? [], static fn(string $c): bool => str_starts_with($c, $what)) !== [];
$need = static fn(string $song, ?string $words, ?string $music) => $db->query("UPDATE tblSongs SET LyricsRightsLicenceKey = "
    . ($words === null ? 'NULL' : "'{$words}'") . ", MusicRightsLicenceKey = " . ($music === null ? 'NULL' : "'{$music}'") . " WHERE SongId = '{$song}'");
$asks = ['licence_lyrics', 'licence_music', 'subtitle'];
/* A pair with three questions. */
$three = static function () use ($pair, $two, $need): array {
    [$a, $b] = $pair($two(), $two(), [], ['Subtitle' => 'Evening setting']);
    $need($b, 'ccli', 'mrl');
    return [$a, $b];
};
$held = static fn(string $id): array => [$value($id, 'LyricsRightsLicenceKey'), $value($id, 'MusicRightsLicenceKey'), (string)$value($id, 'Subtitle')];

/* No answer: nothing at all changes. */
[$a, $b] = $three();
$revisions = (int)$one('SELECT COUNT(*) FROM tblSongRevisions');
$r = $merge($a, $b);
$found = $kinds($r);
sort($found);
chk('no answer: 409 details_ask with the three questions', !$r['ok'] && $r['status'] === 409 && ($r['reason'] ?? '') === 'details_ask' && $found === $asks, json_encode($r));
chk('and nothing changed', $held($a) === [null, null, ''] && !$hidden($b) && (int)$one('SELECT COUNT(*) FROM tblSongRevisions') === $revisions
    && (int)$one("SELECT COUNT(*) FROM tblSongRedirects WHERE OldSongId = '{$b}'") === 0, json_encode($held($a)));
$q = $r['details']['ask'][0] ?? [];
chk('each question has a key, a kind, a label and a reason', ($q['key'] ?? '') !== '' && ($q['label'] ?? '') !== '' && ($q['why'] ?? '') !== ''
    && !str_contains($q['key'], ','), json_encode($q));
$p = duplicateMergePreview($db, $a, $b, 1);
chk('the preview asks the same questions', array_column($p['details']['ask'], 'key') === $keysFor($r), json_encode($p));

/* All yes. */
$shown = $keysFor($r);
$r = $merge($a, $b, $shown, $shown);
chk('all yes: copied and said so', $r['ok'] && $hidden($b) && $held($a) === ['ccli', 'mrl', 'Evening setting'] && count($r['detailsCopied'] ?? []) === 3
    && $r['details']['ask'] === [], json_encode([$r, $held($a)]));
chk('the hidden copy keeps its own', $held($b) === ['ccli', 'mrl', 'Evening setting'], json_encode($held($b)));

/* Some. */
[$a, $b] = $three();
$r = $merge($a, $b);
$r = $merge($a, $b, $keysFor($r), $keysFor($r, 'licence_lyrics'));
chk('some: only what was accepted', $r['ok'] && $held($a) === ['ccli', null, ''] && $listed($r, 'Licence needed for the music: mrl')
    && $listed($r, 'Subtitle'), json_encode([$r, $held($a)]));

/* None. */
[$a, $b] = $three();
$r = $merge($a, $b);
$r = $merge($a, $b, $keysFor($r));
chk('none: merged, nothing copied, all listed', $r['ok'] && $hidden($b) && $held($a) === [null, null, ''] && !isset($r['detailsCopied'])
    && $listed($r, 'Licence needed for the words') && $listed($r, 'Licence needed for the music') && $listed($r, 'Subtitle'), json_encode($r));

/* A yes to something never shown is not used. */
[$a, $b] = $three();
$keys = $keysFor($merge($a, $b));
$r = $merge($a, $b, [], $keys);
chk('a yes without being shown: asked again', !$r['ok'] && ($r['reason'] ?? '') === 'details_ask' && $held($a) === [null, null, ''], json_encode($r));

/* The songs change between the question and the answer. */
$db->query("UPDATE tblSongs SET Subtitle = 'Morning setting' WHERE SongId = '{$b}'");
$r = $merge($a, $b, $keys, $keys);
chk('a changed detail is asked again, not copied on the old answer', !$r['ok'] && ($r['reason'] ?? '') === 'details_ask'
    && array_diff($keysFor($r), $keys) !== [] && $held($a) === [null, null, ''] && !$hidden($b), json_encode($r));

/* Two merges in one run: the first fills what the second offered. */
[$a, $b] = $pair($two(), $two(), [], ['Subtitle' => 'Evening setting']);
[, $c] = $pair($two(), $two(), [], ['Subtitle' => 'Another setting']);
$ofB = $keysFor(duplicateMergePreview($db, $a, $b, 1));
$ofC = $keysFor(duplicateMergePreview($db, $a, $c, 1));
$merge($a, $b, $ofB, $ofB);
$r = $merge($a, $c, $ofC, $ofC);
chk('the second answer does not overwrite what the first copied', $r['ok'] && (string)$value($a, 'Subtitle') === 'Evening setting' && $listed($r, 'Subtitle'), json_encode($r));

/* Confirmed words: a translation is asked; a yes removes the confirmation. */
$confirmed = ['LyricsPublicDomain' => 1, 'LyricsPdConfirmedAt' => '2026-01-01 00:00:00'];
foreach ([true, false] as $yes) {
    [$a, $b] = $pair($two(), $two(), $confirmed);
    $tr = $add('tblLyricLineTranslations', ['LineId' => $lineId($b), 'LyricsId' => $lyrics($b), 'TargetLanguage' => 'cy', 'Text' => 'Un']);
    $r = $merge($a, $b);
    chk('confirmed words: the translation is a question', !$r['ok'] && $kinds($r) === ['translations'], json_encode($r));
    $r = $merge($a, $b, $keysFor($r), $yes ? $keysFor($r) : []);
    $at = (int)$one("SELECT LineId FROM tblLyricLineTranslations WHERE Id = {$tr}");
    if ($yes) {
        chk('yes: the translation moves and the confirmation goes', $r['ok'] && $at === $lineId($a) && $value($a, 'LyricsPdConfirmedAt') === null
            && ($r['wordsConfirmationRemoved'] ?? false) === true, json_encode($r));
    } else {
        chk('no: it stays and the confirmation stays', $r['ok'] && $at === $lineId($b) && $value($a, 'LyricsPdConfirmedAt') !== null
            && $listed($r, 'Translation: Un'), json_encode($r));
    }
}

/* A licence type that is no longer one: listed, not asked. */
[$a, $b] = $pair($two(), $two());
$need($b, 'gone_licence', null);
$r = $merge($a, $b);
chk('a retired licence key is listed, not asked', $r['ok'] && $value($a, 'LyricsRightsLicenceKey') === null
    && $listed($r, 'Licence needed for the words: gone_licence'), json_encode($r));

/* Chords that set another key: both or neither. */
$songKey = static fn(string $song, string $key) => $add('tblSongKeys', ['SongId' => $song, 'OriginalKey' => $key]);
foreach ([true, false] as $yes) {
    [$a, $b] = $pair($two(), $two(['chords' => ['G', 'D', null, null, null, null]]));
    $songKey($a, 'C');
    $songKey($b, 'G');
    $r = $merge($a, $b);
    chk('another key: the chords are a question that says so', !$r['ok'] && in_array('chords', $kinds($r), true)
        && str_contains(implode(' ', array_column($r['details']['ask'], 'why')), 'sets the key to G (now C)'), json_encode($r));
    $r = $merge($a, $b, $keysFor($r), $yes ? $keysFor($r, 'chords') : []);
    $key = (string)$one("SELECT OriginalKey FROM tblSongKeys WHERE SongId = '{$a}'");
    $chord = $one('SELECT ChordsJson FROM tblLyricLines WHERE Id = ' . $lineId($a));
    if ($yes) {
        chk('yes: the chords and the key both arrive', $r['ok'] && $chord !== null && $key === 'G', json_encode([$r, $chord, $key]));
    } else {
        chk('no: neither changes, and the chords are listed', $r['ok'] && $chord === null && $key === 'C' && $listed($r, 'G - '), json_encode([$r, $chord, $key]));
    }
}

/* #2508 review — an answer of no keeps alternative titles and copyright holders where they are. */
$alt = static fn(string $song, string $title) => $add('tblSongAlternativeTitles', ['SongId' => $song, 'Title' => $title]);
$titles = static fn(string $song): string => (string)$one("SELECT GROUP_CONCAT(Title ORDER BY Title SEPARATOR '|') FROM tblSongAlternativeTitles WHERE SongId = '{$song}'");
$pub = [];
foreach (['Alpha Music', 'Beta Press'] as $i => $name) {
    $pub[] = $add('tblPublishers', ['Name' => $name, 'Slug' => 'pub-' . $i]);
}
$holder = static fn(string $song, int $p) => $add('tblSongCopyrightHolders', ['SongId' => $song, 'PublisherId' => $pub[$p], 'Role' => 'holder']);
$holders = static fn(string $song): int => (int)$one("SELECT COUNT(*) FROM tblSongCopyrightHolders WHERE SongId = '{$song}'");
$other = static fn(): array => [$sec(array_replace($v1, [0 => 'one candle by the gate'])), $sec($v2, [], 2)];
$rightsPair = static function (array $going = ['Copyright' => 'Copyright 1901 Alpha']) use ($pair, $two, $other, $alt, $holder): array {
    /* One line differs, so the words are not a plain fact and the title is a question. */
    [$a, $b] = $pair($two(), $other(), [], $going);
    $alt($b, 'Lantern song');
    $holder($b, 0);
    $holder($b, 1);
    return [$a, $b];
};
foreach ([false, true] as $yes) {
    [$a, $b] = $rightsPair();
    $r = $merge($a, $b);
    $labels = implode(' / ', array_column($r['details']['ask'] ?? [], 'label'));
    chk('the copyright question names the holders', str_contains($labels, 'Alpha Music') && str_contains($labels, 'Beta Press'), $labels);
    chk('the titles question names the title', str_contains($labels, 'Lantern song'), $labels);
    chk('and the wording a yes would copy', str_contains($labels, 'Copyright 1901 Alpha'), $labels);
    $r = $merge($a, $b, $keysFor($r), $yes ? $keysFor($r) : []);
    $state = json_encode([$titles($a), $titles($b), $holders($a), $holders($b), $r]);
    if ($yes) {
        chk('yes: the title and the holders are on the kept song', $r['ok'] && $titles($a) === 'Lantern song' && $holders($a) === 2 && $holders($b) === 0, $state);
    } else {
        chk('no: the title stays on the removed copy', $r['ok'] && $titles($a) === '' && $titles($b) === 'Lantern song', $state);
        chk('no: the holders stay on the removed copy', $holders($a) === 0 && $holders($b) === 2 && (string)$value($a, 'CopyrightHolder') === '', $state);
        chk('and both are listed by name', $listed($r, 'Copyright (holders: Alpha Music, Beta Press)') && $listed($r, 'Alternative titles: Lantern song'), $state);
    }
}
/* A yes also copies the years, so the question says them. */
[$a, $b] = $rightsPair(['CopyrightYears' => '1887']);
$labels = implode(' / ', array_column($merge($a, $b)['details']['ask'] ?? [], 'label'));
chk('the copyright question names the years a yes would copy', str_contains($labels, 'Alpha Music') && str_contains($labels, '1887'), $labels);

/* The kept song has copyright of its own: nothing about holders moves or is written. */
require_once $web . '/includes/copyright_display.php';
$shownLine = static function (string $song) use ($db, $value): string {
    $names = array_column($db->query("SELECT p.Name FROM tblSongCopyrightHolders h JOIN tblPublishers p ON p.Id = h.PublisherId
        WHERE h.SongId = '{$song}' ORDER BY h.SortOrder, h.Id")->fetch_all(MYSQLI_ASSOC), 'Name');
    return ihymns_copyright_statement((string)$value($song, 'CopyrightYears'), (string)$value($song, 'CopyrightHolder'), (string)$value($song, 'Copyright'), $names);
};
$own = static fn(string $song): array => [$holders($song), (string)$value($song, 'CopyrightHolder'), $value($song, 'CopyrightHolderId'), $shownLine($song)];
foreach (['wording only' => [['Copyright' => 'Our own wording'], false], 'years only' => [['CopyrightYears' => '1950'], false],
    'its own holder' => [[], true]] as $what => [$keptSong, $keptHolder]) {
    [$a, $b] = $pair($two(), $two(), $keptSong, ['Copyright' => 'Copyright 1901 Alpha', 'CopyrightYears' => '1901']);
    $holder($b, 0);
    if ($keptHolder) { $holder($a, 1); }
    $before = $own($a);
    $preview = duplicateMergePreview($db, $a, $b, 1);
    $stay = implode(' / ', array_column($preview['details']['stay'], 'label'));
    chk("{$what}: the preview lists the holders, wording and years as staying", str_contains($stay, 'Copyright (holders: Alpha Music)')
        && str_contains($stay, 'Copyright 1901 Alpha') && str_contains($stay, '1901') && substr_count($stay, 'Copyright (holders') === 1, $stay);
    $r = $merge($a, $b, []);
    chk("{$what}: the kept song's holders and shown line do not change", $r['ok'] && $own($a) === $before, json_encode([$before, $own($a), $r]));
    chk("{$what}: the other holder stays on the hidden copy and is listed once", $holders($b) === 1 && $listed($r, 'Copyright (holders: Alpha Music)')
        && count(array_filter($r['leftOnRemoved'] ?? [], static fn(string $c): bool => str_starts_with($c, 'Copyright'))) === 1, json_encode($r));
}

/* Nothing asked about them: they move, as before. */
[$a, $b] = $pair($two(), $two());
$alt($b, 'Wicker lantern');
$holder($b, 0);
$r = $merge($a, $b, []);
chk('not asked: the title and holder rows move as before', $r['ok'] && $titles($a) === 'Wicker lantern' && $holders($a) === 1,
    json_encode([$r, $titles($a), $holders($a)]));

/* Two songs offer the same: the first is used, the second is listed with its value and keeps its rows. */
[$a, $b] = $rightsPair(['Copyright' => 'Copyright 1901 Alpha', 'Subtitle' => 'Evening setting']);
[, $c] = $pair($two(), $other(), [], ['Copyright' => 'Copyright 1950 Beta', 'Subtitle' => 'Another setting']);
$holder($c, 1);
$ofB = $keysFor(duplicateMergePreview($db, $a, $b, 1));
$ofC = $keysFor(duplicateMergePreview($db, $a, $c, 1));
$merge($a, $b, $ofB, $ofB);
$r = $merge($a, $c, $ofC, $ofC);
chk('the second is listed with its value', $r['ok'] && $listed($r, 'Subtitle: Another setting'), json_encode($r));
chk('and its holders, not used, stay on it', $holders($c) === 1 && $holders($a) === 2 && $listed($r, 'Copyright (holders: Beta Press)'),
    json_encode([$r, $holders($a), $holders($c)]));
/* A no stays a no when the question has gone by the time of the merge. */
[$a, $b] = $rightsPair();
$asked = $keysFor($merge($a, $b));
$db->query("UPDATE tblSongs SET Copyright = 'Their own wording' WHERE SongId = '{$a}'");
$r = $merge($a, $b, $asked, []);
$r = ($r['ok'] ?? false) ? $r : $merge($a, $b, array_merge($asked, $keysFor($r)), []);
chk('a no still holds when the question is gone', $r['ok'] && $holders($b) === 2 && $holders($a) === 0, json_encode([$r, $holders($a), $holders($b)]));

/* What is asked about, or will be copied, is not listed as staying either way. */
$stays = static fn(array $r): string => implode(' / ', array_column($r['details']['stay'] ?? [], 'label'));
[$a, $b] = $pair($two(), $two(['chords' => ['G', 'D', null, null, null, null]]), [], []);
$add('tblSongKeys', ['SongId' => $a, 'OriginalKey' => 'C']);
$add('tblSongKeys', ['SongId' => $b, 'OriginalKey' => 'G']);
foreach (['preview' => duplicateMergePreview($db, $a, $b, 1), '409' => $merge($a, $b)] as $where => $r) {
    chk("{$where}: the key and chords asked about are not listed as staying", $kinds($r) === ['chords']
        && !preg_match('/(^| \/ )Key|G - /', $stays($r)), $stays($r));
}
[$a, $b] = $pair($two(), $two(), $confirmed);
$add('tblLyricLineTranslations', ['LineId' => $lineId($b), 'LyricsId' => $lyrics($b), 'TargetLanguage' => 'cy', 'Text' => 'Un']);
$r = duplicateMergePreview($db, $a, $b, 1);
chk('preview: a translation asked about is not listed as staying', !str_contains($stays($r), 'Translation'), $stays($r));

$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
