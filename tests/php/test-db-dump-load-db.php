<?php

declare(strict_types=1);

/**
 * iHymns — loading a backup while the site is in use (#2375)
 * ==========================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: while a restore is putting rows back, a visitor's page view can write a
 * row of its own into a table that has just been made. That must not make the
 * restore fail.
 *
 * The "visitor" is a second database connection that writes at chosen moments of
 * the load: straight after a table is made, and between two batches of its rows.
 * Without IHYMNS_TEST_DSN it prints NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-db-dump-load-db.php
 *
 * @see appWeb/.sql/lib/db-dump.php ihymnsDumpLoad()
 */

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }

require_once dirname(__DIR__, 2) . '/appWeb/.sql/lib/db-dump.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$dbName = 'ihymns_t2375_load_' . getmypid();
$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4");
$file = sys_get_temp_dir() . '/ihymns-load-' . getmypid() . '.sql';
register_shutdown_function(static function () use ($admin, $dbName, $file): void {
    $admin->query("DROP DATABASE IF EXISTS `{$dbName}`");
    if (is_file($file)) { unlink($file); }
});

/** A connection that tells us each time it has run a statement. */
final class WatchedConnection extends mysqli
{
    public ?\Closure $after = null;

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        $result = parent::query($query, $result_mode);
        if ($this->after !== null) { ($this->after)($query); }
        return $result;
    }
}

file_put_contents($file, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n"
    . "DROP TABLE IF EXISTS `counter`;\n"
    . "CREATE TABLE `counter` (`Id` int unsigned AUTO_INCREMENT PRIMARY KEY, `Name` varchar(20) NOT NULL, UNIQUE KEY (`Name`)) ENGINE=InnoDB;\n"
    . "INSERT INTO `counter` (`Id`, `Name`) VALUES ('1', 'a'), ('2', 'b');\n"
    . "INSERT INTO `counter` (`Id`, `Name`) VALUES ('3', 'c');\n"
    . "SET FOREIGN_KEY_CHECKS = 1;\n");

$rows = static function () use ($admin, $dbName): string {
    return implode(' ', array_map(static fn($r) => $r[0] . '=' . $r[1],
        $admin->query("SELECT `Id`, `Name` FROM `{$dbName}`.`counter` ORDER BY `Id`")->fetch_all()));
};

foreach (['REPEATABLE-READ', 'READ-COMMITTED'] as $isolation) {
    echo "server's usual setting: {$isolation}\n";
    $visitor = new mysqli($o['host'], $o['user'], $o['pass'], $dbName, (int)$o['port']);
    $visitor->query('SET SESSION innodb_lock_wait_timeout = 1');
    $db = new WatchedConnection($o['host'], $o['user'], $o['pass'], $dbName, (int)$o['port']);
    $db->query("SET SESSION TRANSACTION ISOLATION LEVEL " . str_replace('-', ' ', $isolation));
    $made = false; $batches = 0; $early = 'not tried'; $middle = 'not tried';
    $db->after = static function (string $sql) use ($visitor, &$made, &$batches, &$early, &$middle): void {
        if (!$made && str_starts_with($sql, 'CREATE TABLE')) {
            $made = true;
            /* The id the file's own first row uses. */
            $visitor->query("INSERT INTO `counter` (`Id`, `Name`) VALUES (1, 'visitor')");
            $early = 'written';
        } elseif (str_starts_with($sql, 'INSERT INTO') && ++$batches === 1) {
            try {
                $visitor->query("INSERT INTO `counter` (`Name`) VALUES ('c')");
                $middle = 'written';
            } catch (mysqli_sql_exception $e) {
                $middle = 'made to wait';
            }
        }
    };
    $why = '';
    try { ihymnsDumpLoad($db, $file); } catch (\Throwable $e) { $why = $e->getMessage(); }
    chk('a row written as soon as the table is made does not stop the load', $early === 'written' && $why === '', $early . ' ' . $why);
    chk('a visitor cannot write between two batches of rows', $middle === 'made to wait', $middle);
    chk('the table ends up as the file has it', $why === '' && $rows() === '1=a 2=b 3=c', $why === '' ? $rows() : '');
    $db->after = null;
    $db->close();
    $visitor->close();
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
