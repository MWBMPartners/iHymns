<?php

declare(strict_types=1);

/**
 * iHymns — the backup file reader (#2375)
 * =======================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: before a restore changes anything, the backup file is cut into single
 * statements and checked. This proves the cutting is right wherever the file is
 * read in pieces, that only statements our own backups write are accepted, that
 * a short or damaged file is refused, and that a column the database fills for
 * itself can be taken out of an INSERT.
 *
 * DB-free.  php tests/php/test-db-dump-reader.php
 *
 * @see appWeb/.sql/lib/db-dump.php
 */

require dirname(__DIR__, 2) . '/appWeb/.sql/lib/db-dump.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

/** Cut a string into pieces of $size bytes. */
function parts(string $s, int $size): array
{
    return $s === '' ? [] : str_split($s, $size);
}

/** All pieces the reader gives for $text fed $size bytes at a time. */
function pieces(string $text, int $size): array
{
    return iterator_to_array(ihymnsDumpPieces(parts($text, $size)), false);
}

/** The message of the refusal, or null when the call was accepted. */
function refusal(callable $fn): ?string
{
    try { $fn(); } catch (IhymnsDumpError $e) { return $e->getMessage(); }
    return null;
}

/* One backslash, written this way so the awkward cases are easy to read. */
$bs = chr(92);

echo "cutting into statements\n";
$endsInBackslash = "INSERT INTO `t` (`a`) VALUES ('ends with a backslash {$bs}{$bs}')";
$awkward = "INSERT INTO `t` (`a`, `b`) VALUES ('it{$bs}'s; -- not a comment /* nor this */ # nor this', \"two;{$bs}\"\")";
$doubled = "INSERT INTO `t` (`a`) VALUES ('it''s; fine')";
$ticks   = "CREATE TABLE `odd;``name` (`c` int(11) COMMENT 'semi; colon') /*!50100 COMMENT 'kept;' */";
$text = "-- header; with a semicolon\n# another\nSET NAMES utf8mb4;\n/* a block; comment */\n"
      . $endsInBackslash . ";\n" . $awkward . ";\n" . $doubled . ";\n;\n" . $ticks . ";\n"
      . "SELECT 3 - -1, 4/2;\n-- End of backup\n";
$want = [
    ['comment', '-- header; with a semicolon'],
    ['comment', '# another'],
    ['sql', 'SET NAMES utf8mb4'],
    ['sql', $endsInBackslash],
    ['sql', $awkward],
    ['sql', $doubled],
    ['empty', ''],
    ['sql', $ticks],
    ['sql', 'SELECT 3 - -1, 4/2'],
    ['comment', '-- End of backup'],
];
chk('whole text in one piece', pieces($text, strlen($text)) === $want, var_export(pieces($text, strlen($text)), true));
$badSizes = [];
for ($size = 1; $size <= strlen($text); $size++) {
    if (pieces($text, $size) !== $want) { $badSizes[] = $size; }
}
chk('the same at every piece size from 1 byte up', $badSizes === [], 'wrong at ' . implode(',', array_slice($badSizes, 0, 10)));
foreach ([
    'an open quoted value'    => "INSERT INTO `t` (`a`) VALUES ('abc",
    'a lone last backslash'   => "INSERT INTO `t` (`a`) VALUES ('abc{$bs}",
    'no closing semicolon'    => 'SET NAMES utf8mb4',
    'an open block comment'   => "SET NAMES utf8mb4;\n/* abc *",
] as $label => $broken) {
    chk("refuses {$label}", refusal(static fn() => pieces($broken, 3)) !== null);
}

echo "\nwhich statements our backups write\n";
$good = [
    'SET NAMES utf8mb4' => ['set', ''],
    'SET FOREIGN_KEY_CHECKS = 0' => ['set', ''],
    "SET time_zone = '+00:00'" => ['set', ''],
    "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" => ['set', ''],
    'DROP TABLE IF EXISTS `tblA`' => ['drop_table', 'tblA'],
    'DROP VIEW IF EXISTS `v`' => ['drop_view', 'v'],
    "CREATE TABLE `tblA` (\n `a` int\n)" => ['create_table', 'tblA'],
    'CREATE ALGORITHM=UNDEFINED DEFINER=`ro``ot`@`%` SQL SECURITY DEFINER VIEW `v` AS select 1 AS `a`' => ['create_view', 'v'],
    'CREATE VIEW `v` AS select 1' => ['create_view', 'v'],
    "INSERT INTO `tblA` (`a`) VALUES\n(1)" => ['insert', 'tblA'],
];
foreach ($good as $sql => [$kind, $name]) {
    $got = ihymnsDumpClassify($sql);
    chk('accepts ' . strtok($sql, "\n"), $got !== null && $got['kind'] === $kind && $got['name'] === $name, var_export($got, true));
}
foreach ([
    'DELETE FROM `tblA`', 'DROP DATABASE `x`', 'UPDATE `tblA` SET `a` = 1', 'GRANT ALL ON *.* TO x',
    'SET GLOBAL max_connections = 1', 'SET FOREIGN_KEY_CHECKS = 0, sql_mode = 1',
    'DROP TABLE IF EXISTS `a`, `b`', 'CREATE TRIGGER t BEFORE INSERT ON a FOR EACH ROW SET @x = 1',
    'CREATE TABLE `a` LIKE `b`', "REPLACE INTO `a` (`a`) VALUES (1)",
] as $sql) {
    chk('refuses ' . $sql, ihymnsDumpClassify($sql) === null);
}

echo "\nreading an INSERT\n";
$ins = "INSERT INTO `t` (`a`, `b`, `c`) VALUES\n(NULL, '1,2)(', _binary'{$bs}0{$bs}'),x{$bs}{$bs}'),\n(-1.5e+3, '', 'it''s')";
$p = ihymnsDumpParseInsert($ins);
chk('table and columns', $p !== null && $p['table'] === 't' && $p['columns'] === ['a', 'b', 'c']);
chk('two rows of three values, each as written', $p !== null && $p['rows'] === [
    ['NULL', "'1,2)('", "_binary'{$bs}0{$bs}'),x{$bs}{$bs}'"],
    ['-1.5e+3', "''", "'it''s'"],
], var_export($p['rows'] ?? null, true));
$long = "'" . str_repeat($bs . 'n', 200000) . "'";
$p = ihymnsDumpParseInsert("INSERT INTO `t` (`a`) VALUES ({$long})");
chk('a very long value with many escapes', $p !== null && $p['rows'][0][0] === $long);
foreach ([
    'a function call'     => 'INSERT INTO `t` (`a`) VALUES (SLEEP(1))',
    'a column name'       => 'INSERT INTO `t` (`a`) VALUES (`a`)',
    'text after the rows' => 'INSERT INTO `t` (`a`) VALUES (1) ON DUPLICATE KEY UPDATE `a` = 2',
    'a select'            => 'INSERT INTO `t` (`a`) SELECT 1',
    'an unclosed row'     => 'INSERT INTO `t` (`a`) VALUES (1',
] as $label => $sql) {
    chk("refuses {$label}", ihymnsDumpParseInsert($sql) === null);
}

echo "\ntaking out columns the database fills for itself\n";
$ins = "INSERT INTO `t` (`a`, `b`, `c`) VALUES\n(1, 'x,y', 3),\n(4, NULL, 6)";
foreach (['first' => ['a'], 'middle' => ['B'], 'last' => ['c'], 'two' => ['a', 'c']] as $label => $drop) {
    $out = ihymnsDumpParseInsert(ihymnsDumpRemoveColumns($ins, $drop));
    $all = ['a' => ['1', '4'], 'b' => ["'x,y'", 'NULL'], 'c' => ['3', '6']];
    foreach ($drop as $d) { unset($all[strtolower($d)]); }
    chk("removes the {$label}", $out !== null && $out['columns'] === array_keys($all)
        && $out['rows'] === [array_column($all, 0), array_column($all, 1)]);
}
chk('leaves the statement alone when there is nothing to remove', ihymnsDumpRemoveColumns($ins, ['zz']) === $ins && ihymnsDumpRemoveColumns($ins, []) === $ins);

echo "\nthe view owner\n";
chk(
    'the owner is removed and the security setting kept',
    ihymnsDumpStripDefiner('CREATE ALGORITHM=UNDEFINED DEFINER=`ro``ot`@`%` SQL SECURITY DEFINER VIEW `v` AS select 1')
        === 'CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `v` AS select 1'
);
chk('a view without one is unchanged', ihymnsDumpStripDefiner('CREATE VIEW `v` AS select 1') === 'CREATE VIEW `v` AS select 1');

echo "\nchecking a whole file\n";
$dir = sys_get_temp_dir() . '/ihymns-dump-reader-' . getmypid();
mkdir($dir, 0700, true);
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) { unlink($f); }
    rmdir($dir);
});
$write = static function (string $name, string $body) use ($dir): string {
    file_put_contents($dir . '/' . $name, $body);
    return $dir . '/' . $name;
};

$head = "-- iHymns Database Backup\n-- Generated: 2026-12-01T10:00:00+00:00\n-- Database: x\n\n";
$body = "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n-- Table: tblA\nDROP TABLE IF EXISTS `tblA`;\n"
      . "CREATE TABLE `tblA` (\n  `a` int\n);\n\nINSERT INTO `tblA` (`a`) VALUES\n(1),\n(2);\n\n"
      . "DROP TABLE IF EXISTS `tblB`;\nCREATE TABLE `tblB` (`a` int);\n\n"
      . "DROP VIEW IF EXISTS `v`;\nCREATE VIEW `v` AS select 1;\n\n";
$old = $head . $body . "SET FOREIGN_KEY_CHECKS = 1;\n";
$new = "-- iHymns Database Backup\n-- Format: 2\n-- Generated: 2026-12-01T10:00:00+00:00\n" . $body
     . "SET FOREIGN_KEY_CHECKS = 1;\n-- Rows: tblA 2\n-- Rows: tblB 0\n-- End of backup\n";

foreach (['old.sql' => $old, 'old.sql.gz' => gzencode($old), 'new.sql' => $new, 'new.sql.gz' => gzencode($new)] as $name => $bytes) {
    $path = $write($name, $bytes);
    $info = null;
    $why = refusal(static function () use ($path, &$info) { $info = ihymnsDumpCheck($path, 7); });
    chk("accepts {$name}", $why === null, (string)$why);
    chk(
        "  …and counts it",
        $info !== null && $info['tables'] === ['tblA' => 2, 'tblB' => 0] && $info['views'] === ['v']
            && $info['takenAt'] === '2026-12-01T10:00:00+00:00' && $info['format'] === (str_starts_with($name, 'new') ? 2 : 1)
            && $info['longest'] > 20,
        var_export($info, true)
    );
}

$gz = gzencode($old);
$bad = [
    'a plain file cut short'        => ['cut.sql', substr($old, 0, (int)(strlen($old) * 0.6))],
    'a plain file cut between statements' => ['cut2.sql', substr($old, 0, strpos($old, 'DROP VIEW'))],
    'a packed file cut short'       => ['cut.sql.gz', substr($gz, 0, (int)(strlen($gz) * 0.6))],
    'a packed file missing its end' => ['cut2.sql.gz', substr($gz, 0, -4)],
    'a packed file with extra bytes' => ['more.sql.gz', $gz . 'xxxx'],
    'a damaged packed file'         => ['bad.sql.gz', substr($gz, 0, 20) . str_repeat("\xff", 40) . substr($gz, 60)],
    'a new file without its end line' => ['noend.sql', str_replace("-- End of backup\n", '', $new)],
    'a new file with a wrong row count' => ['rows.sql', str_replace('-- Rows: tblA 2', '-- Rows: tblA 3', $new)],
    'a new file with a missing count'   => ['rows2.sql', str_replace("-- Rows: tblB 0\n", '', $new)],
    'an unknown statement'          => ['odd.sql', str_replace('SET NAMES utf8mb4;', "SET NAMES utf8mb4;\nDELETE FROM `tblA`;", $old)],
    'a wrong value count'           => ['count.sql', str_replace("(1),\n(2)", "(1),\n(2, 3)", $old)],
    'rows for a table it never creates' => ['ghost.sql', str_replace('INSERT INTO `tblA`', 'INSERT INTO `tblZ`', $old)],
    'an empty file'                 => ['empty.sql', ''],
];
foreach ($bad as $label => [$name, $bytes]) {
    $path = $write($name, $bytes);
    chk("refuses {$label}", refusal(static fn() => ihymnsDumpCheck($path, 11)) !== null);
}
chk('refuses a file that is not there', refusal(static fn() => ihymnsDumpCheck($dir . '/none.sql')) !== null);

echo "\nviews a very old backup wrote as tables\n";
$oldFile = static function (string $middle): string {
    $path = sys_get_temp_dir() . '/ihymns-oldview-' . getmypid() . '.sql';
    file_put_contents($path, "SET FOREIGN_KEY_CHECKS = 0;\nDROP TABLE IF EXISTS `t`;\nCREATE TABLE `t` (`a` int);\n" . $middle . "SET FOREIGN_KEY_CHECKS = 1;\n");
    return $path;
};
$asTable = "DROP TABLE IF EXISTS `v`;\n;\n\nINSERT INTO `v` (`a`) VALUES ('1');\nINSERT INTO `v` (`a`) VALUES ('2');\n";
$path = $oldFile($asTable);
$got = ihymnsDumpCheck($path);
chk('its rows are left out and counted', $got['skipped'] === ['v' => 2] && $got['tables'] === ['t' => 0], var_export($got, true));
chk('rows with no empty description are still refused', str_contains((string)refusal(static fn() => ihymnsDumpCheck($oldFile("DROP TABLE IF EXISTS `v`;\nINSERT INTO `v` (`a`) VALUES ('1');\n"))), 'never creates'));
chk('an empty description for another name does not count', str_contains((string)refusal(static fn() => ihymnsDumpCheck($oldFile("DROP TABLE IF EXISTS `w`;\n;\nINSERT INTO `v` (`a`) VALUES ('1');\n"))), 'never creates'));
unlink($path);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
