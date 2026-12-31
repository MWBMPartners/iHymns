<?php

declare(strict_types=1);

/**
 * iHymns — a backup really restores (#2375)
 * =========================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: make a throw-away database from schema.sql, put rows in every table,
 * back it up, damage it, restore it with the REAL scripts, and check that
 * everything came back. Then try restores that must be refused or must fail,
 * and check that nothing was lost.
 *
 * The scripts run from a temporary folder shaped like the site, with their own
 * credentials file. Without IHYMNS_TEST_DSN it prints NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-backup-restore-roundtrip-db.php
 *
 * @see appWeb/.sql/restore.php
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

$repo = dirname(__DIR__, 2);
$dbName = 'ihymns_t2375_' . getmypid();
$plainUser = 'ih2375_' . getmypid();
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$connect = static function () use ($o, $dbName): mysqli {
    $c = new mysqli($o['host'], $o['user'], $o['pass'], $dbName, (int)$o['port']);
    $c->set_charset('utf8mb4');
    return $c;
};
$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

/* ---- a folder shaped like the site ---- */
$site = sys_get_temp_dir() . '/ihymns-restore-' . getmypid();
$sqlDir = $site . '/appWeb/.sql';
$backups = $site . '/appWeb/data_share/backups';
foreach ([$sqlDir . '/lib', $site . '/appWeb/.auth', $backups] as $d) { mkdir($d, 0700, true); }
foreach (['backup.php', 'restore.php'] as $f) { copy("{$repo}/appWeb/.sql/{$f}", "{$sqlDir}/{$f}"); }
foreach (glob("{$repo}/appWeb/.sql/lib/*.php") as $f) { copy($f, $sqlDir . '/lib/' . basename($f)); }
symlink($repo . '/appWeb/public_html', $site . '/appWeb/public_html');

$credentials = static function (string $user, string $pass) use ($o, $dbName, $site): void {
    $php = "<?php\n";
    foreach (['DB_HOST' => $o['host'], 'DB_PORT' => $o['port'], 'DB_NAME' => $dbName, 'DB_USER' => $user, 'DB_PASS' => $pass, 'DB_CHARSET' => 'utf8mb4'] as $k => $v) {
        $php .= 'define(' . var_export($k, true) . ', ' . var_export($v, true) . ");\n";
    }
    file_put_contents($site . '/appWeb/.auth/db_credentials.php', $php);
};
$credentials($o['user'], $o['pass']);

register_shutdown_function(static function () use ($o, $dbName, $plainUser, $site): void {
    $c = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
    $c->query("DROP DATABASE IF EXISTS `{$dbName}`");
    $c->query("DROP USER IF EXISTS '{$plainUser}'@'%'");
    $remove = static function (string $dir) use (&$remove): void {
        foreach (scandir($dir) as $n) {
            if ($n === '.' || $n === '..') { continue; }
            $p = $dir . '/' . $n;
            if (is_dir($p) && !is_link($p)) { $remove($p); } else { unlink($p); }
        }
        rmdir($dir);
    };
    $remove($site);
});

/** Run one of the copied scripts as the command line would. @return array{0:int,1:string} */
$run = static function (string $script, array $args = [], array $php = []) use ($sqlDir): array {
    $process = proc_open(
        array_merge([PHP_BINARY], $php, ["{$sqlDir}/{$script}"], $args),
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($process), $out];
};
$restore = static fn(string $file, array $more = ['--confirm'], array $php = []): array => $run('restore.php', array_merge(["--file={$file}"], $more), $php);

/* ---- schema and rows ---- */
$db = $connect();
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$q = static fn(string $sql): array => $db->query($sql)->fetch_all(MYSQLI_ASSOC);
$tables = []; $views = [];
foreach ($db->query('SHOW FULL TABLES')->fetch_all() as [$name, $type]) {
    if ($type === 'VIEW') { $views[] = $name; } else { $tables[] = $name; }
}
$columns = [];
foreach ($q('SELECT * FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION') as $c) {
    $columns[$c['TABLE_NAME']][$c['COLUMN_NAME']] = $c;
}
$links = [];
foreach ($q('SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
              WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL') as $l) {
    $links[$l['TABLE_NAME']][$l['COLUMN_NAME']] = [$l['REFERENCED_TABLE_NAME'], $l['REFERENCED_COLUMN_NAME']];
}
$allBytes = implode('', array_map('chr', range(0, 255)));
$bs = chr(92);

/** The value row $i of a column gets. A linked column takes its parent's value for the same row. */
$value = static function (string $table, string $column, int $i, int $depth = 0) use (&$value, &$columns, &$links, $allBytes, $bs): int|float|string|null {
    if ($depth < 5 && isset($links[$table][$column])) {
        [$pt, $pc] = $links[$table][$column];
        return $value($pt, $pc, $i, $depth + 1);
    }
    $c = $columns[$table][$column];
    $max = (int)($c['CHARACTER_MAXIMUM_LENGTH'] ?? 0);
    if ($i === 3 && $c['IS_NULLABLE'] === 'YES' && $c['COLUMN_KEY'] === '') { return null; }
    switch (strtolower($c['DATA_TYPE'])) {
        case 'tinyint': case 'smallint': case 'mediumint': case 'int': case 'bigint':
            return $i;
        case 'year':
            return 2024 + $i;
        case 'decimal':
            return $i;
        case 'float': case 'double':
            return $i + 0.5;
        case 'date':
            return "2025-03-0{$i}";
        case 'datetime': case 'timestamp':
            return "2025-03-0{$i} 12:00:00";
        case 'time':
            return "01:00:0{$i}";
        case 'enum': case 'set':
            preg_match_all("/'((?:[^']|'')*)'/", $c['COLUMN_TYPE'], $m);
            return $m[1][($i - 1) % count($m[1])];
        case 'binary': case 'varbinary': case 'tinyblob': case 'blob': case 'mediumblob': case 'longblob':
            return $max < 3 ? (string)$i : substr($i . $allBytes, 0, $max - 1) . $bs;
        case 'json':
            return '{"n": ' . $i . ', "t": "a;b' . $bs . $bs . '"}';
        default:
            /* MariaDB shows a JSON column as binary-collated longtext with a check. */
            if (str_ends_with($column, 'Json') || (strtolower($c['DATA_TYPE']) === 'longtext' && $c['COLLATION_NAME'] === 'utf8mb4_bin')) { return '{"n": ' . $i . ', "t": "a;b' . $bs . $bs . '"}'; }
            if ($max < 8) { return (string)$i; }
            $text = "{$i} it's \"q\"; -- no /* no */\nline " . ($c['CHARACTER_SET_NAME'] === 'utf8mb4' ? '🎵' : '');
            return mb_substr($text, 0, $max - 1) . $bs;
    }
};
$insert = static function (string $table, array $row) use ($db): void {
    $cols = implode(', ', array_map(static fn($c) => "`{$c}`", array_keys($row)));
    $marks = implode(', ', array_fill(0, count($row), '?'));
    $db->execute_query("INSERT INTO `{$table}` ({$cols}) VALUES ({$marks})", array_values($row));
};

$db->query('SET FOREIGN_KEY_CHECKS = 0');
$db->query("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO,STRICT_ALL_TABLES'");
$unfilled = [];
foreach ($tables as $table) {
    $db->query("DELETE FROM `{$table}`");   /* schema.sql seeds a few tables */
    for ($i = 1; $i <= 3; $i++) {
        $row = [];
        foreach ($columns[$table] as $name => $c) {
            if ((string)$c['GENERATION_EXPRESSION'] === '') { $row[$name] = $value($table, $name, $i); }
        }
        if ($table === 'tblLiveFollowJoinCodes') { $row['Status'] = ['current', 'superseded', 'expired'][$i - 1]; }
        try { $insert($table, $row); }
        catch (mysqli_sql_exception $e) { $unfilled[$table] = $e->getMessage(); }
    }
}
/* A row numbered 0 must keep its number. */
$zero = [];
foreach ($columns['tblActivityLog'] as $name => $c) {
    if ((string)$c['GENERATION_EXPRESSION'] === '') { $zero[$name] = $value('tblActivityLog', $name, 2); }
}
$zero['Id'] = 0;
$zero['RollupKey'] = null;   /* one line per key, and the row copied here holds one already */
$insert('tblActivityLog', $zero);
/* A restore recounts the songs, so the counts start right. */
require_once $repo . '/appWeb/.sql/lib/songcount-triggers.php';
ihymnsSongCountRecompute($db, static function (): void {});
$db->close();

echo "the database under test\n";
chk('every table holds rows (' . count($tables) . ' tables, ' . count($views) . ' views)', count($tables) > 150 && $unfilled === [], json_encode(array_slice($unfilled, 0, 8)));

require_once $repo . '/appWeb/.sql/lib/db-dump.php';

/* ---- fingerprints ---- */
$ignore = ['tblUsers' => ['DeletionDueAt', 'DeletionReminderSentAt']];   /* a restore moves waiting deletions */
$fingerprint = static function (bool $signedOut = false) use ($connect, $ignore): array {
    $c = $connect();
    $c->query("SET time_zone = '+00:00'");
    $out = [];
    foreach ($c->query('SHOW FULL TABLES')->fetch_all() as [$name, $type]) {
        $rows = [];
        foreach ($c->query("SELECT * FROM `{$name}`")->fetch_all(MYSQLI_ASSOC) as $row) {
            /* Moving a waiting deletion also stamps that row's UpdatedAt. */
            /* A site without the 30-day deletion feature has no such column. */
            if ($name === 'tblUsers' && ($row['DeletionDueAt'] ?? null) !== null) { unset($row['UpdatedAt']); }
            foreach ($ignore[$name] ?? [] as $col) { unset($row[$col]); }
            /* After a restore everyone is signed out, so the stored sign-ins differ on purpose
               (checked on their own below; test-restore-signout.php has the detail). */
            if ($signedOut && in_array($name, ['tblApiTokens', 'tblAccountEnrolKeys', 'tblApnsTokens'], true)) { continue; }
            if ($signedOut && $name === 'tblAppSettings' && str_starts_with((string)$row['SettingKey'], 'signed_out')) { continue; }
            $rows[] = serialize($row);
        }
        sort($rows, SORT_STRING);
        $def = $c->query("SHOW CREATE TABLE `{$name}`")->fetch_row()[1];
        $def = preg_replace(['/ AUTO_INCREMENT=\d+/', '/DEFINER=\S+ /'], '', $def);
        /* MySQL spells out the table's own character set on a column once the table has been
           made from its own description. The setting is the same. */
        $def = str_replace(' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', ' COLLATE utf8mb4_unicode_ci', $def);
        $out[$name] = ['type' => $type, 'rows' => count($rows), 'data' => md5(implode("\n", $rows)), 'def' => $def];
    }
    ksort($out);
    return $out;
};
$differs = static function (array $a, array $b): string {
    $out = [];
    foreach ($a + $b as $name => $_) {
        if (($a[$name] ?? null) !== ($b[$name] ?? null)) {
            $what = [];
            foreach (['type', 'rows', 'data', 'def'] as $k) {
                if (($a[$name][$k] ?? null) !== ($b[$name][$k] ?? null)) { $what[] = $k; }
            }
            $out[] = $name . '(' . implode(',', $what) . ')';
        }
    }
    return implode(' ', array_slice($out, 0, 12));
};
$want = $fingerprint(true);
$signedOutNow = static function () use ($connect): bool {
    $c = $connect();
    return (int)$c->query('SELECT COUNT(*) FROM tblApiTokens WHERE ExpiresAt > UTC_TIMESTAMP()')->fetch_row()[0] === 0
        /* Not every site has automatic sign-in keys yet. */
        && ($c->query("SHOW TABLES LIKE 'tblAccountEnrolKeys'")->num_rows === 0
            || (int)$c->query('SELECT COUNT(*) FROM tblAccountEnrolKeys WHERE RevokedAt IS NULL')->fetch_row()[0] === 0)
        && (int)$c->query("SELECT COUNT(*) FROM tblAppSettings WHERE SettingKey = 'signed_out_by_restore'")->fetch_row()[0] === 1;
};

$damage = static function () use ($connect): void {
    $c = $connect();
    $c->query('SET FOREIGN_KEY_CHECKS = 0');
    $c->query('DELETE FROM tblSongs');
    $c->query("UPDATE tblAppSettings SET SettingValue = 'changed'");
    $c->query('CREATE TABLE `zzNewerThing` (`Id` int unsigned PRIMARY KEY, `UserId` int unsigned NOT NULL,
               CONSTRAINT `fk_zzNewer` FOREIGN KEY (`UserId`) REFERENCES `tblUsers` (`Id`)) ENGINE=InnoDB');
    $c->query('INSERT INTO `zzNewerThing` VALUES (1, 1)');
    $c->query('DROP VIEW v_ChristianSongs');
    $c->query('CREATE TABLE v_ChristianSongs (x int)');
    $c->close();
};

/* ---- the writer as it stood when this repair was made, kept here so that
   files already on the sites stay proven whatever backup.php does later ---- */
$oldWrite = static function () use ($connect): string {
    $c = $connect();
    $sql = "-- iHymns Database Backup\n-- Generated: " . date('c') . "\n-- Database: x\n\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";
    $all = $c->query('SHOW FULL TABLES')->fetch_all();
    foreach ($all as [$name, $type]) {
        if ($type === 'VIEW') { continue; }
        $sql .= "-- Table: {$name}\nDROP TABLE IF EXISTS `{$name}`;\n" . $c->query("SHOW CREATE TABLE `{$name}`")->fetch_row()[1] . ";\n\n";
        $tuples = []; $prefix = '';
        foreach ($c->query("SELECT * FROM `{$name}`")->fetch_all(MYSQLI_ASSOC) as $row) {
            $prefix = "INSERT INTO `{$name}` (" . implode(', ', array_map(static fn($k) => "`{$k}`", array_keys($row))) . ") VALUES\n";
            $tuples[] = '(' . implode(', ', array_map(static fn($v) => $v === null ? 'NULL' : "'" . $c->real_escape_string((string)$v) . "'", $row)) . ')';
        }
        if ($tuples) { $sql .= $prefix . implode(",\n", $tuples) . ";\n\n"; }
    }
    foreach ($all as [$name, $type]) {
        if ($type !== 'VIEW') { continue; }
        $sql .= "-- View: {$name}\nDROP VIEW IF EXISTS `{$name}`;\n" . $c->query("SHOW CREATE TABLE `{$name}`")->fetch_row()[1] . ";\n\n";
    }
    return $sql . "SET FOREIGN_KEY_CHECKS = 1;\n";
};
$oldSql = $oldWrite();
$oldName = 'ihymns-backup-20200101-000001.sql.gz';
file_put_contents("{$backups}/{$oldName}", gzencode($oldSql));
chk('the old file supplies a value for the column the database fills itself', (bool)preg_match('/INSERT INTO `tblLiveFollowJoinCodes` \([^)]*`ActiveCode`/', $oldSql));

[$code, $out] = $run('backup.php');
$made = array_values(array_diff(array_map('basename', glob("{$backups}/*")), [$oldName]));
chk('backup.php makes a file', $code === 0 && count($made) === 1, $out);
$newName = $made[0] ?? '';
$newSql = (string)gzdecode((string)file_get_contents("{$backups}/{$newName}"));
chk('it is a format 2 file: marked, counted and ended', str_contains($newSql, "\n-- Format: 2\n") && str_contains($newSql, "\n-- Rows: tblUsers 3\n")
    && str_ends_with($newSql, "-- End of backup\n"));
chk('it sets UTC and keeps a row numbered 0 as 0', str_contains($newSql, "SET time_zone = '+00:00';") && str_contains($newSql, "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';"));
chk('it leaves out the column the database fills and every view owner', !preg_match('/INSERT INTO `tblLiveFollowJoinCodes` \([^)]*`ActiveCode`/', $newSql) && !str_contains($newSql, 'DEFINER='));
chk('no part file is left', glob("{$backups}/*.part") === []);

/* ---- restoring ---- */
foreach (['an old file' => $oldName, "backup.php's file" => $newName] as $label => $file) {
    echo "\nrestoring {$label}\n";
    $damage();
    $damaged = $fingerprint();
    [$code, $out] = $restore($file, ['--preflight']);
    chk('pre-flight changes nothing and names the table that is newer', $code === 0 && $fingerprint() === $damaged && str_contains($out, 'zzNewerThing'), $out);
    [$code, $out] = $restore($file, []);
    chk('without --confirm nothing changes', $code === 0 && $fingerprint() === $damaged, $out);
    [$code, $out] = $restore($file);
    chk('the restore succeeds', $code === 0, substr($out, -600));
    chk('everyone is signed out, and told so', $signedOutNow() && str_contains($out, 'everyone has been signed out'), substr($out, -600));
    $got = $fingerprint(true);
    chk('every table and view is as it was (rows and definitions)', $got === $want, $differs($want, $got));
    chk('no row points at a missing row', !str_contains($out, 'point at a row that is not there'), $out);
    chk('the file restored is still there, with a snapshot', is_file("{$backups}/{$file}") && str_contains($out, 'pre-restore snapshot:'));
    $triggers = $connect()->query('SHOW TRIGGERS')->num_rows;
    chk('the song-count triggers are back', $triggers === 3, $triggers . ' ' . substr($out, -900));
    chk('the sites are no longer paused', !file_exists("{$site}/appWeb/data_share/restore-in-progress.pause"));
}

/* ---- the layout from before 11 August 2026: views written as tables, one row per
   instruction (the writer as it was, git 4acac767~1) ---- */
echo "\nrestoring a very old file\n";
$c = $connect();
$olderSql = "-- iHymns Database Backup\n-- Generated: " . date('c') . "\n-- Database: x\n\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";
foreach ($c->query('SHOW TABLES')->fetch_all() as [$name]) {
    $create = $c->query("SHOW CREATE TABLE `{$name}`")->fetch_assoc()['Create Table'] ?? '';
    $olderSql .= "-- Table: {$name}\nDROP TABLE IF EXISTS `{$name}`;\n" . $create . ";\n\n";
    foreach ($c->query("SELECT * FROM `{$name}`")->fetch_all(MYSQLI_ASSOC) as $row) {
        $values = array_map(static fn($v) => $v === null ? 'NULL' : "'" . $c->real_escape_string((string)$v) . "'", $row);
        $olderSql .= "INSERT INTO `{$name}` (" . implode(', ', array_map(static fn($k) => "`{$k}`", array_keys($row))) . ") VALUES (" . implode(', ', $values) . ");\n";
    }
}
$olderSql .= "SET FOREIGN_KEY_CHECKS = 1;\n";
$c->close();
chk('the very old file has rows for a view', str_contains($olderSql, 'INSERT INTO `tblCreditPeople`') && !str_contains($olderSql, 'CREATE ALGORITHM'));
$older = 'ihymns-backup-20190601-000001.sql';
file_put_contents("{$backups}/{$older}", $olderSql);
$damage();
[$code, $out] = $restore($older);
$got = $fingerprint(true);
$tablesOnly = static fn(array $all): array => array_filter($all, static fn(array $o): bool => $o['type'] !== 'VIEW');
chk('it restores, and lists the views it left out', $code === 0 && str_contains($out, 'as if they were tables') && str_contains($out, 'tblCreditPeople'), $code . ' ' . substr($out, -900));
chk('every table is as it was, and the views are left for the database cards', $got === $tablesOnly($want), $differs($tablesOnly($want), $got));
/* Put the views back for the checks that follow. */
[$code, $out] = $restore($oldName);
chk('a later restore brings the views back', $code === 0 && $fingerprint(true) === $want, $differs($want, $fingerprint(true)));
unlink("{$backups}/{$older}");

/* A snapshot never pushes older backups out. */
for ($n = 10; $n < 19; $n++) { file_put_contents("{$backups}/ihymns-backup-20190101-0000{$n}.sql", 'x'); touch("{$backups}/ihymns-backup-20190101-0000{$n}.sql", 1_500_000_000); }
$before = count(glob("{$backups}/*"));
[$code, $out] = $restore($oldName);
chk('a restore removes no backup', $code === 0 && count(glob("{$backups}/*")) === $before + 1, $out);
array_map('unlink', glob("{$backups}/ihymns-backup-20190101-*"));

/* ---- refusals: nothing may change ---- */
echo "\nrestores that must change nothing\n";
/* The over-size case is as big as the server's limit, which is 64 MB on MySQL. */
ini_set('memory_limit', '1024M');
$damage();
$now = $fingerprint();
$gz = gzencode($oldSql);
$maxPacket = (int)$admin->query('SELECT @@max_allowed_packet')->fetch_row()[0];
$cases = [
    'a plain file cut short'  => ['21000101-000001.sql', substr($oldSql, 0, (int)(strlen($oldSql) / 2))],
    'a packed file cut short' => ['21000101-000002.sql.gz', substr($gz, 0, (int)(strlen($gz) / 2))],
    'an unknown instruction'  => ['21000101-000003.sql', str_replace("SET NAMES utf8mb4;\n", "SET NAMES utf8mb4;\nDELETE FROM `tblUsers`;\n", $oldSql)],
    'a wrong value count'     => ['21000101-000004.sql', preg_replace("/(INSERT INTO `tblUsers` [^\n]*\n\()/", "$1'extra', ", $oldSql)],
    'a statement over the size limit' => ['21000101-000005.sql.gz', gzencode(str_replace(
        "SET FOREIGN_KEY_CHECKS = 1;\n",
        "INSERT INTO `tblUsers` (`Id`) VALUES ('" . str_repeat('a', $maxPacket) . "');\nSET FOREIGN_KEY_CHECKS = 1;\n",
        $oldSql
    ), 1)],
    'an empty database'       => ['21000101-000006.sql', "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 1;\n"],
];
foreach ($cases as $label => [$stamp, $body]) {
    $file = 'ihymns-backup-' . $stamp;
    file_put_contents("{$backups}/{$file}", $body);
    $count = count(glob("{$backups}/*"));
    [$code, $out] = $restore($file, ['--confirm'], ['-d', 'memory_limit=1024M']);
    chk("{$label} is refused, with nothing changed and no snapshot", $code === 1 && $fingerprint() === $now
        && count(glob("{$backups}/*")) === $count && str_contains($out, 'ERROR:'), $code . ' ' . substr($out, -400));
    unlink("{$backups}/{$file}");
}
file_put_contents("{$sqlDir}/backup.php", "<?php output('disk full'); return;\n");
[$code, $out] = $restore($oldName);
chk('when the snapshot fails, nothing is changed', $code === 1 && $fingerprint() === $now && str_contains($out, 'No snapshot could be taken'), substr($out, -400));
[$code, $out] = $restore($oldName, ['--confirm', '--preflight']);
chk('pre-flight needs no snapshot', $code === 0 && $fingerprint() === $now);
copy("{$repo}/appWeb/.sql/backup.php", "{$sqlDir}/backup.php");

/* ---- the snapshot must be loadable too, or there is no way back ---- */
echo "\na snapshot with an instruction over the server's limit\n";
/* Quote marks are written twice over in a backup, so a value half the limit makes an instruction over it. */
$c = $connect();
$c->query('CREATE TABLE `zzBig` (`v` longtext) ENGINE=InnoDB');
$c->query("INSERT INTO `zzBig` VALUES (REPEAT(CHAR(39), " . (intdiv($maxPacket, 2) + 4096) . "))");
$c->close();
$big = $fingerprint();
[$code, $out] = $restore($oldName, ['--confirm'], ['-d', 'memory_limit=1024M']);
chk('is refused before anything changes', $code === 1 && $fingerprint() === $big
    && str_contains($out, 'max_allowed_packet') && str_contains($out, 'Nothing has been changed'), $code . ' ' . substr($out, -600));

echo "\nbackup.php keeps each instruction to its batch size\n";
$c = $connect();
$c->query('DROP TABLE `zzBig`');
$c->query('CREATE TABLE `zzBatch` (`v` longtext) ENGINE=InnoDB');
$c->query("INSERT INTO `zzBatch` VALUES (REPEAT('a', 500000)), (REPEAT('b', 500000))");
$c->close();
$had = glob("{$backups}/*");
[$code, $out] = $run('backup.php', [], ['-d', 'memory_limit=1024M']);
$fresh = array_values(array_diff(glob("{$backups}/*"), $had));
$sizes = [];
foreach ($fresh === [] ? [] : ihymnsDumpPieces(ihymnsDumpChunks($fresh[0])) as [$type, $text]) {
    if ($type === 'sql' && str_starts_with($text, 'INSERT INTO `zzBatch`')) { $sizes[] = strlen($text); }
}
chk('two rows that do not fit one batch go in two instructions', count($sizes) === 2 && max($sizes) < 768 * 1024, json_encode($sizes));
$connect()->query('DROP TABLE `zzBatch`');

/* ---- values that are easy to lose ---- */
echo "\nexact values through backup.php and back\n";
$c = $connect();
$c->query('CREATE TABLE `zzExact` (`id` int PRIMARY KEY, `f` float, `b` varbinary(300), `h` int INVISIBLE DEFAULT 1, `t` timestamp NULL, `twice` int AS (`id` * 2) STORED)');
$c->query("SET time_zone = '+00:00'");
$stmt = $c->prepare("INSERT INTO `zzExact` (`id`, `f`, `b`, `h`, `t`) VALUES (?, 0.1234567, ?, 42, '2025-10-26 00:30:00')");
$id = 1; $bytes = $allBytes . $bs;
$stmt->bind_param('is', $id, $bytes);
$stmt->execute();
$c->query("INSERT INTO `zzExact` (`id`, `b`) VALUES (2, '')");
$exact = static function () use ($connect): array {
    $c = $connect();
    $c->query("SET time_zone = '+00:00'");
    return $c->query('SELECT `id`, `f` + 0E0, HEX(`b`), `h`, `t`, `twice` FROM `zzExact` ORDER BY `id`')->fetch_all();
};
$before = $exact();
$had = glob("{$backups}/*");
[$code, $out] = $run('backup.php');
$fresh = array_values(array_diff(glob("{$backups}/*"), $had));
$c->query('UPDATE `zzExact` SET `f` = 9, `h` = 9, `b` = NULL, `t` = NULL');
[$code2, $out2] = $restore(basename($fresh[0] ?? 'none'));
chk('a FLOAT, binary bytes, a hidden column, a UTC time and an empty value all come back', $code === 0 && $code2 === 0 && $exact() === $before && $before[0][3] === '42',
    json_encode([$before, $exact()]) . substr($out2, -400));
chk('binary values are marked as binary', str_contains((string)gzdecode((string)file_get_contents($fresh[0])), "_binary'"));
$connect()->query('DROP TABLE `zzExact`');

/* ---- a backup that cannot be made ---- */
echo "\na backup that cannot be made\n";
$had = glob("{$backups}/*");
chmod($backups, 0500);
[$code, $out] = $run('backup.php');
chmod($backups, 0700);
chk('exits with 1, says why, and leaves no file', $code === 1 && str_contains($out, 'ERROR:') && glob("{$backups}/*") === $had, $code . ' ' . $out);

/* ---- keeping backups ---- */
echo "\nwhich backups are kept\n";
$files = [];
for ($d = 1; $d <= 10; $d++) { $files["day{$d}"] = strtotime("2025-01-{$d} 12:00:00"); }
for ($n = 0; $n < 8; $n++) { $files["today{$n}"] = strtotime('2025-01-20 09:00:00') + $n; }
$prune = ihymnsBackupsToPrune($files);
sort($prune);
chk('the 7 newest and the newest of each of the last 7 days', $prune === ['day1', 'day2', 'day3', 'day4', 'today0'], json_encode($prune));
/* The date in the name counts, not when the file was last touched (a copy or an upload changes that). */
$named = [];
for ($d = 1; $d <= 9; $d++) { $named["/x/ihymns-backup-2025020{$d}-120000.sql.gz"] = 1_000_000_000 - $d; }
$prune = array_map('basename', ihymnsBackupsToPrune($named));
sort($prune);
chk('the date in the file name decides what is kept', $prune === ['ihymns-backup-20250201-120000.sql.gz', 'ihymns-backup-20250202-120000.sql.gz'], json_encode($prune));

/* A file only just uploaded or copied here is never removed, however old its name: it may be about
   to be restored, and may be the only copy. */
$named['/x/ihymns-backup-20240101-120000.sql.gz'] = time() - 6 * 86400;
$named['/x/ihymns-backup-20240102-120000.sql.gz'] = time() - 8 * 86400;
$prune = array_map('basename', ihymnsBackupsToPrune($named));
chk('a file changed in the last 7 days is never removed', !in_array('ihymns-backup-20240101-120000.sql.gz', $prune, true), json_encode($prune));
chk('an old-named file changed longer ago still is', in_array('ihymns-backup-20240102-120000.sql.gz', $prune, true), json_encode($prune));

/** As the Setup page's Restore form does (#2260). */
$post = static fn(int $port, array $fields): string|false => @file_get_contents("http://127.0.0.1:{$port}/", false,
    stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded',
        'content' => http_build_query($fields), 'timeout' => 600]]));

/* ---- on the Setup page the words are HTML ---- */
echo "\nnames and dates shown on the page\n";
$c = $connect();
$c->query('CREATE TABLE `zz<i>name` (`x` int)');
$c->close();
$marked = 'ihymns-backup-21000101-000008.sql';
file_put_contents("{$backups}/{$marked}", preg_replace('/^-- Generated:.*$/m', '-- Generated: <b>then</b>', $oldSql, 1));
file_put_contents("{$site}/page.php", "<?php define('IHYMNS_SETUP_DASHBOARD', true); require " . var_export("{$sqlDir}/restore.php", true) . ";\n");
$port = 20000 + getmypid() % 20000;
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$site}/page.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $unused);
$page = false;
for ($try = 0; $try < 50 && $page === false; $try++) {
    usleep(100000);
    $page = $post($port, ['preflight' => '1', 'file' => $marked]);
}
proc_terminate($server);
proc_close($server);
chk('the backup date and table names are shown as text', is_string($page)
    && str_contains($page, '&lt;b&gt;then') && str_contains($page, 'zz&lt;i&gt;name')
    && !str_contains($page, '<b>then') && !str_contains($page, '<i>name'), substr((string)$page, 0, 900));
unlink("{$backups}/{$marked}");
$connect()->query('DROP TABLE `zz<i>name`');

/* ---- a failure part way through loading ---- */
echo "\na failure part way through loading\n";
$now = $fingerprint();
/* The rows of tblSongs twice: the second copy breaks a unique key half way. */
preg_match("/INSERT INTO `tblSongs` .*?;\n\n/s", $oldSql, $m);
$twice = 'ihymns-backup-21000101-000007.sql';
file_put_contents("{$backups}/{$twice}", str_replace($m[0], $m[0] . $m[0], $oldSql));
[$code, $out] = $restore($twice);
$got = $fingerprint();
chk('the restore reports failure', $code === 1 && str_contains($out, 'The restore failed'), $code . ' ' . substr($out, -400));
chk('and the database is put back as it was', str_contains($out, 'put back') && $got === $now, $differs($now, $got) . ' ' . substr($out, -400));
chk('the message names no stored values', !str_contains($out, "it's"), substr($out, -400));
unlink("{$backups}/{$twice}");

/* ---- the way back fails too: the sites stay paused ---- */
echo "\nwhen the database cannot be put back\n";
$unloadable = "-- iHymns Database Backup\nSET FOREIGN_KEY_CHECKS = 0;\nCREATE TABLE `zzOnce` (`id` int PRIMARY KEY);\nINSERT INTO `zzOnce` (`id`) VALUES (1), (1);\nSET FOREIGN_KEY_CHECKS = 1;\n";
file_put_contents("{$backups}/ihymns-backup-21000101-000009.sql", $unloadable);
file_put_contents("{$sqlDir}/backup.php", "<?php \$filepath = " . var_export("{$backups}/ihymns-backup-21000101-000009.sql", true) . "; \$backupOk = true;\n");
[$code, $out] = $restore('ihymns-backup-21000101-000009.sql');
$pauseFile = "{$site}/appWeb/data_share/restore-in-progress.pause";
chk('says so, and leaves the sites paused', $code === 1 && str_contains($out, 'could not be put back') && str_contains($out, 'stay paused') && file_exists($pauseFile), $code . ' ' . substr($out, -600));
copy("{$repo}/appWeb/.sql/backup.php", "{$sqlDir}/backup.php");
unlink("{$backups}/ihymns-backup-21000101-000009.sql");
file_put_contents("{$backups}/{$oldName}", gzencode($oldSql));
[$code, $out] = $restore($oldName);
chk('the next restore that succeeds lets the sites run again', $code === 0 && !file_exists($pauseFile) && $fingerprint(true) === $want, $code . ' ' . $differs($want, $fingerprint(true)) . substr($out, -600));

/* ---- on the Setup page: the database cards still to run ---- */
file_put_contents("{$site}/cards.php", "<?php define('IHYMNS_SETUP_DASHBOARD', true);\n"
    . "\$migrationOrder = ['done-card', 'waiting-card', 'by-hand-card']; \$migrationManual = ['by-hand-card' => true];\n"
    . "\$migrationProbes = ['done-card' => static fn(\$db) => false, 'waiting-card' => static fn(\$db) => true, 'by-hand-card' => static fn(\$db) => true];\n"
    . "require " . var_export("{$sqlDir}/restore.php", true) . ";\n");
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$site}/cards.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $unused);
$page = false;
for ($try = 0; $try < 50 && $page === false; $try++) {
    usleep(100000);
    $page = $post($port, ['confirm' => '1', 'file' => $oldName, 'confirm_word' => 'RESTORE']);
}
proc_terminate($server);
proc_close($server);
chk('a restore on the page names only the cards still to run', is_string($page) && str_contains($page, 'still to run') && str_contains($page, 'waiting-card')
    && !str_contains($page, 'done-card') && !str_contains($page, 'by-hand-card'), substr((string)$page, -900));

/* ---- an account deleted after the backup stays deleted (#2491) ---- */
echo "\nan account deleted since the backup\n";
$c = $connect();
$c->query("INSERT INTO `tblUsers` (`Id`, `Username`, `Email`, `CreatedAt`) VALUES (50, 'leaver', 'leaver@example.test', '2025-04-01 10:00:00'), "
    . "(51, 'stayer', 'stayer@example.test', '2025-04-01 10:00:00'), (52, 'reused', 'reused@example.test', '2025-04-02 10:00:00')");
$c->close();
$had = glob("{$backups}/*");
[$code, $out] = $run('backup.php');
$holding = basename((array_values(array_diff(glob("{$backups}/*"), $had)))[0] ?? 'none');
/* Deleted after the backup: 50 as the eraser leaves it. 52 was noted for an earlier account of that number. */
$c = $connect();
$c->query("UPDATE `tblUsers` SET `Username` = 'deleted#50', `Email` = '', `DisplayName` = '', `Status` = 'deleted', `IsActive` = 0 WHERE `Id` = 50");
$c->close();
$record = "{$site}/appWeb/data_share/erased-accounts.txt";
file_put_contents($record, "52 1\n");
$who = static function (int $id) use ($connect): array {
    $row = $connect()->query("SELECT `Username`, `Email` FROM `tblUsers` WHERE `Id` = {$id}")->fetch_row();
    return $row ?? [];
};
[$code, $out] = $restore($holding);
chk('it is erased again, and the restore says so', $code === 0 && $who(50) === ['deleted#50', ''] && str_contains($out, 'have been erased again'), $code . ' ' . json_encode($who(50)) . substr($out, -900));
chk('other accounts are untouched', $who(51) === ['stayer', 'stayer@example.test']);
chk('a number now held by a different account is left alone and named', $who(52) === ['reused', 'reused@example.test'] && str_contains($out, 'number(s) 52'), substr($out, -900));
$noted = (string)file_get_contents($record);
chk('the record holds numbers and times only', preg_match('/^(\d+ \d+\n)+$/', $noted) === 1 && str_contains($noted, "\n50 "), $noted);
[$code, $out] = $restore($holding);
chk('and again the next time the same file is restored', $code === 0 && $who(50) === ['deleted#50', ''], substr($out, -600));
chmod($record, 0400);
$c = $connect();
$c->query("INSERT INTO `tblUsers` (`Id`, `Username`) VALUES (53, 'deleted#53')");
$c->close();
$now = $fingerprint();
[$code, $out] = $restore($holding);
chmod($record, 0600);
chk('when the record cannot be written, nothing is changed', $code === 1 && str_contains($out, 'Nothing has been changed') && $fingerprint() === $now, $code . ' ' . substr($out, -600));
unlink($record);
$restore($oldName);

/* ---- problems after, or around, a load ---- */
/** A copy of restore.php with code put in: before the line starting each marker. */
$broken = static function (array $inject) use ($sqlDir): string {
    $src = (string)file_get_contents("{$sqlDir}/restore.php");
    foreach ($inject as $marker => $code) {
        if (substr_count($src, $marker) !== 1) { chk("the test can still find: {$marker}", false); }
        $src = str_replace($marker, $code . "\n" . $marker, $src);
    }
    file_put_contents("{$sqlDir}/restore-broken.php", $src);
    return 'restore-broken.php';
};
/* $GLOBALS['_t_fail'] connections fail, counted from the first one made after the load. */
$connectionsFail = static function (int $times, string $after = '/* A clean connection again') use ($sqlDir): string {
    $src = (string)file_get_contents("{$sqlDir}/restore.php");
    $head = '$_restoreConnect = static function (): \mysqli {';
    if (substr_count($src, $head) !== 1 || substr_count($src, $after) !== 1) { chk('the test can still break a connection', false); }
    $src = str_replace($head, $head . " if ((\$GLOBALS['_t_fail'] ?? 0) > 0) { \$GLOBALS['_t_fail']--; throw new \\mysqli_sql_exception('test: cannot connect'); }", $src);
    $src = str_replace($after, "\$GLOBALS['_t_fail'] = {$times};\n" . $after, $src);
    file_put_contents("{$sqlDir}/restore-broken.php", $src);
    return 'restore-broken.php';
};
$holdTable = static fn(): bool => $connect()->query("SHOW TABLES LIKE 'tblRestoreInProgress'")->num_rows === 1;
file_put_contents("{$backups}/{$oldName}", gzencode($oldSql));

echo "\nthe database cannot be reached after the load\n";
[$code, $out] = $run($connectionsFail(1), ["--file={$oldName}", '--confirm']);
chk('one failed connection is tried again', $code === 0 && $fingerprint(true) === $want && !file_exists($pauseFile), $code . ' ' . substr($out, -600));
[$code, $out] = $run($connectionsFail(50), ["--file={$oldName}", '--confirm']);
chk('when it stays unreachable, it says what was not done', $code === 1 && str_contains($out, 'ERROR: The data was restored') && str_contains($out, 'signed out') && str_contains($out, 'erased again'), $code . ' ' . substr($out, -900));
chk('and the sites stay paused and the daily deletion run is held', file_exists($pauseFile) && $holdTable());
[$code, $out] = $restore($oldName);
chk('a later good restore ends both', $code === 0 && !file_exists($pauseFile) && !$holdTable(), $code . ' ' . substr($out, -600));

echo "\nwaiting deletions that cannot be moved\n";
[$code, $out] = $run($broken(['/* #2300 W10:' => "function accountDeletionPushAllBack(\\mysqli \$db): int { throw new \\RuntimeException('test: cannot move'); }"]), ["--file={$oldName}", '--confirm']);
chk('is not reported as success', $code === 1 && str_contains($out, 'could not be moved back') && str_contains($out, 'test: cannot move'), $code . ' ' . substr($out, -900));
chk('the daily deletion run is held, the sites are not', $holdTable() && !file_exists($pauseFile));
require_once $repo . '/appWeb/public_html/includes/account_deletion.php';
$c = $connect();
$counts = accountDeletionRunBatch($c);
chk('the daily run does nothing while held', !empty($counts['notReady']) && ($counts['erased'] ?? 0) === 0, json_encode($counts));
$holder = $connect();
$holder->query("SELECT GET_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE()))), 0)");
accountDeletionPushBackByHand($c);
chk('the hold is not lifted while a restore is running', $holdTable());
$holder->query('DO RELEASE_ALL_LOCKS()');
$holder->close();
accountDeletionPushBackByHand($c);
chk('moving the dates by hand lifts it', !$holdTable());
$c->close();

echo "\nthe check for the deletion columns fails\n";
$lost = <<<'PHP'
$mysql = new class(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int)DB_PORT) extends \mysqli {
    public function prepare(string $query): \mysqli_stmt|false {
        if (str_contains($query, 'INFORMATION_SCHEMA.COLUMNS') && str_contains($query, 'DeletionDueAt')) { throw new \mysqli_sql_exception('test: connection lost'); }
        return parent::prepare($query);
    }
};
PHP;
[$code, $out] = $run($broken(['/* #2300 W10:' => $lost]), ["--file={$oldName}", '--confirm']);
chk('is a failure to move them, not "no columns"', $code === 1 && str_contains($out, 'could not be moved back') && str_contains($out, 'test: connection lost') && $holdTable(), $code . ' ' . substr($out, -900));

echo "\nthe note cannot be removed after a good restore\n";
[$code, $out] = $run($connectionsFail(1, 'if ($_deletionsMoved'), ["--file={$oldName}", '--confirm']);
chk('the result says so, with the remedy', $code === 1 && $holdTable() && str_contains($out, 'note could not be removed') && str_contains($out, 'tblRestoreInProgress'), $code . ' ' . substr($out, -900));
$c = $connect();
chk('the card is told the daily run is held', accountDeletionRestoreHeld($c));
$holder = $connect();
$holder->query("SELECT GET_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE()))), 0)");
chk('but not while a restore is running', !accountDeletionRestoreHeld($c));
$done = accountDeletionPushBackByHand($c);
chk('moving back during a restore says the hold was not lifted', $holdTable() && !$done['lifted'] && str_contains($done['message'], 'still held'), json_encode($done));
$holder->close();
$noDrop = 'ih2375n_' . getmypid();
$admin->query("CREATE USER '{$noDrop}'@'%' IDENTIFIED BY 'pw-2375-test'");
$admin->query("GRANT SELECT, INSERT, UPDATE ON `{$dbName}`.* TO '{$noDrop}'@'%'");
$limited = new mysqli($o['host'], $noDrop, 'pw-2375-test', $dbName, (int)$o['port']);
$done = accountDeletionPushBackByHand($limited);
chk('nor when the note cannot be removed', $holdTable() && !$done['lifted'] && str_contains($done['message'], 'still held') && str_contains($done['message'], 'tblRestoreInProgress'), json_encode($done));
$limited->close();
$admin->query("DROP USER '{$noDrop}'@'%'");
$done = accountDeletionPushBackByHand($c);
chk('and otherwise lifts it', !$holdTable() && $done['lifted'] && !str_contains($done['message'], 'still held') && !accountDeletionRestoreHeld($c), json_encode($done));
$c->close();
$conf = (string)file_get_contents($repo . '/appWeb/public_html/manage/configuration.php');
chk('the Configuration card uses both', str_contains($conf, 'accountDeletionRestoreHeld(') && str_contains($conf, 'accountDeletionPushBackByHand(') && str_contains($conf, 'if ($accountDeletionHeld)'));

echo "\nthe one-restore lock is lost before loading\n";
foreach (['released' => "\$_lock->query('DO RELEASE_ALL_LOCKS()');", 'its connection gone' => '$_lock->close();'] as $how => $code5) {
    $now = $fingerprint();
    [$code, $out] = $run($broken(['/* The lock goes if the server' => $code5]), ["--file={$oldName}", '--confirm']);
    chk("stops with nothing changed ({$how})", $code === 1 && str_contains($out, 'Nothing has been changed') && $fingerprint() === $now && !file_exists($pauseFile) && !$holdTable(), $code . ' ' . substr($out, -600));
}

echo "\ntwo restores at once\n";
$holder = $connect();
$holder->query("SELECT GET_LOCK(CONCAT('ihymns_restore_', MD5(LOWER(DATABASE()))), 0)");
$now = $fingerprint();
$count = count(glob("{$backups}/*"));
[$code, $out] = $restore($oldName);
chk('the second is refused, with nothing changed and no snapshot', $code === 1 && str_contains($out, 'Another restore is running') && $fingerprint() === $now && count(glob("{$backups}/*")) === $count, $code . ' ' . substr($out, -600));
$holder->close();

echo "\nerased accounts and the put-back\n";
$c = $connect();
$c->query("INSERT INTO `tblUsers` (`Id`, `Username`, `Email`, `CreatedAt`) VALUES (60, 'gone', 'gone@example.test', '2025-04-01 10:00:00')");
$made60 = (int)$c->query('SELECT UNIX_TIMESTAMP(`CreatedAt`) FROM `tblUsers` WHERE `Id` = 60')->fetch_row()[0];
$c->close();
file_put_contents($record, "60 {$made60}\nrubbish\n61 \n");
preg_match("/INSERT INTO `tblSongs` .*?;\n\n/s", $oldSql, $m);
file_put_contents("{$backups}/{$twice}", str_replace($m[0], $m[0] . $m[0], $oldSql));
[$code, $out] = $restore($twice);
chk('an erased account the snapshot brings back is erased again', $code === 1 && str_contains($out, 'put back') && $who(60) === ['deleted#60', ''], $code . ' ' . json_encode($who(60)) . substr($out, -900));
chk('and says since when', str_contains($out, 'since the copy taken before this restore') && !str_contains($out, 'since this backup was made'), substr($out, -900));
chk('unreadable lines in the record are counted', str_contains($out, '2 line(s)') && str_contains($out, 'erased-accounts.txt'), substr($out, -900));
unlink("{$backups}/{$twice}");
unlink($record);

echo "\nerasing again on a backup from before account status\n";
$c = $connect();
$c->query("INSERT INTO `tblUsers` (`Id`, `Username`, `Email`, `CreatedAt`) VALUES (62, 'early', 'early@example.test', '2025-04-01 10:00:00')");
$made62 = (int)$c->query('SELECT UNIX_TIMESTAMP(`CreatedAt`) FROM `tblUsers` WHERE `Id` = 62')->fetch_row()[0];
$c->query('ALTER TABLE `tblUsers` DROP COLUMN `Status`');
$c->close();
$had = glob("{$backups}/*");
[$code, $out] = $run('backup.php');
$early = basename((array_values(array_diff(glob("{$backups}/*"), $had)))[0] ?? 'none');
file_put_contents($record, "62 {$made62}\n");
[$code, $out] = $restore($early);
chk('it says to apply the database cards before deleting by hand', $code === 1 && str_contains($out, 'number(s) 62')
    && ($a = strpos($out, 'Apply all pending', (int)strpos($out, 'number(s) 62'))) !== false && $a < strpos($out, '/manage/users', (int)strpos($out, 'number(s) 62')), $code . ' ' . substr($out, -900));
unlink($record);
file_put_contents("{$backups}/{$oldName}", gzencode($oldSql));
$restore($oldName);

/* ---- an ordinary database account ---- */
echo "\nan ordinary database account\n";
$admin->query("CREATE USER '{$plainUser}'@'%' IDENTIFIED BY 'pw-2375-test'");
$admin->query("GRANT ALL PRIVILEGES ON `{$dbName}`.* TO '{$plainUser}'@'%'");
$credentials($plainUser, 'pw-2375-test');
/* The backups made above have since pushed this one out: put it back. */
file_put_contents("{$backups}/{$oldName}", gzencode($oldSql));
$before = $fingerprint();
[$code, $out] = $restore($oldName);
/* MySQL will not let an ordinary account remove a view a more powerful one made (here: the test's
   root account). MariaDB does. Where it will not, the message must be the truth. */
if ($code !== 0) {
    chk('when the live views cannot be removed, it says nothing changed, and nothing has',
        str_contains($out, 'Nothing has been changed') && $fingerprint() === $before, substr($out, -600));
    foreach ($views as $view) { $admin->query("DROP VIEW IF EXISTS `{$dbName}`.`{$view}`"); }
    [$code, $out] = $restore($oldName);
}
$got = $fingerprint(true);
chk('restores views another account made', $code === 0 && $got === $want, $differs($want, $got) . ' ' . substr($out, -600));

/* ---- how long the activity log is kept (#2522) ---- */
echo "\nthe activity-log clean-up and a restore\n";
$credentials($o['user'], $o['pass']);
copy("{$repo}/appWeb/.sql/cleanup.php", "{$sqlDir}/cleanup.php");
file_put_contents("{$backups}/{$oldName}", gzencode($oldSql));
$choice = json_encode(['days' => 90, 'by' => 1, 'at' => '2026-01-01 00:00:00', 'start' => '2026-01-01 00:00:00', 'prev' => 90]);
$prepare = static function () use ($connect, $choice): void {
    $c = $connect();
    $c->query("DELETE FROM `tblAppSettings` WHERE `SettingKey` LIKE 'activity_log_keep%' OR `SettingKey` LIKE 'maintenance_mode%'");
    $c->query("INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`) VALUES ('activity_log_keep', '" . $c->real_escape_string($choice) . "')");
    $c->query('DELETE FROM `tblActivityLog`');
    $c->query("INSERT INTO `tblActivityLog` (`Action`, `CreatedAt`) VALUES ('test.old', DATE_SUB(NOW(6), INTERVAL 400 DAY))");
    $c->query("DELETE FROM `tblLoginAttempts` WHERE `IpAddress` = '203.0.113.1'");
    $c->query("INSERT INTO `tblLoginAttempts` (`IpAddress`, `AttemptedAt`) VALUES ('203.0.113.1', DATE_SUB(NOW(), INTERVAL 400 DAY))");
};
$left = static function () use ($connect): array {
    $c = $connect();
    return [(int)$c->query("SELECT COUNT(*) FROM `tblActivityLog` WHERE `Action` = 'test.old'")->fetch_row()[0],
            (int)$c->query("SELECT COUNT(*) FROM `tblLoginAttempts` WHERE `IpAddress` = '203.0.113.1'")->fetch_row()[0]];
};
$pauseFile = "{$site}/appWeb/data_share/restore-in-progress.pause";
$prepare();
file_put_contents($pauseFile, 'x');
[$code, $out] = $run('cleanup.php');
chk('cleanup.php deletes nothing while a restore has the sites paused', $left() === [1, 1], json_encode($left()) . $out);
unlink($pauseFile);
foreach (['alpha', 'beta', 'production'] as $channel) {
    $prepare();
    $connect()->query("INSERT INTO `tblAppSettings` (`SettingKey`, `SettingValue`) VALUES ('maintenance_mode_{$channel}', '1')");
    [$code, $out] = $run('cleanup.php');
    chk("cleanup.php deletes nothing while {$channel} is in maintenance", $left() === [1, 1], json_encode($left()) . $out);
}
$prepare();
[$code, $out] = $run('cleanup.php');
chk('...and otherwise it does', $left() === [0, 0], json_encode($left()) . $out);

$keep = static function () use ($connect): array {
    $row = $connect()->query("SELECT `SettingValue` FROM `tblAppSettings` WHERE `SettingKey` = 'activity_log_keep'")->fetch_row();
    return (array)json_decode((string)($row[0] ?? ''), true);
};
$noted = static fn(): bool => $connect()->query("SHOW TABLES LIKE 'tblRestoreInProgress'")->num_rows === 1;
$prepare();
$had = glob("{$backups}/*");
$run('backup.php');
$withChoice = basename((array_values(array_diff(glob("{$backups}/*"), $had)))[0] ?? 'none');
[$code, $out] = $restore($withChoice);
chk('a restore puts the clean-up off, and removes its note', $code === 0 && ($keep()['start'] ?? '') > gmdate('Y-m-d H:i:s', time() + 80000) && !$noted(), $code . substr($out, -700));

$script = $broken(['/* #2522: the backup brings back' => '$mysql->query("CREATE TRIGGER `t_keep` BEFORE INSERT ON `tblAppSettings` FOR EACH ROW BEGIN IF NEW.`SettingKey` = \'activity_log_keep\' THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'no\'; END IF; END");']);
[$code, $out] = $run($script, ["--file={$withChoice}", '--confirm']);
chk('when the wait cannot be set, the note stays and the restore says so', $code === 1 && $noted() && str_contains($out, 'could not be put off') && str_contains($out, 'note has been left'), $code . ' ' . substr($out, -900));
require_once $repo . '/appWeb/public_html/includes/account_deletion.php';
$c = $connect();
ob_start();
$done = accountDeletionPushBackByHand($c);
ob_end_clean();
chk('the button does not lift the note while the wait still cannot be set', !$done['lifted'] && $noted(), json_encode($done));
chk('...and says to try again, not to remove the table by hand', str_contains($done['message'], 'Press the button again') && !str_contains($done['message'], 'tblRestoreInProgress'), json_encode($done));
$c->query('DROP TRIGGER `t_keep`');
$done = accountDeletionPushBackByHand($c);
chk('...and lifts it once the wait is set', $done['lifted'] && !$noted() && ($keep()['start'] ?? '') > gmdate('Y-m-d H:i:s', time() + 80000), json_encode($done));

/* Off the main site the web folder has another name. */
rename("{$site}/appWeb/public_html", "{$site}/appWeb/public_html_dev");
$restore($withChoice);
chk('the wait is set where the web folder is public_html_dev', ($keep()['start'] ?? '') > gmdate('Y-m-d H:i:s', time() + 80000), json_encode($keep()));
unlink("{$site}/appWeb/public_html_dev");
[$code, $out] = $restore($withChoice);
chk('with no web folder it says the wait was skipped', str_contains($out, 'was skipped'), substr($out, -900));
symlink($repo . '/appWeb/public_html', "{$site}/appWeb/public_html");

/* ---- encrypted backups (#2521) ---- */
echo "\nencrypted backups\n";
$credentials($o['user'], $o['pass']);
$keyFile = "{$site}/appWeb/.auth/secrets_master_key.php";
$masterHex = hash('sha256', 'ihymns round trip test key');
$writeKey = static fn() => file_put_contents($keyFile, "<?php\nreturn " . var_export(['active' => 'k1', 'keys' => ['k1' => $masterHex]], true) . ";\n");
$writeKey();
$recovery = ihymnsBackupKeyFromMaster($masterHex);
$recoveryText = ihymnsBackupRecoveryText($recovery);
array_map('unlink', glob("{$backups}/ihymns-backup-*"));
file_put_contents("{$backups}/{$oldName}", gzencode($oldSql));
$restore($oldName);
ihymnsBackupSwitchOn($backups, 'k1', $recovery, 'test');
$had = glob("{$backups}/ihymns-backup-*");
[$code, $out] = $run('backup.php');
$fresh = array_values(array_diff(glob("{$backups}/ihymns-backup-*"), $had));
$encName = basename($fresh[0] ?? 'none');
$encPath = "{$backups}/{$encName}";
chk('with the switch on, backup.php makes an encrypted file and no other', $code === 0 && count($fresh) === 1 && str_ends_with($encName, '.sql.gz.enc')
    && ihymnsBackupIsEncrypted($encPath) && str_contains($out, 'Encrypted: yes') && glob("{$backups}/*.part") === [], $out);
chk('it holds no readable data, and nothing printed the key', !str_contains((string)file_get_contents($encPath), 'CREATE TABLE')
    && !str_contains($out, $recoveryText) && !str_contains($out, bin2hex($recovery)) && !str_contains($out, $masterHex), $out);
$wantEnc = $fingerprint(true);
$allOutput = '';
$go = static function (string $file, array $more = ['--confirm']) use ($restore, &$allOutput): array {
    $r = $restore($file, $more);
    $allOutput .= $r[1];
    return $r;
};

$damage();
$before = glob("{$backups}/ihymns-backup-*");
[$code, $out] = $go($encName);
$snapshots = array_values(array_diff(glob("{$backups}/ihymns-backup-*"), $before));
chk('an encrypted file restores exactly', $code === 0 && $fingerprint(true) === $wantEnc, $code . ' ' . $differs($wantEnc, $fingerprint(true)) . substr($out, -600));
chk('and its snapshot is encrypted too', count($snapshots) === 1 && ihymnsBackupIsEncrypted($snapshots[0]), implode(' ', $snapshots));

$damage();
file_put_contents("{$backups}/{$oldName}", gzencode($oldSql));
$before = glob("{$backups}/ihymns-backup-*");
[$code, $out] = $go($oldName);
$snapshots = array_values(array_diff(glob("{$backups}/ihymns-backup-*"), $before));
chk('an older unencrypted file still restores, with an encrypted snapshot', $code === 0 && count($snapshots) === 1 && ihymnsBackupIsEncrypted($snapshots[0]), $code . substr($out, -600));

/* A failure half way through puts the encrypted snapshot back. */
$go($encName);
$now = $fingerprint();
preg_match("/INSERT INTO `tblSongs` .*?;\n\n/s", $oldSql, $m);
$twice = 'ihymns-backup-21000101-000017.sql';
file_put_contents("{$backups}/{$twice}", str_replace($m[0], $m[0] . $m[0], $oldSql));
[$code, $out] = $go($twice);
chk('a failed load puts the encrypted snapshot back', $code === 1 && str_contains($out, 'put back') && $fingerprint() === $now, $code . ' ' . $differs($now, $fingerprint()) . substr($out, -600));
unlink("{$backups}/{$twice}");

/* Spoilt files and wrong keys change nothing and take no snapshot. */
$damage();
$now = $fingerprint();
$bytes = (string)file_get_contents($encPath);
$flipped = $bytes;
$flipped[strlen($bytes) - 30] = chr(ord($flipped[strlen($bytes) - 30]) ^ 1);
foreach (['one byte changed' => $flipped, 'the end removed' => substr($bytes, 0, -100), 'bytes added' => $bytes . 'x'] as $how => $body) {
    $bad = 'ihymns-backup-21000101-000018.sql.gz.enc';
    file_put_contents("{$backups}/{$bad}", $body);
    $count = count(glob("{$backups}/*"));
    [$code, $out] = $go($bad);
    chk("{$how}: refused, nothing changed, no snapshot", $code === 1 && $fingerprint() === $now && count(glob("{$backups}/*")) === $count
        && str_contains($out, 'Nothing has been changed'), $code . ' ' . substr($out, -400));
    unlink("{$backups}/{$bad}");
}

/* The file has gone, or is not what was checked, by the time of loading: nothing is removed. */
foreach (['a file that has gone' => null, 'a file cut to its header' => substr($bytes, 0, 40), 'an empty file' => ''] as $how => $body) {
    $path = "{$backups}/ihymns-backup-21000101-000019" . ($body === '' ? '.sql' : '.sql.gz.enc');
    if ($body !== null) { file_put_contents($path, $body); }
    $c = $connect();
    try { ihymnsDumpLoad($c, $path, new IhymnsBackupKeys([], $recovery)); $said = 'loaded'; }
    catch (IhymnsDumpUntouched $e) { $said = 'untouched'; }
    catch (\Throwable $e) { $said = $e->getMessage(); }
    $c->close();
    chk("{$how}: the load removes nothing", $said === 'untouched' && $fingerprint() === $now, $said);
    @unlink($path);
}

/* The file changes between the check and the load (here: while the snapshot is taken). */
$swapped = "{$backups}/ihymns-backup-21000101-000020.sql.gz.enc";
copy($encPath, $swapped);
file_put_contents("{$sqlDir}/backup.php", "<?php \$bytes = file_get_contents(" . var_export($swapped, true) . "); \$bytes[strlen(\$bytes) - 30] = chr(ord(\$bytes[strlen(\$bytes) - 30]) ^ 1); "
    . "file_put_contents(" . var_export($swapped, true) . ", \$bytes); \$filepath = " . var_export($encPath, true) . "; \$backupOk = true;\n");
[$code, $out] = $go(basename($swapped));
chk('a file changed after it was checked: nothing is removed', $code === 1 && $fingerprint() === $now && str_contains($out, 'changed or removed'), $code . ' ' . substr($out, -500));
copy("{$repo}/appWeb/.sql/backup.php", "{$sqlDir}/backup.php");
unlink($swapped);

/* Switch on, no usable key: the restore stops at once and writes nothing. */
unlink($keyFile);
$count = count(glob("{$backups}/*"));
foreach ([$encName, $oldName] as $file) {
    [$code, $out] = $go($file);
    chk('switch on and key file missing: nothing changed, nothing written (' . substr($file, -7) . ')', $code === 1 && $fingerprint() === $now
        && count(glob("{$backups}/*")) === $count && str_contains($out, 'Nothing has been changed'), $code . ' ' . substr($out, -500));
}

/* A new server: no master key, switch off, only the recovery key. */
ihymnsBackupSwitchOff($backups);
$recoveryFile = "{$site}/recovery.txt";
file_put_contents($recoveryFile, "# iHymns recovery key\n" . $recoveryText . "\n");
$otherFile = "{$site}/wrong.txt";
file_put_contents($otherFile, str_repeat('12', 32) . "\n");
[$code, $out] = $go($encName);
chk('without any key it is refused', $code === 1 && $fingerprint() === $now && str_contains($out, 'recovery key'), $code . ' ' . substr($out, -500));
[$code, $out] = $go($encName, ['--confirm', "--key-file={$otherFile}"]);
chk('with a wrong key it is refused', $code === 1 && $fingerprint() === $now && str_contains($out, 'Nothing has been changed'), $code . ' ' . substr($out, -500));
[$code, $out] = $go($encName, ['--confirm', "--key-file={$recoveryFile}"]);
chk('with the recovery key file it restores', $code === 0 && $fingerprint(true) === $wantEnc, $code . ' ' . $differs($wantEnc, $fingerprint(true)) . substr($out, -600));

/* The Setup page's box. */
file_put_contents("{$site}/key.php", "<?php define('IHYMNS_SETUP_DASHBOARD', true);\n"
    . "try { require " . var_export("{$sqlDir}/restore.php", true) . "; } catch (\\Throwable \$e) { echo 'REFUSED ', \$e->getMessage(); }\n"
    . "echo isset(\$_POST['recovery_key']) ? ' KEY-STILL-POSTED' : '';\n");
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$site}/key.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', "{$site}/server.log", 'w']], $unused);
$page = false;
for ($try = 0; $try < 50 && $page === false; $try++) {
    usleep(100000);
    $page = $post($port, ['preflight' => '1', 'file' => $encName, 'recovery_key' => $recoveryText]);
}
$wrongPage = $post($port, ['preflight' => '1', 'file' => $encName, 'recovery_key' => str_repeat('34', 32)]);
$badPage = $post($port, ['preflight' => '1', 'file' => $encName, 'recovery_key' => 'MARKER-not-a-key']);
proc_terminate($server);
proc_close($server);
chk('the page box opens the file for this one restore', is_string($page) && str_contains($page, 'PRE-FLIGHT ONLY') && !str_contains($page, 'KEY-STILL-POSTED'), substr((string)$page, -700));
chk('a wrong or malformed key on the page is refused', is_string($wrongPage) && str_contains($wrongPage, 'REFUSED') && is_string($badPage) && str_contains($badPage, 'not a recovery key'), substr((string)$wrongPage, -300));
$shown = $allOutput . $page . $wrongPage . $badPage . file_get_contents("{$site}/server.log");
chk('no key is printed, in the page or the server log', !str_contains($shown, $recoveryText) && !str_contains($shown, bin2hex($recovery))
    && !str_contains($shown, $masterHex) && !str_contains($shown, str_repeat('34', 32)) && !str_contains($shown, 'MARKER-not-a-key'));
chk('and no key was stored in the database or the shared folder', !str_contains(implode('', array_map(static fn($f) => (string)file_get_contents($f), glob("{$site}/appWeb/data_share/*.txt"))), bin2hex($recovery)));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
