<?php

declare(strict_types=1);

/**
 * test-search-score-overflow.php — search still works when the database thinks the songs table is empty
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: MySQL keeps its own count of the rows in a table, and it can be out of date. When it says
 * none, a full-text match score comes back endlessly large, and adding two of them is an error
 * ("DOUBLE value is out of range"), so search failed. Each score is now capped before it is added.
 *
 * DETAILED: the count is set to 0 for this test's own database only. MariaDB does not give the
 * large score, so there the database part cannot show the fault (the check of the source still
 * does). Run against MySQL to see it:
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=...;user=root;pass=" php tests/php/test-search-score-overflow.php
 *
 * Without IHYMNS_TEST_DSN the database part prints SKIP: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$fail = 0;
$pass = 0;
$ok = static function (string $what, bool $good, string $more = '') use (&$fail, &$pass): void {
    $good ? $pass++ : $fail++;
    echo ($good ? '  PASS  ' : '  FAIL  ') . $what . ($good || $more === '' ? '' : " - {$more}") . "\n";
};

/* Every score that is read or added goes through the cap; only WHERE uses a bare MATCH(). */
$source = (string)file_get_contents($web . '/includes/SongData.php');
$ok('the two-arm score caps each match before adding', !preg_match('/BOOLEAN MODE\)\s*\+\s*MATCH\(/', $source)
    && !str_contains($source, "implode(' + ', \$titleMatch)"));

if ((getenv('IHYMNS_TEST_DSN') ?: '') !== '') {
    $_SERVER['SCRIPT_FILENAME'] = 'test';
    ini_set('error_log', '/dev/null');
    $db = importTestDb('overflow');
    require_once $web . '/includes/db_mysql.php';
    require_once $web . '/includes/SongData.php';
    $GLOBALS['_mysqliConnection'] = $db;
    $db->query('ALTER TABLE tblSongs STATS_PERSISTENT=1 STATS_AUTO_RECALC=0');
    $db->query("INSERT INTO tblSongbooks (Abbreviation, Name, DisplayOrder) VALUES ('CP', 'Invented', 1)");
    $add = $db->prepare("INSERT INTO tblSongs (SongId, Number, Title, NormalizedTitle, SongbookAbbr, LyricsText, LyricsTextFolded, LyricsPublicDomain)
        VALUES (?, ?, ?, ?, 'CP', ?, ?, ?)");
    foreach ([['CP-1', 1, 'Quaggaword morning', 'quaggaword again', 1], ['CP-2', 2, 'Quiet hill', 'quaggaword tonight', 0],
              ['CP-3', 3, 'Another', 'nothing here', 1]] as [$id, $n, $title, $words, $pd]) {
        $folded = mb_strtolower($title);
        $add->bind_param('sissssi', $id, $n, $title, $folded, $words, $words, $pd);
        $add->execute();
    }
    $songs = new SongData();
    $plain = static fn(bool $lyrics): array => array_column($songs->searchSongs('quaggaword', null, 10, 0, $lyrics), 'id');
    /* Words held back from everything that is not public domain: the query in two halves. */
    $locked = static function () use ($songs): array {
        $run = new ReflectionMethod($songs, '_runFulltextSearch');
        return array_column($run->invoke($songs, '+quaggaword*', 's.Title, s.LyricsText', null, 10, 0, [], [],
            '+quaggaword*', 's.NormalizedTitle, s.LyricsTextFolded', ['level' => 'pd', 'only' => null, 'except' => []]), 'id');
    };
    $all = static function () use ($plain, $locked): array {
        $got = [];
        foreach (['titles' => fn() => $plain(false), 'lyrics' => fn() => $plain(true), 'locked' => $locked] as $name => $ask) {
            try { $got[$name] = $ask(); } catch (\mysqli_sql_exception $e) { $got[$name] = substr($e->getMessage(), 0, 40); }
        }
        return $got;
    };
    $db->query('ANALYZE TABLE tblSongs')->fetch_all();
    $before = $all();
    $ok('search finds the songs', $before['titles'] === ['CP-1'] && $before['lyrics'] !== [] && is_array($before['locked']), json_encode($before));

    $db->query("UPDATE mysql.innodb_table_stats SET n_rows = 0 WHERE database_name = '" . DB_NAME . "' AND table_name = 'tblSongs'");
    $db->query('FLUSH TABLE tblSongs');
    $after = $all();
    $server = (string)$db->query('SELECT VERSION()')->fetch_row()[0];
    $ok("with a stored row count of 0, search still works ({$server})", is_array($after['titles']) && is_array($after['lyrics']) && is_array($after['locked']), json_encode($after));
    $sorted = static fn($ids): array => is_array($ids) ? (sort($ids) ? $ids : []) : [];
    $ok('and finds the same songs', array_map($sorted, $after) === array_map($sorted, $before), json_encode($after));
} else {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
