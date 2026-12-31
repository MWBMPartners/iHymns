<?php

declare(strict_types=1);

/**
 * iHymns — a refused ".php" address still gets our error page and a log line (#2497)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: the removed editor address is answered "gone" by the web server itself.
 * The site's rules also refuse every address with ".php" in it, and that used to
 * refuse our own error page too. This starts a real Apache with the real
 * .htaccess files and asks.
 *
 * It needs Apache (`httpd`), php-fpm and IHYMNS_TEST_DSN. Without any of them it
 * prints NOT RUN: PHP's built-in web server does not read .htaccess at all.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-error-document-apache.php
 *
 * @see appWeb/public_html/.htaccess
 * @see appWeb/public_html/manage/.htaccess
 */

$repo = dirname(__DIR__, 2);
$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; return; }
    $fail++;
    echo '  FAIL  ' . $label . ($detail === '' ? '' : ' - ' . substr($detail, 0, 400)) . "\n";
}
$first = static function (array $paths): ?string {
    foreach ($paths as $p) {
        if (file_exists($p)) { return $p; }
    }
    return null;
};

$httpd   = $first(['/usr/sbin/httpd', '/opt/homebrew/bin/httpd']);
$modules = $first(['/usr/libexec/apache2/mod_rewrite.so', '/usr/lib64/httpd/modules/mod_rewrite.so', '/opt/homebrew/lib/httpd/modules/mod_rewrite.so']);
$fpm     = $first([dirname(PHP_BINARY, 2) . '/sbin/php-fpm', '/opt/homebrew/sbin/php-fpm', '/usr/sbin/php-fpm']);
$dsn     = getenv('IHYMNS_TEST_DSN') ?: '';
if ($httpd === null || $modules === null || $fpm === null || $dsn === '') {
    echo "  SKIP  needs Apache, php-fpm and IHYMNS_TEST_DSN - NOT RUN. This is a gap, not a pass.\n";
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
$name = 'ihymns_error_document_' . getmypid();

$root = (string)realpath(sys_get_temp_dir()) . '/ihymns-apache-' . getmypid();
$site = $root . '/appWeb/public_html';
$copy = static function (string $from, string $to) use (&$copy): void {
    if (is_dir($from)) {
        @mkdir($to, 0755, true);
        foreach (array_diff(scandir($from), ['.', '..', '.auth', 'node_modules', 'vendor']) as $entry) {
            $copy("$from/$entry", "$to/$entry");
        }
        return;
    }
    copy($from, $to);
};
mkdir("$site/manage/editor", 0755, true);
mkdir("$root/appWeb/.auth", 0755);
foreach (['includes', '.htaccess', 'error.php', 'manage/.htaccess'] as $part) {
    $copy("$repo/appWeb/public_html/$part", "$site/$part");
}
file_put_contents("$site/index.php", "<?php\nhttp_response_code(404);\necho 'the app shell';\n");
file_put_contents("$site/probe.php", "<?php\necho 'reached';\n");
$creds = "<?php\n";
foreach (['DB_HOST' => $o['host'], 'DB_PORT' => (int)$o['port'], 'DB_NAME' => $name, 'DB_USER' => $o['user'], 'DB_PASS' => $o['pass']] as $key => $value) {
    $creds .= 'define(' . var_export($key, true) . ', ' . var_export($value, true) . ");\n";
}
file_put_contents("$root/appWeb/.auth/db_credentials.php", $creds);

$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$running = [];
register_shutdown_function(static function () use (&$running, $o, $name, $root): void {
    foreach ($running as $process) { proc_terminate($process); proc_close($process); }
    $c = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
    $c->query("DROP DATABASE IF EXISTS `{$name}`");
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) { $remove("$path/$entry"); }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    };
    $remove($root);
});
$db = new mysqli($o['host'], $o['user'], $o['pass'], $name, (int)$o['port']);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$freePort = static function (): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    return $port;
};
$webPort = $freePort();
$phpPort = $freePort();
$dir = dirname($modules);
$conf = "ServerRoot \"$root\"\nListen 127.0.0.1:$webPort\nServerName localhost\nPidFile \"$root/httpd.pid\"\nErrorLog \"$root/apache.log\"\nDefaultRuntimeDir \"$root\"\nMutex file:$root default\n";
foreach (['mpm_prefork', 'unixd', 'authz_core', 'authz_host', 'dir', 'mime', 'env', 'setenvif', 'headers', 'rewrite', 'proxy', 'proxy_fcgi'] as $module) {
    if (is_file("$dir/mod_$module.so")) {
        $conf .= "LoadModule {$module}_module \"$dir/mod_$module.so\"\n";
    }
}
$conf .= "DocumentRoot \"$site\"\nDirectoryIndex index.php\n<Directory \"$site\">\n  Options FollowSymLinks\n  AllowOverride All\n  Require all granted\n</Directory>\n"
    . "<FilesMatch \"\\.php$\">\n  SetHandler \"proxy:fcgi://127.0.0.1:$phpPort\"\n</FilesMatch>\n";
file_put_contents("$root/httpd.conf", $conf);
file_put_contents("$root/fpm.conf", "[global]\nerror_log = $root/fpm.log\ndaemonize = no\n[www]\nlisten = 127.0.0.1:$phpPort\npm = static\npm.max_children = 2\n");

$quiet = [1 => ['file', "$root/out.log", 'a'], 2 => ['file', "$root/out.log", 'a']];
$running[] = proc_open([$fpm, '-F', '-y', "$root/fpm.conf"], $quiet, $p1);
$running[] = proc_open([$httpd, '-D', 'NO_DETACH', '-f', "$root/httpd.conf"], $quiet, $p2);
foreach ([$phpPort, $webPort] as $port) {
    for ($i = 0; $i < 100; $i++) {
        $s = @fsockopen('127.0.0.1', $port);
        if ($s) { fclose($s); break; }
        usleep(50000);
    }
}
$ask = static function (string $method, string $path) use ($webPort): string {
    $s = @fsockopen('127.0.0.1', $webPort);
    if (!$s) { return ''; }
    fwrite($s, "$method $path HTTP/1.0\r\nHost: localhost\r\nContent-Length: 0\r\n\r\n");
    $answer = (string)stream_get_contents($s);
    fclose($s);
    return $answer;
};
chk('Apache and PHP started', str_contains($ask('GET', '/index.php'), ' 404 ') || str_contains($ask('GET', '/'), 'the app shell'),
    (string)@file_get_contents("$root/out.log") . @file_get_contents("$root/apache.log"));

$lines = static function () use ($db): array {
    return $db->query("SELECT Action, EntityType, Result, Details FROM tblActivityLog WHERE Action LIKE 'request.%' ORDER BY Id")->fetch_all(MYSQLI_ASSOC);
};
foreach ([['POST', '/manage/editor/api.php?action=save'], ['GET', '/manage/editor/api.php'], ['POST', '/manage/editor/api?action=save']] as [$method, $path]) {
    $db->query('DELETE FROM tblActivityLog');
    $answer = $ask($method, $path);
    for ($i = 0; $i < 40 && $lines() === []; $i++) { usleep(50000); }
    chk("$method $path: 410", (bool)preg_match('#^HTTP/1\.[01] 410 #', $answer), $answer);
    chk("$method $path: our error page, not Apache's plain one", str_contains($answer, 'Go to home'), substr($answer, -400));
    $rows = $lines();
    chk("$method $path: one line, a failure, from the web server", count($rows) === 1 && $rows[0]['Result'] === 'failure'
        && $rows[0]['EntityType'] === 'web_server' && str_contains((string)$rows[0]['Details'], '410'), json_encode($rows));
}
/* The block on other ".php" addresses is as strict as before. */
foreach (['/probe.php', '/error.php', '/error.php?code=410', '/wp-login.php', '/includes/error_page.php'] as $path) {
    $answer = $ask('GET', $path);
    chk("$path is still refused", (bool)preg_match('#^HTTP/1\.[01] 40[34] #', $answer) && !str_contains($answer, 'reached') && !str_contains($answer, 'Go to home'), substr($answer, 0, 300));
}

echo "{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
