<?php
/**
 * test-lyrics-ingest-title-match.php — sent-in lyrics (#2461, D-190, D-192)
 * =========================================================================
 *
 * A title alone never attaches sent-in lyrics to a song, and no program may
 * file lyrics under the site's own source label. The real `case
 * 'lyrics_ingest'` block is cut out of api.php and run in a child process
 * against a database built from schema.sql; only the key check and the
 * response helper are stand-ins.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass=" php tests/php/test-lyrics-ingest-title-match.php
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 */

declare(strict_types=1);

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0;
function chk(string $label, bool $ok): void
{
    global $fail;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$ok) { $fail++; }
}

$api   = (string)file_get_contents($web . '/api.php');
$start = strpos($api, "case 'lyrics_ingest':");
$end   = $start === false ? false : strpos($api, "case 'missing_songs':", $start);
$end   = $end === false ? false : strrpos(substr($api, 0, $end), '/* ----');
chk('found the lyrics_ingest case in api.php', $start !== false && $end !== false);

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '' || $start === false || $end === false) {
    echo "  SKIP  no database - nothing was exercised. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail > 0 ? 1 : 0);
}
$cfg = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) {
    [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k !== '') { $cfg[$k] = $v; }
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db   = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], '', (int)$cfg['port']);
$name = 'ihymns_t2461_ingest_' . getmypid();
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($db, $name): void { $db->query("DROP DATABASE IF EXISTS `{$name}`"); });
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, SongCount) VALUES ('Misc','Miscellaneous',0)");

$child = tempnam(sys_get_temp_dir(), 'ingest') . '.php';
register_shutdown_function(static function () use ($child): void { @unlink($child); });
$block = str_replace('__DIR__', var_export($web, true), substr($api, $start, $end - $start));
$block = (string)preg_replace('~require_once [^;]*?api_keys\.php\';~', '', $block);
/* The command line has no request body; the same bytes are piped in instead. */
$block = str_replace("'php://input'", "'php://stdin'", $block);
file_put_contents($child, '<?php
$_SERVER["REQUEST_METHOD"] = "POST"; $_SERVER["HTTP_HOST"] = "example.test"; $_SERVER["SCRIPT_FILENAME"] = "api.php";
$_GET = json_decode((string)getenv("T_GET"), true) ?: [];
define("DB_HOST", getenv("T_HOST")); define("DB_USER", getenv("T_USER")); define("DB_PASS", (string)getenv("T_PASS"));
define("DB_NAME", getenv("T_DB")); define("DB_PORT", (int)getenv("T_PORT"));
require ' . var_export($web . '/includes/db_mysql.php', true) . ';
require_once ' . var_export($web . '/includes/activity_log.php', true) . ';
function sendJson($data, int $status = 200): void { echo "\n@@" . $status . "@@" . json_encode($data); }
function apiKeyAuthorize($db, $scope) { return ["Id" => 1, "Label" => "test"]; }
function apiKeyEnforceRateLimit($db, $key, $scope) { return true; }
function apiKeyIdempotencyKey() { return null; }
if (is_file(' . var_export($web . '/includes/webhooks.php', true) . ')) { require_once ' . var_export($web . '/includes/webhooks.php', true) . '; } else { function webhookEmit(...$a) {} }
switch ("lyrics_ingest") {
' . $block . '
}
');

/** Post to the real action. @return array{0:int,1:array} status, body */
function ingest(array|string $body, array $get = []): array
{
    global $child, $cfg, $name;
    $env = getenv() + [];
    $env = array_merge($env, ['T_HOST' => $cfg['host'], 'T_PORT' => $cfg['port'], 'T_USER' => $cfg['user'],
        'T_PASS' => $cfg['pass'], 'T_DB' => $name, 'T_GET' => (string)json_encode($get)]);
    $p = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $child],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
    fwrite($pipes[0], is_string($body) ? $body : (string)json_encode($body));
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($p);
    if (!preg_match('/@@(\d+)@@(.*)\z/s', $out, $m)) {
        return [0, ['raw' => $out]];
    }
    return [(int)$m[1], (array)json_decode($m[2], true)];
}
function ttml(array $lines): string
{
    $p = '';
    foreach ($lines as $i => $l) {
        $p .= '<p begin="' . $i . '.000" end="' . $i . '.900">' . htmlspecialchars($l, ENT_XML1) . '</p>';
    }
    return '<tt xmlns="http://www.w3.org/ns/ttml"><body><div>' . $p . '</div></body></tt>';
}

require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/lyrics_ingest.php';
/** A song already on the site, with these words (none => no words). */
function seed(string $id, string $title, array $lines, string $artist = ''): void
{
    global $db;
    static $n = 0;
    $n++;
    $text = implode("\n", $lines);
    $st = $db->prepare("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, LyricsText, Verified) VALUES (?, NULL, ?, 'Misc', ?, 1)");
    $st->bind_param('sss', $id, $title, $text);
    $st->execute();
    if ($lines !== []) {
        lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $lines, 'chords' => ['G']]]);
    }
    if ($artist !== '') {
        $st = $db->prepare('INSERT INTO tblSongArtists (SongId, Name, SortOrder) VALUES (?, ?, 0)');
        $st->bind_param('ss', $id, $artist);
        $st->execute();
    }
}
function one(string $sql): string
{
    global $db;
    return (string)($db->query($sql)->fetch_row()[0] ?? '');
}
function snapshot(): string
{
    return implode('/', array_map(static fn($t) => one("SELECT COUNT(*) FROM {$t}"),
        ['tblSongs', 'tblLyrics', 'tblLyricLines', 'tblLyricWords', 'tblSongArtists']));
}
function lines(string $id): string
{
    return one("SELECT CONCAT_WS('#', GROUP_CONCAT(l.Id ORDER BY l.SortOrder), GROUP_CONCAT(l.LineText ORDER BY l.SortOrder), GROUP_CONCAT(IFNULL(l.ChordsJson,'-')))
                  FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId WHERE y.SongId = '{$id}' AND y.Source = 'ihymns'");
}

$words = ['Morning light, the day is new,', "We're singing on the hill."];
seed('Seed-0001', 'Morning Light', $words);
$before = lines('Seed-0001');

echo "\n1. same title, different words\n";
[$code, $r] = ingest(['title' => 'Morning Light', 'ttml' => ttml(['Another song entirely'])]);
$sep = (string)($r['songId'] ?? '');
chk('a separate song is made', $code === 200 && $sep !== '' && $sep !== 'Seed-0001' && ($r['created'] ?? null) === true && ($r['matched'] ?? null) === false);
chk('the answer says why', ($r['notAttachedReason'] ?? '') === 'words_differ');
chk('it is marked unverified', one("SELECT Verified FROM tblSongs WHERE SongId = '{$sep}'") === '0');
chk('the existing song keeps its words and chords', lines('Seed-0001') === $before);
chk('nothing was added to the existing song', one("SELECT COUNT(*) FROM tblLyrics WHERE SongId = 'Seed-0001'") === '1');

echo "\n2. sent again: it joins the separate song, not a third one\n";
[$code, $r] = ingest(['title' => 'Morning Light', 'ttml' => ttml(['Another song entirely'])]);
chk('attached to the separate song', $code === 200 && ($r['songId'] ?? '') === $sep && ($r['matched'] ?? null) === true && ($r['notAttachedReason'] ?? null) === null);

echo "\n3. same words, different capitals, punctuation, spacing and line breaks\n";
[$code, $r] = ingest(['title' => 'morning light!', 'ttml' => ttml(['MORNING LIGHT the day is new', 'were  singing', 'on the hill'])]);
chk('attached to the existing song', $code === 200 && ($r['songId'] ?? '') === 'Seed-0001' && ($r['matched'] ?? null) === true);
chk('its own words are untouched', lines('Seed-0001') === $before);

echo "\n4. the existing song has no words; incoming has no words\n";
seed('Seed-0100', 'Silent Tune', []);
[$code, $r] = ingest(['title' => 'Silent Tune', 'ttml' => ttml(['Some words'])]);
chk('existing without words: separate song', $code === 200 && ($r['created'] ?? null) === true && ($r['notAttachedReason'] ?? '') === 'no_words');
seed('Seed-0101', 'Wordless Send', ['Real words here']);
[$code, $r] = ingest(['title' => 'Wordless Send', 'ttml' => ttml(['...'])]);
chk('nothing to compare: separate song', $code === 200 && ($r['created'] ?? null) === true && ($r['notAttachedReason'] ?? '') === 'no_words');

echo "\n5. accents and vowel marks count\n";
seed('Seed-0110', 'Marks', ['की']);
[$code, $r] = ingest(['title' => 'Marks', 'ttml' => ttml(['कि'])]);
chk('a different vowel mark is a different word', ($r['created'] ?? null) === true && ($r['notAttachedReason'] ?? '') === 'words_differ');

echo "\n6. several songs with the same title\n";
seed('Seed-0200', 'Twice Over', ['Same words'], 'Ann Archer');
seed('Seed-0201', 'Twice Over', ['Same words'], 'Ben Baker');
seed('Seed-0202', 'Twice Over', ['Other words']);
[$code, $r] = ingest(['title' => 'Twice Over', 'artist' => 'Ben Baker', 'ttml' => ttml(['Same words'])]);
chk('the artist picks between the two with these words', ($r['songId'] ?? '') === 'Seed-0201' && ($r['matched'] ?? null) === true);
[$code, $r] = ingest(['title' => 'Twice Over', 'ttml' => ttml(['Same words'])]);
chk('no way to choose: separate song', ($r['created'] ?? null) === true && ($r['notAttachedReason'] ?? '') === 'several_songs');

echo "\n6b. one title exact, another differing only in punctuation\n";
seed('Seed-0210', 'Hill Song', ['Unrelated words here']);
seed('Seed-0211', 'Hill song!', ['Climbing to the top']);
[$code, $r] = ingest(['title' => 'Hill Song', 'ttml' => ttml(['Climbing to the top'])]);
chk('the song with these words is found', ($r['songId'] ?? '') === 'Seed-0211' && ($r['matched'] ?? null) === true);

echo "\n6c. two titles differ only in punctuation and have the same words: sending again makes no more songs\n";
seed('Seed-0220', 'Deep Well', ['Draw the water up']);
seed('Seed-0221', 'Deep well!', ['Draw the water up']);
$n = one('SELECT COUNT(*) FROM tblSongs');
[$code, $r] = ingest(['title' => 'Deep Well', 'ttml' => ttml(['Draw the water up'])]);
[$code, $r2] = ingest(['title' => 'Deep Well', 'ttml' => ttml(['Draw the water up'])]);
chk('sent twice with an exact title: that song both times, none made', ($r['songId'] ?? '') === 'Seed-0220' && ($r2['songId'] ?? '') === 'Seed-0220' && one('SELECT COUNT(*) FROM tblSongs') === $n);
[$code, $r] = ingest(['title' => 'Deep Well?', 'ttml' => ttml(['Draw the water up'])]);
$made = (string)($r['songId'] ?? '');
[$code, $r2] = ingest(['title' => 'Deep Well?', 'ttml' => ttml(['Draw the water up'])]);
chk('sent twice with neither exact title: at most one made, then reused', ($r2['songId'] ?? '') === $made && ($r2['created'] ?? null) === false && (int)one('SELECT COUNT(*) FROM tblSongs') === (int)$n + 1);

echo "\n6d. several songs tie: a re-send reuses the song an earlier send made (#2567)\n";
/** Send the same thing three times; the songs it landed on. */
function thrice(string $title, array $words, array $extra = []): array
{
    $got = [];
    for ($i = 0; $i < 3; $i++) {
        [, $r] = ingest(['title' => $title, 'ttml' => ttml($words)] + $extra);
        $got[] = $r + ['songId' => '', 'created' => null, 'matched' => null];
    }
    return $got;
}
/** One song made by the first send, and both later sends joined it. */
function oneMade(array $got, string $countBefore): bool
{
    [$a, $b, $c] = $got;
    return $a['created'] === true && $a['songId'] !== ''
        && $b['songId'] === $a['songId'] && $b['created'] === false && $b['matched'] === true
        && $c['songId'] === $a['songId'] && $c['created'] === false
        && (int)one('SELECT COUNT(*) FROM tblSongs') === (int)$countBefore + 1;
}
foreach ([
    'two identical exact titles' => ['Still Water', 'Still Water', 'Still Water'],
    'titles differing by capitals' => ['Green Valley', 'GREEN VALLEY', 'Green valley'],
    'titles differing by accents' => ['Café Hymn', 'Cafe Hymn', 'Cafe Hymn'],
] as $what => [$first, $second, $sent]) {
    $w = ['The same words for ' . $what];
    $k = substr(md5($what), 0, 4);
    seed("T{$k}-1", $first, $w);
    seed("T{$k}-2", $second, $w);
    $n = one('SELECT COUNT(*) FROM tblSongs');
    $got = thrice($sent, $w);
    chk("{$what}: one song made in three sends", oneMade($got, $n) && ($got[0]['notAttachedReason'] ?? '') === 'several_songs');
    chk("{$what}: the tied songs gained nothing", one("SELECT COUNT(*) FROM tblLyrics WHERE SongId LIKE 'T{$k}-%' AND Source <> 'ihymns'") === '0');
}
$made = one("SELECT EntityId FROM tblActivityLog WHERE Action = 'lyrics.ingest' ORDER BY Id DESC LIMIT 1");
$other = thrice('Café Hymn', ['Quite other words for this one']);
chk('different words never join it', $other[0]['songId'] !== $made && $other[0]['songId'] !== '');

/* Only a song this kind of send made, still unverified, may be reused. */
$w = ['Lanterns on the water'];
seed('Lamp-1', 'Lanterns', $w);
seed('Lamp-2', 'Lanterns', $w);
seed('Lamp-3', 'Lanterns', $w);
$db->query("UPDATE tblSongs SET Verified = 0 WHERE SongId = 'Lamp-3'");
[, $r] = ingest(['songId' => 'Lamp-3', 'ttml' => ttml($w)]);
$n = one('SELECT COUNT(*) FROM tblSongs');
$got = thrice('Lanterns', $w);
chk('an unverified song no send made is not taken over, even after lyrics were sent to it by id', oneMade($got, $n) && $got[0]['songId'] !== 'Lamp-3');
$mine = (string)$got[0]['songId'];
$db->query("UPDATE tblSongs SET Verified = 1 WHERE SongId = '{$mine}'");
$n = one('SELECT COUNT(*) FROM tblSongs');
$got = thrice('Lanterns', $w);
chk('once verified it is no longer reused: one new song, then that one', oneMade($got, $n) && $got[0]['songId'] !== $mine);
$mine = (string)$got[0]['songId'];
/* A record older than the song belongs to an earlier song that had the same id. */
$db->query("UPDATE tblSongs SET CreatedAt = CURRENT_TIMESTAMP + INTERVAL 1 DAY WHERE SongId = '{$mine}'");
[, $r] = ingest(['title' => 'Lanterns', 'ttml' => ttml($w)]);
chk('a record older than the song does not count', ($r['songId'] ?? '') !== $mine && ($r['created'] ?? null) === true);

/* Two named artists who disagree: each settles on a song of their own. */
$w = ['Rope and tide'];
seed('Quay-1', 'Quayside', $w, 'Ann Archer');
seed('Quay-2', 'Quayside', $w, 'Ben Baker');
$n = one('SELECT COUNT(*) FROM tblSongs');
$cat = thrice('Quayside', $w, ['artist' => 'Cat Cole']);
chk('a third artist: one song made in three sends', oneMade($cat, $n));
$n = one('SELECT COUNT(*) FROM tblSongs');
$dan = thrice('Quayside', $w, ['artist' => 'Dan Dyer']);
chk("a fourth artist does not get the third artist's song: one of their own", oneMade($dan, $n) && $dan[0]['songId'] !== $cat[0]['songId']);
[, $r] = ingest(['title' => 'Quayside', 'artist' => 'Cat Cole', 'ttml' => ttml($w)]);
chk('and the third artist still lands on theirs', ($r['songId'] ?? '') === $cat[0]['songId']);
/* An earlier song that names no artist is open to a send that does. */
seed('Moor-1', 'Moorland', $w);
seed('Moor-2', 'Moorland', $w);
[, $first] = ingest(['title' => 'Moorland', 'ttml' => ttml($w)]);
[, $r] = ingest(['title' => 'Moorland', 'artist' => 'Cat Cole', 'ttml' => ttml($w)]);
chk('an earlier song naming no artist is reused', ($r['songId'] ?? '') === ($first['songId'] ?? '-') && ($r['created'] ?? null) === false);

/* The artist can be on a song only the wider search finds. */
seed('Bell-1', 'Harbour Bell', $w, 'Ann Archer');
seed('Bell-2', 'Harbour Bell', $w, 'Ben Baker');
seed('Bell-3', 'Harbour bell!', $w, 'Cat Cole');
$n = one('SELECT COUNT(*) FROM tblSongs');
[, $r] = ingest(['title' => 'Harbour Bell', 'artist' => 'Cat Cole', 'ttml' => ttml($w)]);
chk('the artist also picks among the wider titles', ($r['songId'] ?? '') === 'Bell-3' && one('SELECT COUNT(*) FROM tblSongs') === $n);

/* A removed earlier-sent song: reused, stays removed, and a visible one comes first. */
$w = ['Smoke above the chimneys'];
seed('Hearth-1', 'Hearth', $w);
seed('Hearth-2', 'Hearth', $w);
$send = static fn(): string => (string)(ingest(['title' => 'Hearth', 'ttml' => ttml(['Smoke above the chimneys'])])[1]['songId'] ?? '');
$older = $send();
$db->query("UPDATE tblSongs SET Verified = 1 WHERE SongId = '{$older}'");
$newer = $send();
$db->query("UPDATE tblSongs SET Verified = 0, IsDeleted = 1 WHERE SongId = '{$older}'");
$n = one('SELECT COUNT(*) FROM tblSongs');
chk('a visible earlier-sent song is preferred to an older removed one', $newer !== $older && $send() === $newer);
$db->query("UPDATE tblSongs SET IsDeleted = 1 WHERE SongId = '{$newer}'");
chk('a removed one is reused, none made', $send() === $older && one('SELECT COUNT(*) FROM tblSongs') === $n);
chk('and stays removed', one("SELECT IsDeleted FROM tblSongs WHERE SongId = '{$older}'") === '1');

echo "\n7. words that cannot be read\n";
$bare = $name . '_bare';
$db->query("CREATE DATABASE `{$bare}`");
$other = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $bare, (int)$cfg['port']);
ini_set('error_log', '/dev/null');
chk('reported as unreadable, never as empty or equal', function_exists('lyricsIngest_existingWords') && lyricsIngest_existingWords($other, 'Seed-0001') === null);
$db->query("DROP DATABASE `{$bare}`");

echo "\n8. song id and ISRC still attach whatever the words\n";
[$code, $r] = ingest(['songId' => 'Seed-0101', 'ttml' => ttml(['Quite different'])]);
chk('by song id', $code === 200 && ($r['songId'] ?? '') === 'Seed-0101' && ($r['matched'] ?? null) === true);
$db->query("UPDATE tblSongs SET Isrc = 'GBAAA2600001' WHERE SongId = 'Seed-0001'");
[$code, $r] = ingest(['title' => 'Anything', 'isrc' => 'GB-AAA-26-00001', 'ttml' => ttml(['Quite different'])]);
chk('by ISRC', $code === 200 && ($r['songId'] ?? '') === 'Seed-0001' && ($r['matched'] ?? null) === true);

echo "\n9. the site's own source label is refused and nothing is written\n";
$labels = ['ihymns', 'iHymns', 'IHYMNS', ' ihymns ', 'ihymns   ', "ihymns\t", "ihymns\n", "ihymns\u{00A0}", "ｉｈｙｍｎｓ", 'íhymns', "ihy\u{00AD}mns", "ihy\u{200B}mns", "ihymns\0", str_repeat(' ', 100) . 'ihymns'];
foreach ($labels as $label) {
    $snap = snapshot();
    $kept = lines('Seed-0001');
    [$code, $r] = ingest(['songId' => 'Seed-0001', 'source' => $label, 'ttml' => ttml(['Overwrite'])]);
    chk('refused ' . json_encode($label), $code === 422 && ($r['reason'] ?? '') === 'source_not_allowed' && snapshot() === $snap && lines('Seed-0001') === $kept);
}
$snap = snapshot();
[$code, $r] = ingest(['title' => 'A Brand New Title', 'source' => 'iHymns', 'ttml' => ttml(['Words'])]);
chk('refused before a new song is made', $code === 422 && snapshot() === $snap);
[$code, $r] = ingest(ttml(['Overwrite']), ['songId' => 'Seed-0001', 'source' => 'Ihymns']);
chk('refused in the raw TTML form too', $code === 422 && snapshot() === $snap);
$threw = false;
try {
    lyricsIngest_writeToDb($db, 'Seed-0001', lyricsIngest_parseTtml(ttml(['Overwrite'])), ['source' => 'IHymns']);
} catch (\RuntimeException $e) { $threw = true; }
chk('the writer itself refuses it', $threw && snapshot() === $snap);
[$code, $r] = ingest(['songId' => 'Seed-0101', 'source' => 'partner-app 2.0', 'ttml' => ttml(['Fine'])]);
chk('an ordinary label is accepted', $code === 200);

echo "\n10. every one-character variant the database treats as 'ihymns' is refused\n";
$coll = one("SELECT COLLATION_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblLyrics' AND COLUMN_NAME = 'Source'");
$db->query("CREATE TABLE t_labels (v VARCHAR(100) CHARACTER SET utf8mb4 COLLATE {$coll} NOT NULL)");
$batch = [];
$flush = static function () use (&$batch, $db): void {
    if ($batch !== []) { $db->query('INSERT INTO t_labels (v) VALUES ' . implode(',', $batch)); $batch = []; }
};
foreach ([[0, 0xD7FF], [0xE000, 0xFFFF], [0x1D400, 0x1D7FF], [0x1F100, 0x1F1FF], [0xE0000, 0xE007F]] as [$from, $to]) {
    for ($cp = $from; $cp <= $to; $cp++) {
        $c = mb_chr($cp, 'UTF-8');
        foreach ([$c . 'ihymns', 'ihymns' . $c, 'ihy' . $c . 'mns', $c . 'hymns', 'ihy' . $c . 'ns', 'ihymn' . $c] as $v) {
            $batch[] = "('" . $db->real_escape_string($v) . "')";
        }
        if (count($batch) >= 6000) { $flush(); }
    }
}
$flush();
$same = $db->query("SELECT v FROM t_labels WHERE v = 'ihymns'")->fetch_all();
$slipped = array_filter(array_column($same, 0), static fn($v) => !function_exists('lyricsIngest_sourceRefusal') || lyricsIngest_sourceRefusal($v) === null);
chk('the database finds variants to refuse (' . count($same) . ' under ' . $coll . ')', count($same) > 100);
chk('none of them gets through (' . count($slipped) . ' did)', $slipped === []);

echo $fail > 0 ? "\nFAILED: {$fail}\n" : "\nAll passed.\n";
exit($fail > 0 ? 1 : 0);
