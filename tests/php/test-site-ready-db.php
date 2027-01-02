<?php

declare(strict_types=1);

/**
 * iHymns — the three-site check (#2459)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a deployed site writes down that it has the songbook switch-on rule; a
 * book is not read until all three have. A test copy is not asked. Without
 * IHYMNS_TEST_DSN this prints SKIP: NOT RUN.
 */

require __DIR__ . '/fixtures/import_db.php';
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
ini_set('error_log', '/dev/null');
require_once $web . '/includes/site_ready.php';

$db = importTestDb('siteready');
$stamps = static fn(): array => $db->query("SELECT SettingKey, SettingValue FROM tblAppSettings WHERE SettingKey LIKE 'site\\_ready\\_%' ORDER BY SettingKey")->fetch_all(MYSQLI_ASSOC);
$deployed = sys_get_temp_dir() . '/ihymns-ready-' . getmypid();
$plain = $deployed . '-plain';
mkdir($deployed);
mkdir($plain);
file_put_contents($deployed . '/.env-channel', "production\n");
register_shutdown_function(static function () use ($deployed, $plain): void {
    @unlink($deployed . '/.env-channel');
    @rmdir($deployed);
    @rmdir($plain);
});
$all = ['alpha', 'beta', 'production'];

echo "a developer's or test copy\n";
chk('is not deployed', !siteReadyDeployed($plain));
siteReadyStamp($db, 'import_guard', $plain, 'production');
chk('stamping writes nothing', $stamps() === []);
chk('nothing is missing', siteReadyMissing($db, 'import_guard', $plain) === []);

echo "\na deployed copy\n";
chk('the channel file says so', siteReadyDeployed($deployed));
chk('all three are missing', siteReadyMissing($db, 'import_guard', $deployed) === $all);
siteReadyStamp($db, 'import_guard', $deployed, 'alpha');
chk('one stamped, two missing', siteReadyMissing($db, 'import_guard', $deployed) === ['beta', 'production']);
$db->query("UPDATE tblAppSettings SET SettingValue = '2000-01-01 00:00:00' WHERE SettingKey = 'site_ready_import_guard_alpha'");
siteReadyStamp($db, 'import_guard', $deployed, 'alpha');
chk('a second stamp leaves the first time unchanged', $stamps() === [['SettingKey' => 'site_ready_import_guard_alpha', 'SettingValue' => '2000-01-01 00:00:00']]);
chk('a copy that is not deployed, with one stamp there, still asks', siteReadyMissing($db, 'import_guard', $plain) === ['beta', 'production']);
siteReadyStamp($db, 'import_guard', $deployed, 'beta');
chk('two stamped', siteReadyMissing($db, 'import_guard', $deployed) === ['production']);
siteReadyStamp($db, 'import_guard', $deployed, 'production');
chk('all three stamped', siteReadyMissing($db, 'import_guard', $deployed) === []);
$row = $stamps()[1];
chk('the time is kept', preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $row['SettingValue']) === 1, $row['SettingValue']);

echo "\nthe words\n";
chk('one site', siteReadySentence(['beta']) === 'The beta site does not have this yet. Update it, then open any admin page there once.');
chk('two sites, production called main', siteReadySentence(['beta', 'production']) === 'The beta and main sites do not have this yet. Update them, then open any admin page on each once.');
chk('three sites', siteReadySentence($all) === 'The alpha, beta and main sites do not have this yet. Update them, then open any admin page on each once.');

echo "\nwhat goes wrong\n";
$throws = static function (callable $f): bool { try { $f(); } catch (\Throwable $e) { return true; } return false; };
chk('a mistyped name throws when asked', $throws(static fn() => siteReadyMissing($db, 'import_gaurd', $deployed)));
chk('...and when stamped', $throws(static fn() => siteReadyStamp($db, 'import_gaurd', $deployed, 'alpha')));
$db->query('DROP TABLE tblAppSettings');
chk('a failed read throws, so the caller refuses', $throws(static fn() => siteReadyMissing($db, 'import_guard', $deployed)));
chk('a failed stamp does not', !$throws(static fn() => siteReadyStamp($db, 'import_guard', $deployed, 'alpha')));

importTestDone();
