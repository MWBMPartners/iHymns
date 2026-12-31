<?php

declare(strict_types=1);

/**
 * iHymns — the sites pause while a database restore runs (#2375, step 4)
 * ======================================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a restore leaves a small file in data_share/. While it is there, and
 * less than two hours old, every site shows the maintenance page. This checks
 * the writer (appWeb/.sql/lib) and the reader (includes/maintenance.php) agree.
 *
 * DB-free.  php tests/php/test-restore-pause.php
 */

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$repo = dirname(__DIR__, 2);
$dir = sys_get_temp_dir() . '/ihymns-pause-' . getmypid();
mkdir($dir, 0700);
require $repo . '/appWeb/.sql/lib/restore-marker.php';

$file = $dir . '/' . IHYMNS_RESTORE_PAUSE_FILE;
define('IHYMNS_RESTORE_PAUSE_PATH', $file);
require $repo . '/appWeb/public_html/includes/maintenance.php';

chk('the writer and the reader use the same file name', IHYMNS_RESTORE_PAUSE_FILE === MAINTENANCE_RESTORE_PAUSE_FILE);
chk('no file, no pause', !isRestorePause());
$token = ihymnsRestorePauseSet($dir);
chk('paused once the file is written', isRestorePause() && isMaintenanceMode());
touch($file, time() - 7199);
chk('still paused just under two hours later', isRestorePause());
touch($file, time() - 7201);
chk('ignored after two hours', !isRestorePause());
ihymnsRestorePauseSet($dir, $token);
chk('setting it again starts the two hours again', isRestorePause());
ihymnsRestorePauseClear($dir, 'another-run');
chk('another run does not end this pause', isRestorePause());
ihymnsRestorePauseClear($dir, $token);
chk('its own run ends it', !isRestorePause() && !file_exists($file));
$refused = false;
try { ihymnsRestorePauseSet($dir . '/no-such-folder'); } catch (\RuntimeException $e) { $refused = true; }
chk('a folder that cannot be written is an error, not a silent no-pause', $refused);

/* What the API answers while paused: no database is needed to refuse. */
$ask = static function (string $action) use ($repo, $file): string {
    $code = 'define("IHYMNS_RESTORE_PAUSE_PATH", ' . var_export($file, true) . ');'
        . 'require ' . var_export($repo . '/appWeb/public_html/includes/maintenance.php', true) . ';'
        . '$_GET["action"] = ' . var_export($action, true) . '; enforceMaintenanceForApi(); echo "LET THROUGH";';
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null');
};
ihymnsRestorePauseSet($dir);
foreach (['auth_login', 'songs_index', 'admin_user_delete'] as $action) {
    $out = $ask($action);
    chk("{$action} is refused while paused", str_contains($out, '"maintenance":true') && !str_contains($out, 'LET THROUGH'), $out);
}
chk('app_status still answers, so apps can say why', $ask('app_status') === 'LET THROUGH');

/* The daily erasing run must not act on a half-restored database. */
$runner = (string)file_get_contents($repo . '/appWeb/public_html/account-deletion-run.php');
chk('the account deletion run stops during a pause, before it reads anything',
    ($at = strpos($runner, 'if (isRestorePause())')) !== false && $at < strpos($runner, 'getDbMysqli()'));

@unlink($file);
rmdir($dir);
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
