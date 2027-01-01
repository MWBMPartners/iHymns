<?php

declare(strict_types=1);

/**
 * test-org-export-defaults.php — a church's export defaults, on a real database (#2486)
 *
 * ELI5: a church's owner or admin can save it; a member or another church's
 * admin cannot; before the database change nothing breaks.
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0;
function t(string $name, bool $ok): void { global $fail; echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . "\n"; if (!$ok) { $fail++; } }

echo "1. every writer checks the person may act on the church (read from the code)\n";
$api = (string)file_get_contents($web . '/api.php');
$case = substr($api, (int)strpos($api, "case 'org_admin_settings_update'"));
$gate = strpos($case, 'userCanActOnOrg($authUser, $orgId)');
t('the API checks before it saves', $gate !== false && $gate < strpos($case, 'orgExportDefaultsSave('));
t('the API answers "not available yet" without the column',
    (bool)preg_match('/!orgExportDefaultsReady\(\$db\)\)\s*\{\s*sendJson\(\[\'error\' => \'Not available[^\]]*\], 503\)/', $case));
$page = (string)file_get_contents($web . '/manage/my-organisations.php');
$gate = strpos($page, 'if (!$canActOnOrg($orgId))');
t('the page checks before it saves', $gate !== false && $gate < strpos($page, 'orgExportDefaultsSave('));
$mine = substr($api, (int)strpos($api, "case 'my_organisations'"), 6000);
t('members are sent the church\'s lines per slide', str_contains($mine, "'linesPerSlide' => orgExportDefaultsLinesPerSlide("));

$others = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)) as $f) {
    $p = $f->getPathname();
    if (substr($p, -4) === '.php' && !str_contains($p, 'org_export_defaults.php') && !str_contains($p, 'migration-registry.php')
        && str_contains((string)file_get_contents($p), 'ExportDefaultsJson')) { $others[] = $p; }
}
t('no other file touches the column', $others === []);

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail === 0 ? 0 : 1);
}
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($hh, $us, $pw, '', $pt);
$name = 'ihymns_t2486_org_export';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/entitlements.php';
require_once $web . '/includes/organisation_validation.php';
require_once $web . '/includes/org_export_defaults.php';
/* Set AFTER the requires: loading db_mysql.php resets the shared handle. */
$GLOBALS['_mysqliConnection'] = $db;

echo "2. who may save\n";
foreach ([1, 2, 3, 4] as $id) {
    $db->query("INSERT INTO `tblUsers` (`Id`, `Username`, `DisplayName`, `Email`, `PasswordHash`, `Role`) VALUES ({$id}, 'u{$id}', 'U', 'u{$id}@example.test', 'h', 'user')");
}
$db->query("INSERT INTO `tblOrganisations` (`Id`, `Name`, `Slug`) VALUES (1, 'One', 'one'), (2, 'Two', 'two')");
$db->query("INSERT INTO `tblOrganisationMembers` (`UserId`, `OrgId`, `Role`) VALUES (1, 1, 'owner'), (2, 1, 'admin'), (3, 1, 'member'), (4, 2, 'admin')");
$may = static fn(int $user, string $role = 'user'): bool => userCanActOnOrg(['Id' => $user, 'Role' => $role], 1);
t('owner and admin may', $may(1) && $may(2));
t('a member and another church\'s admin may not', !$may(3) && !$may(4));
t('a site admin may', $may(99, 'global_admin'));

echo "3. saving and reading back\n";
$album = orgExportDefaultsCheckPp7Album(['on' => true, 'parts' => [['k' => 'text', 'v' => 'Grace ✝ "x"'], ['k' => 'song.number', 'join' => ' ']]]);
t('the column is there', orgExportDefaultsReady($db));
t('nothing to begin with', orgExportDefaultsPp7Album($db, 1) === null);
orgExportDefaultsSave($db, 1, ['pp7Album' => $album]);
t('what is saved is what comes back', orgExportDefaultsPp7Album($db, 1) === $album);
t('another church is untouched', orgExportDefaultsPp7Album($db, 2) === null);
$db->query("UPDATE `tblOrganisations` SET `ExportDefaultsJson` = '{\"later\":1,\"pp7Album\":{\"on\":true,\"parts\":[{\"k\":\"nope\"}]}}' WHERE `Id` = 1");
t('a damaged stored value counts as none', orgExportDefaultsPp7Album($db, 1) === null);
orgExportDefaultsSave($db, 1, ['pp7Album' => null]);
t('removing keeps other export defaults', orgExportDefaultsStored($db, 1) === ['later' => 1]);

echo "4. lines per slide (#2569)\n";
$check = 'orgExportDefaultsCheckLinesPerSlide';
t('0, 2 with a leftover, and 20 are taken', $check(['lines' => 0]) === ['lines' => 0]
    && $check(['lines' => 2, 'leftover' => 'join']) === ['lines' => 2, 'leftover' => 'join'] && $check(['lines' => 20]) === ['lines' => 20]);
t('a leftover that says nothing is not stored', $check(['lines' => 2, 'leftover' => 'strict']) === ['lines' => 2]
    && $check(['lines' => 1, 'leftover' => 'even']) === ['lines' => 1]);
$refused = [null, 2, [], ['lines' => -1], ['lines' => 21], ['lines' => '2'], ['lines' => 2.5], ['lines' => 2, 'leftover' => 'odd'],
    ['lines' => 2, 'leftover' => null], ['lines' => 2, 'extra' => 1]];
t('anything else is refused whole', array_filter($refused, static fn($v): bool => $check($v) !== null) === []);
orgExportDefaultsSave($db, 1, ['pp7Album' => $album]);
orgExportDefaultsSave($db, 1, ['linesPerSlide' => ['lines' => 2, 'leftover' => 'even']]);
t('saving the lines keeps the Album', orgExportDefaultsPp7Album($db, 1) === $album
    && orgExportDefaultsLinesPerSlide($db, 1) === ['lines' => 2, 'leftover' => 'even']);
orgExportDefaultsSave($db, 1, ['pp7Album' => null]);
t('removing the Album keeps the lines', orgExportDefaultsLinesPerSlide($db, 1) === ['lines' => 2, 'leftover' => 'even']);

/* Another save, part-way through, holds the row and commits a second later. Without the lock our save
   would have read the value from before it and written it back over the top. */
orgExportDefaultsSave($db, 1, ['linesPerSlide' => null]);
$other = '$db = new mysqli(' . var_export($hh, true) . ', ' . var_export($us, true) . ', ' . var_export($pw, true) . ', '
    . var_export($name, true) . ', ' . $pt . ');'
    . '$db->begin_transaction();'
    . '$db->query(\'UPDATE `tblOrganisations` SET `ExportDefaultsJson` = JSON_OBJECT("later", 2) WHERE `Id` = 1\');'
    . 'echo "held\n"; flush(); sleep(1); $db->commit();';
$proc = proc_open([PHP_BINARY, '-r', $other], [1 => ['pipe', 'w']], $pipes);
$held = trim((string)fgets($pipes[1])) === 'held';
orgExportDefaultsSave($db, 1, ['linesPerSlide' => ['lines' => 3]]);
fclose($pipes[1]);
proc_close($proc);
t('two saves at once keep both settings', $held
    && orgExportDefaultsStored($db, 1) == ['later' => 2, 'linesPerSlide' => ['lines' => 3]]);
$db->query('ALTER TABLE `tblOrganisations` DROP COLUMN `ExportDefaultsJson`');
t('before the database change: not ready, no error', !orgExportDefaultsReady($db));

$db->query("DROP DATABASE `{$name}`");
echo $fail === 0 ? "\nALL PASS\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
