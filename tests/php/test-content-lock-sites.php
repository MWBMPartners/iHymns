<?php

declare(strict_types=1);

/**
 * iHymns - content locking, one site at a time (#2419, D-132)
 * ============================================================================
 *
 * ELI5: content locking used to be one switch for alpha, beta and the live site together. It is
 * now one on/off per site, answered and changed in ONE file (includes/content_lock_sites.php).
 *
 * Part 1 (no database; always runs) - the wiring, derived from the tree, never from a typed list (rule #34):
 *   - nothing under public_html reads the old single value except that one file (so no reader can
 *     disagree with the others, and none can still turn locking on for all three sites at once);
 *   - the old key and the new key are WRITTEN only in that file;
 *   - the pure resolver gives the right answer for every old/new combination.
 * Part 2 (needs IHYMNS_TEST_DSN; otherwise prints SKIP = NOT RUN) - a real database copy:
 *   the migration copies "off" to "off everywhere" and "on" to "on everywhere", never overwrites a
 *   per-site choice, and re-running it changes nothing; the writer keeps the safe mirror.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-content-lock-sites.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}
function stripC(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { $out .= str_repeat("\n", substr_count($t[1], "\n")); continue; }
            $out .= $t[1];
        } else { $out .= $t; }
    }
    return $out;
}
/** @return array<string,string> relative path => comment-stripped source, for every .php under $dir */
function phpTree(string $dir, string $root): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && $f->getExtension() === 'php') {
            $out[str_replace($root . '/', '', $f->getPathname())] = stripC((string)file_get_contents($f->getPathname()));
        }
    }
    ksort($out);
    return $out;
}

$core = 'appWeb/public_html/includes/content_lock_sites.php';
$tree = phpTree($web, $repo);

echo "Part 1: wiring\n";
chk('the core file exists', isset($tree[$core]));

$readers = [];
foreach ($tree as $path => $src) {
    if ($path === $core) { continue; }
    if (preg_match('/getAppSetting(?:Strict)?\s*\(\s*[\'"]content_gating_enabled[\'"]/', $src)
        || preg_match('/SettingKey\s*=\s*[\'"]content_gating_enabled[\'"]/', $src)) {
        $readers[] = $path;
    }
}
chk('no file outside the core reads the old single content_gating_enabled value', $readers === [], implode(', ', $readers));

$writers = [];
foreach ($tree as $path => $src) {
    if (preg_match('/(setAppSetting|\$saveSetting)\s*\(\s*\$\w+\s*,\s*[\'"]content_gating_(enabled|channels)[\'"]/', $src)) {
        $writers[] = $path;
    }
}
chk('the old and the new key are written only in the core', $writers === [$core], implode(', ', $writers));

chk('contentGatingEnabled() delegates to the per-site reader',
    (bool)preg_match('/function contentGatingEnabled\(\)[^{]*\{.*?contentLockEnabledHere\(\)/s', $tree['appWeb/public_html/includes/content_gating.php'] ?? ''));

/* Every reader that asks the per-site question must be able to call it: the file must load the core itself
   (directly, or by loading content_gating.php / gating_wizard.php, which do). */
$needsLoad = [];
foreach ($tree as $path => $src) {
    if ($path === $core || !str_contains($src, 'contentLockEnabledHere(') && !str_contains($src, 'contentLockSitesNow(')) { continue; }
    $loads = str_contains($src, 'content_lock_sites.php') || str_contains($src, 'gating_wizard.php');
    if (!$loads) { $needsLoad[] = $path; }
}
chk('every file that asks "is locking on here?" loads the core itself (the wizard core is the one allowed route)', $needsLoad === [], implode(', ', $needsLoad));

require_once $web . '/includes/environment.php';
$_SERVER['SCRIPT_FILENAME'] = 'test';
$_SERVER['HTTP_HOST'] = 'example.test';
require_once $web . '/includes/content_lock_sites.php';

chk('old value on, no new row: on for all three sites', contentLockSitesFromStored(null, '1') === ['alpha', 'beta', 'production']);
chk('old value off, no new row: off everywhere', contentLockSitesFromStored(null, '0') === []);
chk('no values at all: off everywhere (fails off)', contentLockSitesFromStored(null, null) === []);
chk('the unset marker counts as "no new row"', contentLockSitesFromStored(CONTENT_LOCK_UNSET, '1') === CONTENT_LOCK_ALL_SITES);
chk('a new row wins over the old value (on in the old, none in the new)', contentLockSitesFromStored('none', '1') === []);
chk('a new row wins over the old value (off in the old, alpha in the new)', contentLockSitesFromStored('alpha', '0') === ['alpha']);
chk('the list is kept in canonical order, repeats and junk dropped', contentLockSitesFromStored('production, ALPHA,alpha,x', '0') === ['alpha', 'production']);
chk('resolve answers per site', contentLockResolve('beta', '0', 'beta') && !contentLockResolve('beta', '0', 'alpha') && !contentLockResolve('beta', '0', 'production'));
chk('the stored text is never empty', contentLockCsv([]) === 'none' && contentLockCsv(['production', 'alpha']) === 'alpha,production');

echo "\nPart 2: real rows\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    echo $fail === 0 ? "\nOK (part 1 only)\n" : "\n$fail FAILED\n";
    exit($fail === 0 ? 0 : 1);
}
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($hh, $us, $pw, '', $pt);
if ($db->connect_errno) {
    echo "  SKIP  cannot connect - the real-rows checks did NOT run.\n";
    echo $fail === 0 ? "\nOK (part 1 only)\n" : "\n$fail FAILED\n";
    exit($fail === 0 ? 0 : 1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2419_content_lock';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());
$GLOBALS['_mysqliConnection'] = $db;

function rawSet(\mysqli $db, string $k, ?string $v): void
{
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = '$k'");
    if ($v !== null) { $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('$k', '$v')"); }
    $c = &appSettingMemory();
    $c = [];
}
function rawGet(\mysqli $db, string $k): ?string
{
    $r = $db->query("SELECT SettingValue FROM tblAppSettings WHERE SettingKey = '$k'")->fetch_row();
    return $r === null ? null : (string)$r[0];
}
$GLOBALS['_mysqliConnection'] = $db;

chk('a fresh install starts with locking off on every site', rawGet($db, 'content_gating_channels') === 'none');

/* The migration function names are file-scope, so run it once per scenario in a child process. */
function migrateInChild(string $dsn, string $dbName): string
{
    $code = '$_SERVER["SCRIPT_FILENAME"]="t";$_SERVER["HTTP_HOST"]="example.test";'
          . 'require ' . var_export(dirname(__DIR__, 2) . '/appWeb/public_html/includes/db_mysql.php', true) . ';'
          . '$d=new mysqli(' . var_export('127.0.0.1', true) . ',"root","",' . var_export($dbName, true) . ',' . (int)(preg_match('/port=(\d+)/', $dsn, $m) ? $m[1] : 3306) . ');'
          . '$GLOBALS["_mysqliConnection"]=$d;'
          . 'require ' . var_export(dirname(__DIR__, 2) . '/appWeb/.sql/migrate-add-content-gating-channels.php', true) . ';';
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
}

rawSet($db, 'content_gating_channels', null);
rawSet($db, 'content_gating_enabled', '0');
migrateInChild($dsn, $name);
chk('migration: old value off becomes "none" (off everywhere)', rawGet($db, 'content_gating_channels') === 'none');

rawSet($db, 'content_gating_channels', null);
rawSet($db, 'content_gating_enabled', '1');
migrateInChild($dsn, $name);
chk('migration: old value on becomes all three sites', rawGet($db, 'content_gating_channels') === 'alpha,beta,production');

rawSet($db, 'content_gating_channels', null);
rawSet($db, 'content_gating_enabled', null);
migrateInChild($dsn, $name);
chk('migration: no old value at all becomes "none"', rawGet($db, 'content_gating_channels') === 'none');

rawSet($db, 'content_gating_channels', 'beta');
rawSet($db, 'content_gating_enabled', '1');
$out = migrateInChild($dsn, $name);
chk('migration: re-running never overwrites a per-site choice', rawGet($db, 'content_gating_channels') === 'beta' && str_contains($out, 'left untouched'), $out);

/* The reader and writer, against the real table. Test process is "production" (no docroot suffix). */
chk('the test process is the live site', ihymns_environment() === 'production');
rawSet($db, 'content_gating_channels', null);
rawSet($db, 'content_gating_enabled', '1');
chk('before the migration the old value still decides (on)', contentLockEnabledHere() === true && contentLockSitesNow() === CONTENT_LOCK_ALL_SITES);
rawSet($db, 'content_gating_enabled', '0');
chk('before the migration the old value still decides (off)', contentLockEnabledHere() === false && contentLockSitesNow() === []);

rawSet($db, 'content_gating_channels', 'none');
chk('with "none" it is off here', contentLockEnabledHere() === false);
$now = contentLockSetSites($db, ['alpha', 'beta']);
chk('the writer returns the sites now on', $now === ['alpha', 'beta']);
chk('alpha+beta stores the list and keeps the old mirror OFF (not all three)', rawGet($db, 'content_gating_channels') === 'alpha,beta' && rawGet($db, 'content_gating_enabled') === '0');
chk('alpha+beta leaves the live site (this process) unlocked', contentLockEnabledHere() === false && contentLockSitesNow() === ['alpha', 'beta']);
contentLockSetSites($db, ['production']);
chk('production only: locked here, mirror still OFF', contentLockEnabledHere() === true && rawGet($db, 'content_gating_enabled') === '0');
contentLockSetSites($db, CONTENT_LOCK_ALL_SITES);
chk('all three: mirror ON so older code agrees', rawGet($db, 'content_gating_channels') === 'alpha,beta,production' && rawGet($db, 'content_gating_enabled') === '1');
contentLockSetSites($db, []);
chk('empty: stored as "none", mirror OFF, off here', rawGet($db, 'content_gating_channels') === 'none' && rawGet($db, 'content_gating_enabled') === '0' && contentLockEnabledHere() === false);
contentLockSetSites($db, ['production', 'nonsense', 'ALPHA']);
chk('junk is dropped from what is written', rawGet($db, 'content_gating_channels') === 'alpha,production');
chk('contentGatingEnabled() agrees with the per-site reader', (function () use ($web) { require_once $web . '/includes/content_gating.php'; return contentGatingEnabled() === contentLockEnabledHere(); })());

/* S1 (D-132): the guided setup and the rollback act on THIS site only; the others keep their value. */
require_once $web . '/includes/gating_wizard.php';
contentLockSetSites($db, ['alpha', 'beta']);
gatingWizardSetFlag($db, true);
chk('wizard switch-on adds only this site (alpha and beta kept)', rawGet($db, 'content_gating_channels') === 'alpha,beta,production');
gatingWizardSetFlag($db, false);
chk('rollback removes only this site (alpha and beta kept)', rawGet($db, 'content_gating_channels') === 'alpha,beta' && contentLockEnabledHere() === false);
contentLockSetSites($db, ['alpha']);
gatingWizardSetFlag($db, false);
chk('rollback on a site that was already off changes nothing', rawGet($db, 'content_gating_channels') === 'alpha');
gatingWizardSetFlag($db, true, 'beta');
chk('the wizard can be told a named site; the rest stay', rawGet($db, 'content_gating_channels') === 'alpha,beta');
chk('the page text names the site and says the others are unchanged',
    str_contains((string)file_get_contents($web . '/manage/gating.php'), 'the other sites are not changed')
    && str_contains((string)file_get_contents($web . '/manage/gating.php'), 'The other sites keep their own setting'));

$db->query("DROP DATABASE `{$name}`");
echo $fail === 0 ? "\nOK\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
