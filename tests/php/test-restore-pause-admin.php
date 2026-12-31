<?php

declare(strict_types=1);

/**
 * iHymns — the admin pages and song editor pause during a restore (#2524, D-225)
 * ==============================================================================
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: while a restore is replacing the data, every admin page says "please
 * wait", except Database setup and the pages needed to get into it. The list of
 * pages is read from the folder, so a new page is covered the day it is added.
 *
 * DB-free.  php tests/php/test-restore-pause-admin.php
 */

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}

$repo   = dirname(__DIR__, 2);
$manage = $repo . '/appWeb/public_html/manage';
$dir    = sys_get_temp_dir() . '/ihymns-pause-admin-' . getmypid();
mkdir($dir, 0700);
$file = $dir . '/restore-in-progress.pause';

/* Load auth.php as $page would, and see whether the request gets past it. */
$ask = static function (string $page, array $server = []) use ($manage, $file): string {
    $server += ['SCRIPT_FILENAME' => $page, 'REQUEST_METHOD' => 'GET'];
    $code = 'define("IHYMNS_RESTORE_PAUSE_PATH", ' . var_export($file, true) . ');'
        . '$_SERVER = ' . var_export($server, true) . ' + $_SERVER;'
        . 'require ' . var_export($manage . '/includes/auth.php', true) . '; echo "LET THROUGH";';
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($code) . ' 2>/dev/null');
};

/* What D-225 leaves open: Database setup and what it needs to be reached. */
$open = ['setup-database.php', 'setup.php', 'login.php', 'logout.php'];

$pages = array_merge(glob($manage . '/*.php'), glob($manage . '/editor/*.php'));
chk('the pages were found', count($pages) > 50, (string)count($pages));

file_put_contents($file, 'token');

foreach ($pages as $page) {
    $name = substr($page, strlen($manage) + 1);
    $src  = (string)file_get_contents($page);
    if (!str_contains($src, 'auth.php')) {
        /* A page without the sign-in file may only forward to another page. */
        chk("{$name} only forwards, so needs no pause",
            str_contains($src, "header('Location: ") && !str_contains($src, 'getDbMysqli'));
        continue;
    }
    $out = $ask($page);
    if (in_array($name, $open, true)) {
        chk("{$name} stays open", $out === 'LET THROUGH', substr($out, 0, 200));
    } else {
        chk("{$name} is paused", str_contains($out, 'restore is running') && !str_contains($out, 'LET THROUGH'), substr($out, 0, 200));
    }
}

/* A person gets a page with the way to Database setup; a script gets data. */
$out = $ask($manage . '/songbooks.php', ['HTTP_SEC_FETCH_MODE' => 'navigate']);
chk('the notice is a page that links to Database setup',
    str_contains($out, '<!DOCTYPE html>') && str_contains($out, 'href="/manage/setup-database"'), substr($out, 0, 200));
foreach ([['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], ['HTTP_SEC_FETCH_MODE' => 'cors'], ['HTTP_AUTHORIZATION' => 'Bearer x']] as $i => $headers) {
    $json = json_decode($ask($manage . '/editor/api2.php', $headers + ['REQUEST_METHOD' => 'POST']), true);
    chk("the editor save API answers a script with data ({$i})",
        is_array($json) && $json['ok'] === false && $json['maintenance'] === true && str_contains($json['error'], 'restore is running'));
}

/* A file left by a killed restore must not close anything for good. */
touch($file, time() - 7201);
chk('a pause older than two hours is ignored', $ask($manage . '/songbooks.php') === 'LET THROUGH');
unlink($file);
chk('no file, no pause', $ask($manage . '/songbooks.php') === 'LET THROUGH');
/* The public site loads the same sign-in file and has its own pause. */
file_put_contents($file, 'token');
chk('a page outside manage/ is not answered by this pause', $ask(dirname($manage) . '/api.php') === 'LET THROUGH');

unlink($file);
rmdir($dir);
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
