<?php

declare(strict_types=1);

/**
 * iHymns — saving a Scan Import run, on a real database (#1766)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: the two splitters cut a book differently, so saving a run from one must
 * replace the unreviewed rows from the other, never sit beside them. A silly
 * long line must be shortened, not stop the whole save.
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0: NOT RUN.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3306;user=root;pass=x" php tests/php/test-ia-persist-run-db.php
 */

$failures = 0;
function check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) { $failures++; }
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$part = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $pair) {
    [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
    $part[trim($k)] = $v;
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($part['host'], $part['user'], $part['pass'], '', (int)$part['port']);
if ($db->connect_errno) {
    echo "  SKIP  cannot connect - NOT RUN.\n";
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db->set_charset('utf8mb4');
$name = 'ihymns_ia_persist_' . getmypid();
$db->query("CREATE DATABASE `$name`");
register_shutdown_function(static function () use ($db, $name): void { $db->query("DROP DATABASE IF EXISTS `$name`"); });
$db->select_db($name);
/* Strict mode, so an over-long value is an error as it is on the live server. */
$db->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");

$repo = dirname(__DIR__, 2) . '/appWeb';
require_once $repo . '/public_html/includes/ia_reconcile.php';
preg_match('/CREATE TABLE IF NOT EXISTS tblIaImportCandidates.*?;\s*\n\n/s', (string)file_get_contents($repo . '/.sql/schema.sql'), $m);
$db->query($m[0]);

$row = static fn(int $i, string $title): array => [
    'index' => $i, 'headingNumber' => (string)($i + 1), 'pageGuess' => 1, 'rawTitle' => $title,
    'firstLine' => "opening line of $title", 'bodyExcerpt' => 'body', 'lineStart' => 0, 'lineEnd' => 4, 'verdict' => 'gap',
];
$titles = static function () use ($db): array {
    return array_column($db->query('SELECT RawTitle FROM tblIaImportCandidates ORDER BY RawTitle')->fetch_all(MYSQLI_ASSOC), 'RawTitle');
};

$textRun   = iaRecRunSha('the same text', IA_REC_TEXT_SPLITTER);
$layoutRun = iaRecRunSha('the same text', IA_LAYOUT_SPLITTER);
check('a plain-text run saves', iaRecPersistRun($db, 'some-book', 'MP', $textRun, [$row(0, 'SHARED HYMN'), $row(1, 'STRAY PIECE')]));
check('a word-position run of the same text saves', iaRecPersistRun($db, 'some-book', 'MP', $layoutRun, [$row(0, 'SHARED HYMN'), $row(1, 'SECOND HYMN')]));
check('the other splitter\'s unreviewed rows are gone', $titles() === ['SECOND HYMN', 'SHARED HYMN']);

$long = $row(0, str_repeat('VERY LONG TITLE ', 60));
$long['firstLine'] = str_repeat('hello there friend ', 60);
$long['headingNumber'] = str_repeat('9', 40);
check('over-long lines are shortened, not a failed save',
    iaRecPersistRun($db, 'some-book', 'MP', $layoutRun, [$long]));
$saved = $db->query("SELECT CHAR_LENGTH(RawTitle) t, CHAR_LENGTH(FirstLine) f, CHAR_LENGTH(HeadingNumber) h
    FROM tblIaImportCandidates WHERE RawTitle LIKE 'VERY%'")->fetch_assoc();
check('…to what the columns hold', $saved !== null && (int)$saved['t'] === 500 && (int)$saved['f'] === 500 && (int)$saved['h'] === 20);

/* Two pieces with the same title and first line are two rows (#2458). */
$db->query('DELETE FROM tblIaImportCandidates');
$twins = [$row(0, 'TWICE PRINTED'), $row(1, 'TWICE PRINTED'), $row(2, 'ONCE ONLY')];
check('two identical pieces give two rows', iaRecPersistRun($db, 'some-book', 'MP', $textRun, $twins)
    && $titles() === ['ONCE ONLY', 'TWICE PRINTED', 'TWICE PRINTED']);
$ids = static fn(): array => array_column($db->query('SELECT Id FROM tblIaImportCandidates ORDER BY SegmentIndex')->fetch_all(MYSQLI_ASSOC), 'Id');
$before = $ids();
check('running again still gives the same two', iaRecPersistRun($db, 'some-book', 'MP', $textRun, $twins) && $ids() === $before);
$plain = hash('sha256', ihymns_normalize_title('TWICE PRINTED') . "\n" . ihymns_sim_normalise('opening line of TWICE PRINTED'));
$first = $db->query('SELECT SegmentFingerprint f FROM tblIaImportCandidates WHERE SegmentIndex = 0')->fetch_assoc();
check('the first keeps the fingerprint it always had', $first !== null && $first['f'] === $plain);
$db->query("UPDATE tblIaImportCandidates SET ReviewState = 'dismissed' WHERE SegmentIndex = 0");
iaRecPersistRun($db, 'some-book', 'MP', $layoutRun, $twins);
$states = array_column($db->query('SELECT ReviewState FROM tblIaImportCandidates ORDER BY SegmentIndex')->fetch_all(MYSQLI_ASSOC), 'ReviewState');
check('a reviewed first row keeps its review', $states === ['dismissed', 'none', 'none']);

echo "\n" . ($failures === 0 ? "All checks passed.\n" : "$failures check(s) FAILED.\n");
exit($failures === 0 ? 0 : 1);
