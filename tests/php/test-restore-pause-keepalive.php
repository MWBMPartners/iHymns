<?php

declare(strict_types=1);

/**
 * iHymns — a long restore keeps the sites paused (#2524, #2375)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: the pause note is ignored after two hours. While a restore is still
 * loading it freshens the note, so admin pages do not reopen half way.
 */

$repo = dirname(__DIR__, 2);
$dir = sys_get_temp_dir() . '/ihymns-keepalive-' . getmypid();
mkdir($dir, 0700);
define('IHYMNS_RESTORE_PAUSE_PATH', $dir . '/restore-in-progress.pause');
require_once $repo . '/appWeb/.sql/lib/restore-marker.php';
require_once $repo . '/appWeb/public_html/includes/maintenance.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $cond): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
}

$token = ihymnsRestorePauseSet($dir);
touch(IHYMNS_RESTORE_PAUSE_PATH, time() - 7300);
chk('after two hours the pause is ignored', !isRestorePause());
ihymnsRestorePauseKeepAlive($dir, $token)();
chk('a restore still loading freshens it', isRestorePause());

touch(IHYMNS_RESTORE_PAUSE_PATH, time() - 7300);
ihymnsRestorePauseKeepAlive($dir, 'another-run')();
chk('a run never freshens another run\'s pause', !isRestorePause());

unlink(IHYMNS_RESTORE_PAUSE_PATH);
ihymnsRestorePauseKeepAlive($dir, $token)();
chk('a pause already cleared is not made again', !is_file(IHYMNS_RESTORE_PAUSE_PATH));
rmdir($dir);

$restore = (string)file_get_contents($repo . '/appWeb/.sql/restore.php');
chk('restore.php hands the keep-alive to the load',
    str_contains($restore, 'ihymnsRestorePauseKeepAlive($dataShare, $_pause)')
    && str_contains($restore, 'ihymnsDumpLoad($connection, $path, $_keys, $_alive)'));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
