<?php

declare(strict_types=1);

/**
 * iHymns — a merge loses no row (#2508, D-238)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: two made-up copies of a hymn are given a row in every table that hangs off
 * a song, then merged. Afterwards every one of those rows must still be there, and
 * every link to a line, a section, a words version or a running order must belong
 * to the same song as the row that holds it.
 *
 * DETAILED: the tables are worked out from the database built from schema.sql
 * (anything that links to tblSongs, directly or through another such table, plus
 * the song columns with no database link). A table this test cannot fill FAILS, so
 * a new table is noticed. Two runs: the kept song with words of its own, and with
 * none (so the words move across).
 *
 * Without IHYMNS_TEST_DSN it prints SKIP loudly: NOT RUN.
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
define('IHYMNS_DATA_SHARE_DIR', sys_get_temp_dir() . '/ihymns-dup-merge-nothing-lost-' . getmypid());
mkdir(IHYMNS_DATA_SHARE_DIR, 0700);
register_shutdown_function(static function (): void { @rmdir(IHYMNS_DATA_SHARE_DIR); });
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t2508_nothing'); define('DB_CHARSET', 'utf8mb4'); define('DB_PREFIX', '');
$_SERVER = ['HTTP_HOST' => 'example.test', 'SCRIPT_FILENAME' => 'test'] + $_SERVER;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

function freshDatabase(string $repo): mysqli
{
    $db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
    $db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db->select_db(DB_NAME);
    $db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
    do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
    $db->close();
    require_once $repo . '/appWeb/public_html/includes/db_mysql.php';
    return getDbMysqli();
}

$db = freshDatabase($repo);
require_once $web . '/includes/lyric_lines_sync.php';
require_once $web . '/includes/duplicate_song_admin.php';
require_once $web . '/manage/includes/auth.php';

$rows = static fn(string $sql): array => $db->query($sql)->fetch_all(MYSQLI_ASSOC);
$one = static fn(string $sql): mixed => $db->query($sql)->fetch_row()[0] ?? null;

/* ---- what hangs off a song ---- */
$columns = [];
foreach ($rows("SELECT TABLE_NAME t, COLUMN_NAME c, DATA_TYPE ty, IS_NULLABLE n, COLUMN_DEFAULT d, EXTRA e,
        CHARACTER_MAXIMUM_LENGTH len, COLUMN_TYPE ct, GENERATION_EXPRESSION g
        FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION") as $c) {
    $columns[$c['t']][$c['c']] = $c;
}
$links = [];   /* table => column => [parent, parentColumn] */
foreach ($rows("SELECT TABLE_NAME t, COLUMN_NAME c, REFERENCED_TABLE_NAME p, REFERENCED_COLUMN_NAME pc
        FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL") as $k) {
    $links[$k['t']][$k['c']] = [$k['p'], $k['pc']];
}
$reach = ['tblSongs' => true];
do {
    $before = count($reach);
    foreach ($links as $t => $cols) {
        foreach ($cols as [$p]) { if (isset($reach[$p])) { $reach[$t] = true; } }
    }
} while (count($reach) > $before);
/* Song columns with no database link (the merge's own lists name them). */
foreach (DUPLICATE_SONG_MERGE_SOFT_REFS as $t => $_) { $reach[$t] = true; }
foreach (['tblSongDetailBatches', 'tblSongDetailBatchItems', 'tblSongDetailDifferences', 'tblSongLinkAnswers',
          'tblContentRestrictions', 'tblLiveFollowSessions', 'tblSongUsageEvents'] as $t) { $reach[$t] = true; }
unset($reach['tblSongs']);
/* Written by the merge or the database itself, never by a person about a song. */
unset($reach['tblSongRedirects']);

/* ---- the filler ---- */
$ctx = [];       /* song => [line, lyrics, section, arrangement, word, part] */
$seq = 0;
$parents = [];
$primaryKey = [];
foreach ($rows("SELECT TABLE_NAME t, COLUMN_NAME c FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY TABLE_NAME, ORDINAL_POSITION") as $k) {
    $primaryKey[$k['t']][] = $k['c'];
}

/* Columns that point at a song's own things, whether or not the database says so. */
$linkKind = static function (string $column): ?string {
    return match (true) {
        (bool)preg_match('~(^|Start|End|CodaStart|Lyric)LineId$~', $column) => 'line',
        in_array($column, ['LyricsId', 'IncomingLyricsId'], true) => 'lyrics',
        $column === 'ComponentId' => 'section',
        $column === 'ArrangementId' => 'arrangement',
        in_array($column, ['WordId', 'LyricWordId'], true) => 'word',
        $column === 'VocalPartId' => 'part',
        default => null,
    };
};

/** Insert one row of $table for $song. `$salt` keeps values apart where a unique key needs it. */
$insert = static function (string $table, string $song, array $set = [], string $salt = '') use (&$insert, &$ctx, &$seq, &$parents, $columns, $links, $db, $linkKind): int {
    $values = [];
    foreach ($columns[$table] as $name => $c) {
        if (array_key_exists($name, $set)) { $values[$name] = $set[$name]; continue; }
        if (str_contains((string)$c['e'], 'auto_increment') || (string)$c['g'] !== '') { continue; }
        if ($table !== 'tblSongs' && preg_match('~^(SongId|SongIdA|SourceSongId|CurrentSongId|BestSongId|ResolvedSongId|MatchSongId|KeptSongId)$~', $name)) {
            $values[$name] = $song; continue;
        }
        $kind = $linkKind($name);
        if ($kind !== null && isset($ctx[$song][$kind])) { $values[$name] = $ctx[$song][$kind]; continue; }
        if (isset($links[$table][$name])) {
            if ($c['n'] === 'YES') { continue; }
            [$p, $pc] = $links[$table][$name];
            $key = "{$p}.{$pc}" . ($salt === '' ? '' : "#{$salt}");
            if (!isset($parents[$key])) {
                $id = $insert($p, $song, [], $salt === '' ? "p{$table}" : $salt);
                $parents[$key] = $pc === 'Id' ? $id : $db->query("SELECT `{$pc}` FROM `{$p}` WHERE `Id` = {$id}")->fetch_row()[0];
            }
            $values[$name] = $parents[$key];
            continue;
        }
        if ($c['n'] === 'YES' || $c['d'] !== null || str_contains((string)$c['e'], 'DEFAULT_GENERATED')) { continue; }
        $len = (int)($c['len'] ?? 0);
        $values[$name] = match (true) {
            in_array($c['ty'], ['int', 'bigint', 'smallint', 'mediumint'], true) => $salt === '' ? 7 : ++$seq + 100,
            $c['ty'] === 'tinyint' => 1,
            $c['ty'] === 'json' || $c['ct'] === 'longtext' => '[]',
            in_array($c['ty'], ['datetime', 'timestamp'], true) => '2026-01-02 03:04:05',
            $c['ty'] === 'date' => '2026-01-02',
            in_array($c['ty'], ['decimal', 'float', 'double'], true) => 1,
            $c['ty'] === 'enum' => trim(explode(',', substr($c['ct'], 5, -1))[0], "'"),
            default => substr('v' . ($salt === '' ? '' : ++$seq) . str_repeat('x', 40), 0, $len > 0 && $len < 12 ? $len : 12),
        };
    }
    $names = implode(', ', array_map(static fn(string $n): string => "`{$n}`", array_keys($values)));
    $marks = implode(', ', array_fill(0, count($values), '?'));
    $st = $db->prepare("INSERT INTO `{$table}` ({$names}) VALUES ({$marks})");
    if ($values !== []) {
        $bound = array_values($values);
        $st->bind_param(str_repeat('s', count($bound)), ...$bound);
    }
    $st->execute();
    $id = (int)$db->insert_id;
    $st->close();
    return $id;
};

$fill = static function (string $kept, string $gone, array $going) use ($db, $insert, &$ctx, &$parents, &$seq, $reach, $columns, $primaryKey): array {
    /* Each song's own things first. */
    foreach ([$kept, $gone] as $song) {
        $line = $db->query("SELECT l.Id, l.LyricsId, l.ComponentId FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId
            WHERE y.SongId = '{$song}' ORDER BY l.Id LIMIT 1")->fetch_assoc();
        if ($line !== null) {
            $ctx[$song] = ['line' => (int)$line['Id'], 'lyrics' => (int)$line['LyricsId'], 'section' => (int)$line['ComponentId']];
        } else {
            $ctx[$song] = [];
        }
        $ctx[$song]['arrangement'] = $insert('tblSongArrangements', $song, ['Name' => 'Sunday', 'ComponentOrderJson' => '[0]']);
        $insert('tblSongArrangements', $song, ['Name' => "Only {$song}", 'ComponentOrderJson' => '[0]']);
        if (isset($ctx[$song]['lyrics'])) {
            $ctx[$song]['word'] = $insert('tblLyricWords', $song, ['LineId' => $ctx[$song]['line'], 'WordText' => 'one', 'SortOrder' => 0]);
            $ctx[$song]['part'] = $insert('tblVocalParts', $song, ['LyricsId' => $ctx[$song]['lyrics']]);
        }
    }
    $done = ['tblLyrics', 'tblLyricLines', 'tblSongComponents', 'tblSongArrangements', 'tblLyricWords', 'tblVocalParts'];
    $unfilled = [];
    foreach (array_keys($reach) as $table) {
        if (in_array($table, $done, true)) { continue; }
        foreach ([$kept, $gone] as $song) {
            /* Once with the same values for both songs (a clash where the key allows one), once with its own. */
            foreach (['', "own{$song}"] as $salt) {
                $set = [];
                if (isset($columns[$table]['EntityType'], $columns[$table]['EntityId'])) {
                    $set = ['EntityType' => 'song', 'EntityId' => $song];
                    if ($table === 'tblContentRestrictions') {
                        $set += ['RestrictionType' => 'require_licence', 'Effect' => 'allow'];
                    }
                }
                foreach (['TranslatedSongId', 'SongIdB'] as $other) {
                    if (isset($columns[$table][$other])) { $set[$other] = $salt === '' ? 'ZZZ-1' : 'ZZZ-2'; }
                }
                if ($table === 'tblUserSongMarkup') { $set += ['Kind' => 'note']; }
                $parents = [];
                try {
                    $insert($table, $song, $set, $salt);
                } catch (\mysqli_sql_exception $e) {
                    if ($e->getCode() === 1062) {
                        try { $parents = []; $insert($table, $song, $set, "again{$song}" . (++$seq)); continue; }
                        catch (\mysqli_sql_exception $e) { if ($e->getCode() === 1062) { continue; } }
                    }
                    $unfilled[$table] = $e->getMessage();
                }
            }
        }
    }
    /* Both kinds of inbox link and both ends of a pair. */
    return $unfilled;
};

$snapshot = static function () use ($reach, $primaryKey, $rows): array {
    $out = [];
    foreach (array_keys($reach) as $t) {
        $cols = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $primaryKey[$t]));
        foreach ($rows("SELECT {$cols} FROM `{$t}`") as $r) { $out[$t][implode('|', $r)] = true; }
    }
    return $out;
};

/* Links that point at another song's line, section, words or running order. */
$crossed = static function () use ($reach, $columns, $rows, $linkKind): array {
    $bad = [];
    $owner = [
        'line' => '(SELECT y.SongId FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId WHERE l.Id = t.`%s`)',
        'lyrics' => '(SELECT y.SongId FROM tblLyrics y WHERE y.Id = t.`%s`)',
        'section' => '(SELECT c.SongId FROM tblSongComponents c WHERE c.Id = t.`%s`)',
        'arrangement' => '(SELECT a.SongId FROM tblSongArrangements a WHERE a.Id = t.`%s`)',
        'word' => '(SELECT y.SongId FROM tblLyricWords w JOIN tblLyricLines l ON l.Id = w.LineId JOIN tblLyrics y ON y.Id = l.LyricsId WHERE w.Id = t.`%s`)',
        'part' => '(SELECT y.SongId FROM tblVocalParts p JOIN tblLyrics y ON y.Id = p.LyricsId WHERE p.Id = t.`%s`)',
    ];
    foreach (array_keys($reach) as $table) {
        /* Without a SongId column, every link in one row must lead to one song. */
        if (!isset($columns[$table]['SongId'])) {
            $links = array_values(array_filter(array_keys($columns[$table]), static fn(string $c): bool => isset($owner[(string)$linkKind($c)])));
            foreach (array_slice($links, 1) as $c) {
                $a = sprintf($owner[$linkKind($links[0])], $links[0]);
                $b = sprintf($owner[$linkKind($c)], $c);
                $n = (int)($rows("SELECT COUNT(*) n FROM `{$table}` t WHERE t.`{$links[0]}` IS NOT NULL AND t.`{$c}` IS NOT NULL
                    AND NOT ({$a} <=> {$b})")[0]['n'] ?? 0);
                if ($n > 0) { $bad[] = "{$table}.{$links[0]}/{$c} x{$n}"; }
            }
            continue;
        }
        foreach (array_keys($columns[$table]) as $c) {
            $kind = $linkKind($c);
            if ($kind === null || !isset($owner[$kind])) { continue; }
            $n = (int)($rows("SELECT COUNT(*) n FROM `{$table}` t WHERE t.SongId IS NOT NULL AND t.`{$c}` IS NOT NULL
                AND NOT (t.SongId <=> " . sprintf($owner[$kind], $c) . ')')[0]['n'] ?? 0);
            if ($n > 0) { $bad[] = "{$table}.{$c} x{$n}"; }
        }
    }
    $n = (int)$rows('SELECT COUNT(*) n FROM tblLyricLines l JOIN tblLyrics y ON y.Id = l.LyricsId
        WHERE l.ComponentId IS NOT NULL AND l.ComponentId > 0
          AND NOT (y.SongId <=> (SELECT c.SongId FROM tblSongComponents c WHERE c.Id = l.ComponentId))')[0]['n'];
    if ($n > 0) { $bad[] = "tblLyricLines.ComponentId x{$n}"; }
    return $bad;
};

$db->query("INSERT INTO tblUsers (Id, Username, Role, DisplayName) VALUES (1, 'chk', 'global_admin', 'chk')");
$db->query("INSERT INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('ZZZ', 'ZZZ', 0, 0)");
foreach ([1, 2] as $n) {
    $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('ZZZ-{$n}', {$n}, 'Other', 'ZZZ', 'en')");
}

$words = ['one lantern by the door', 'two kettles on the floor'];
$other = ['five pebbles in a row', 'six candles burning low'];
$next = 10;
$scenarios = [
    'both have the same words' => [$words, $words],
    'the words differ' => [$words, $other],
    'the kept song has no words' => [null, $words],
];
foreach ($scenarios as $name => [$keptLines, $goneLines]) {
    $next++;
    $ids = ["AAA-{$next}", "BBB-{$next}"];
    foreach ($ids as $i => $id) {
        $book = substr($id, 0, 3);
        $db->query("INSERT IGNORE INTO tblSongbooks (Abbreviation, Name, IsOfficial, SongCount) VALUES ('{$book}', '{$book}', 1, 0)");
        $db->query("INSERT INTO tblSongs (SongId, Number, Title, SongbookAbbr, Language) VALUES ('{$id}', {$next}, 'Wicker lantern', '{$book}', 'en')");
        $lines = $i === 0 ? $keptLines : $goneLines;
        if ($lines !== null) { lyricLinesWriteComponents($db, $id, [['type' => 'verse', 'number' => 1, 'lines' => $lines]]); }
    }
    [$kept, $gone] = $ids;
    $unfilled = $fill($kept, $gone, []);
    chk("{$name}: every table that hangs off a song was filled", $unfilled === [], json_encode($unfilled));
    chk("{$name}: nothing crossed before the merge", $crossed() === [], json_encode($crossed()));
    $before = $snapshot();
    require_once __DIR__ . '/lib/duplicate_merge_answers.php';
    $r = mergeAnswering($db, true, $kept, $gone, true, 1, true, true, null, true);
    chk("{$name}: merged", $r['ok'] === true, json_encode($r));
    $after = $snapshot();
    $lost = [];
    foreach ($before as $t => $keys) {
        /* Where the song id is part of the key, a moved row is found under the
           kept song. The count stops that hiding a row that is gone. */
        $missing = array_filter(array_keys($keys), static fn(string $k): bool => !isset($after[$t][$k]) && !isset($after[$t][str_replace($gone, $kept, $k)]));
        if ($missing !== [] || count($after[$t] ?? []) < count($keys)) { $lost[] = "{$t} " . count($keys) . '>' . count($after[$t] ?? []) . ': ' . implode(',', array_slice($missing, 0, 5)); }
    }
    chk("{$name}: every row is still there", $lost === [], implode('; ', $lost));
    chk("{$name}: no link points at another song", $crossed() === [], json_encode($crossed()));
    chk("{$name}: the other copy is still there, hidden",
        (int)$one("SELECT IsDeleted FROM tblSongs WHERE SongId = '{$gone}'") === 1
        && $one("SELECT DeletedReason FROM tblSongs WHERE SongId = '{$gone}'") === 'merged');
}

$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
