<?php

declare(strict_types=1);

/**
 * iHymns - "Apply all" on an upgraded database reaches the end
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a database that older versions built still has some old things in it.
 * Running every migration card over it must not fail and must not stop half way.
 *
 * DETAILED, against a real database: load schema.sql, add the old group table
 * (with its old link names) and take away the new one, then run every
 * non-manual migration in the registry's order in ONE child PHP process, as
 * "Apply all" without JavaScript does (/manage/setup-database
 * ?action=apply-all-migrations). A script that calls exit() ends that process,
 * so a missing "DONE" line is the proof it happened. Also: the half-finished
 * state the old failure left (new columns added, no table) recovers.
 *
 * Made-up data only. Without IHYMNS_TEST_DSN this prints SKIP and exits 0:
 * NOT RUN. MySQL 8 is where the link-name clash happens (it ignores capitals);
 * MariaDB may accept it.
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43857;user=root;pass=" php tests/php/test-apply-all-upgraded-db.php
 */

require_once __DIR__ . '/lib/test_server.php';

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$dsn  = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
define('DB_HOST', $o['host']); define('DB_PORT', $o['port']); define('DB_USER', $o['user']);
define('DB_PASS', $o['pass']); define('DB_NAME', 'ihymns_t_apply_all'); define('IHYMNS_SETUP_DASHBOARD', true);
define('IHYMNS_INCLUDES_DIR', $web . '/includes');

/* The registry is only read for its order, scripts and 'manual' flags. */
$hasCredentials = false;   /* read by one card's button markup */
$registry = require $web . '/manage/includes/migration-registry.php';

if (PHP_SAPI === 'cli-server') {
    /* The child: one web request, so the scripts take the same web path they
       take from the setup page (several call exit() only on the command line). */
    set_time_limit(3600);   /* not 0: PHP on macOS can report a spurious "0 seconds" time-out */
    $sqlDir = (string)getenv('IHYMNS_TEST_SQL_DIR');
    require_once IHYMNS_INCLUDES_DIR . '/db_mysql.php';
    foreach ($registry as $key => $entry) {
        if (!empty($entry['manual'])) { continue; }
        echo "\nRUN {$key}\n";
        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $path) { require $path; })($sqlDir . '/' . $entry['script']);
        } catch (\Throwable $e) {
            echo "\nTHREW " . $e->getMessage() . "\n";
        }
        while (ob_get_level() > $level) {
            $out = (string)ob_get_clean();
            foreach (preg_split('/<br>|\n/', $out) ?: [] as $line) {
                if (str_contains($line, 'ERROR') || str_starts_with($line, 'THREW ')) { echo "BAD {$key}: " . trim($line) . "\n"; }
            }
        }
    }
    echo "\nDONE\n";
    return true;
}

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(DB_HOST, DB_USER, DB_PASS, '', (int)DB_PORT);
$db->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
$db->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->select_db(DB_NAME);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

/* The old group table, as versions before 2026-07-30 created it. */
$db->query('DROP TABLE tblUserGroupMemberships');
$db->query('CREATE TABLE tblUserGroupMembers (
    UserId INT UNSIGNED NOT NULL, GroupId INT UNSIGNED NOT NULL,
    JoinedAt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (UserId, GroupId),
    CONSTRAINT fk_Ugm_User  FOREIGN KEY (UserId)  REFERENCES tblUsers(Id)      ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_Ugm_Group FOREIGN KEY (GroupId) REFERENCES tblUserGroups(Id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

/* schema.sql already has the new tblUserGroups columns, so this is exactly the
   half-finished state the failed run left: columns present, table missing. */
$run = static function () use ($repo): string {
    ob_start();
    (static function () use ($repo) { $isCli = true; require $repo . '/appWeb/.sql/migrate-user-groups-multi.php'; })();
    return (string)ob_get_clean();
};
$first = $run();
chk('the groups card works with the old table still present', !str_contains($first, 'ERROR'), $first);
$has = static fn(): bool => $db->query("SHOW TABLES LIKE 'tblUserGroupMemberships'")->num_rows === 1;
chk('the memberships table was created (partial state recovered)', $has());

/* ...and from a site that had not added the columns yet either. */
$db->query('DROP TABLE IF EXISTS tblUserGroupMemberships');
$db->query('ALTER TABLE tblUserGroups DROP INDEX uq_GroupKey, DROP COLUMN GroupKey, DROP COLUMN Capabilities, DROP COLUMN CapSites');
$full = $run();
chk('it also works from before the columns existed', !str_contains($full, 'ERROR') && $has(), $full);
$db->query('DROP TABLE tblUserGroupMemberships');

/* Many scripts want appWeb/.auth/db_credentials.php beside them. Never write one
   into the repository: run them from a throwaway copy of appWeb that has one. */
$tmp = sys_get_temp_dir() . '/ihymns-applyall-' . bin2hex(random_bytes(6));
mkdir($tmp . '/.sql/lib', 0700, true);
mkdir($tmp . '/.auth', 0700);
foreach (array_merge(glob($repo . '/appWeb/.sql/*.{php,sql,json,txt,csv}', GLOB_BRACE) ?: [], glob($repo . '/appWeb/.sql/lib/*') ?: []) as $f) {
    copy($f, $tmp . '/.sql/' . (basename(dirname($f)) === 'lib' ? 'lib/' : '') . basename($f));
}
foreach (glob($repo . '/appWeb/.sql/*', GLOB_ONLYDIR) ?: [] as $d) {
    if (basename($d) !== 'lib') { symlink($d, $tmp . '/.sql/' . basename($d)); }
}
symlink($web, $tmp . '/public_html');
$creds = "<?php\n";
foreach (['DB_HOST' => DB_HOST, 'DB_PORT' => DB_PORT, 'DB_USER' => DB_USER, 'DB_PASS' => DB_PASS, 'DB_NAME' => DB_NAME] as $k => $v) {
    $creds .= 'if (!defined(' . var_export($k, true) . ')) { define(' . var_export($k, true) . ', ' . var_export($v, true) . "); }\n";
}
file_put_contents($tmp . '/.auth/db_credentials.php', $creds);
$probe = stream_socket_server('tcp://127.0.0.1:0');
$webPort = (int)substr((string)strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
putenv('IHYMNS_TEST_SQL_DIR=' . $tmp . '/.sql');
$server = testServerStart(
    [PHP_BINARY, '-d', 'mysqli.default_port=' . (int)DB_PORT, '-d', 'max_execution_time=3600', '-S', "127.0.0.1:{$webPort}", __FILE__],
    [1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']]
);
for ($i = 0; $i < 100 && !($c = @fsockopen('127.0.0.1', $webPort)); $i++) { usleep(100000); }
if (!empty($c)) { fclose($c); }
$out = (string)@file_get_contents("http://127.0.0.1:{$webPort}/", false, stream_context_create(['http' => ['timeout' => 3600, 'ignore_errors' => true]]));
testServerStop($server);
preg_match_all('/^RUN (\S+)$/m', $out, $ran);
preg_match_all('/^BAD .*$/m', $out, $bad);
$expected = count(array_filter($registry, static fn(array $e): bool => empty($e['manual'])));
chk('every non-manual migration was reached', count($ran[1]) === $expected && str_contains($out, "\nDONE\n"),
    'ran ' . count($ran[1]) . " of {$expected}; last: " . (end($ran[1]) ?: 'none') . "\n" . substr($out, -600));
chk('no migration reported an error', $bad[0] === [], "\n" . implode("\n", $bad[0]));
chk('the memberships table exists after Apply all', $has());

/* Remove the throwaway copy (links are removed, never followed). */
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $p) { ($p->isDir() && !$p->isLink()) ? rmdir($p->getPathname()) : unlink($p->getPathname()); }
rmdir($tmp);
$db->query('DROP DATABASE `' . DB_NAME . '`');
echo "\n{$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
