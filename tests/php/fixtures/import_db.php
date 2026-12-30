<?php

declare(strict_types=1);

/**
 * iHymns — shared set-up for the import inbox database tests (#1766)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: makes a throw-away database from schema.sql. With no database it says
 * NOT RUN loudly and stops, so a missing database never looks like a pass.
 */

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

function importTestDb(string $suffix): \mysqli
{
    $dsn = getenv('IHYMNS_TEST_DSN') ?: '';
    if ($dsn === '') {
        echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
        exit(0);
    }
    $o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
    foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
    define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
    define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t1766_' . $suffix . '_' . getmypid());
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
    $db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    register_shutdown_function(static function () use ($o): void {
        $c = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
        $c->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    });
    $db->select_db(DB_NAME);
    $db->set_charset('utf8mb4');
    /* Strict mode, so an over-long value is an error as it is on the live server. */
    $db->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
    $db->multi_query((string)file_get_contents(dirname(__DIR__, 3) . '/appWeb/.sql/schema.sql'));
    do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
    return $db;
}

function importTestDone(): never
{
    global $fail, $pass;
    echo "\n{$pass} passed, {$fail} failed\n";
    exit($fail ? 1 : 0);
}
